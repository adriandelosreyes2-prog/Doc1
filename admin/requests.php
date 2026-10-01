<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';
$pageTitle = 'Document Requests';
$db = getDBConnection();
ensureRequestsDeletedAtColumn($db);

$defaultHoldReason = 'Still have a balance to the school. Please visit the office for clearance.';

// Handle AJAX request for fetching a specific request
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax']) && $_GET['ajax'] === 'get_request' && isset($_GET['req_id'])) {
    $reqId = $_GET['req_id'];
    $stmt = $db->prepare("SELECT * FROM document_requests WHERE id = ?");
    $stmt->execute([$reqId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($request) {
        $request = flagRepeatRequests($db, [$request])[0];
        header('Content-Type: application/json');
        echo json_encode($request);
    } else {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Request not found']);
    }
    exit;
}

// Handle report generation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_report'])) {
    $reportType = $_POST['report_type'] ?? 'csv';
    $startDate = $_POST['start_date'] ?? '';
    $endDate = $_POST['end_date'] ?? '';
    $statusFilter = $_POST['status_filter'] ?? 'all';

    // Build query
    $query = "SELECT id, student, studentId, type, purpose, date, status, remarks, accountantCleared, uploaded_file, school_year, adviser FROM document_requests WHERE deleted_at IS NULL";
    $params = [];

    if (!empty($startDate)) {
        $query .= " AND date >= ?";
        $params[] = $startDate;
    }
    if (!empty($endDate)) {
        $query .= " AND date <= ?";
        $params[] = $endDate;
    }
    if ($statusFilter !== 'all') {
        $query .= " AND status = ?";
        $params[] = $statusFilter;
    }

    $query .= " ORDER BY date DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($reportType === 'csv') {
        // Generate CSV
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="document_requests_report_' . date('Y-m-d') . '.csv"');

        $output = fopen('php://output', 'w');

        // CSV headers
        fputcsv($output, ['Request ID', 'Student Name', 'LRN', 'Document Type', 'Purpose', 'Date Filed', 'Status', 'Academic Year', 'Adviser', 'Remarks', 'Accountant Cleared', 'Has Upload']);

        // CSV data
        foreach ($reportData as $row) {
            fputcsv($output, [
                $row['id'],
                $row['student'],
                $row['studentId'],
                $row['type'],
                $row['purpose'],
                $row['date'],
                $row['status'],
                $row['school_year'] ?? '',
                $row['adviser'] ?? '',
                $row['remarks'] ?? '',
                $row['accountantCleared'] ? 'Yes' : 'No',
                !empty($row['uploaded_file']) ? 'Yes' : 'No'
            ]);
        }

        fclose($output);
        exit;
    }
}

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type'])) {
    $rid = $_POST['req_id'] ?? '';
    $type = $_POST['action_type'];

    $statusMap = [
        'confirm' => 'Sent to Accountant',
        'process' => 'Processing',
        'ready' => 'Ready for Release',
        'claim' => 'Claimed',
        'invalid' => 'Invalid',
        'hold' => 'On Hold',
        'restore_hold' => 'Pending',
        'restore_invalid' => 'Pending'
    ];

    if (isset($statusMap[$type])) {
        $newStatus = $statusMap[$type];
        $holdReason = '';
        $invalidMessage = '';

        if ($type === 'hold') {
            $holdReason = trim($_POST['hold_reason'] ?? '');
            if ($holdReason === '') {
                $holdReason = $defaultHoldReason;
            }
        }

        if ($type === 'invalid') {
            $invalidMessage = trim($_POST['invalid_message'] ?? '');
            if ($invalidMessage === '') {
                $invalidMessage = 'Invalid request. Please visit the Registrar\'s Office for more information.';
            }
        }

        // Update status and optional remarks
        if ($type === 'hold') {
            $stmt = $db->prepare("UPDATE document_requests SET status = ?, remarks = ? WHERE id = ?");
            $stmt->execute([$newStatus, $holdReason, $rid]);
        } elseif ($type === 'restore_hold' || $type === 'restore_invalid') {
            // Clear remarks when restoring from hold or invalid
            $stmt = $db->prepare("UPDATE document_requests SET status = ?, remarks = NULL WHERE id = ?");
            $stmt->execute([$newStatus, $rid]);
        } elseif ($type === 'invalid') {
            // Store invalid message in remarks
            $stmt = $db->prepare("UPDATE document_requests SET status = ?, remarks = ? WHERE id = ?");
            $stmt->execute([$newStatus, $invalidMessage, $rid]);
        } else {
            $stmt = $db->prepare("UPDATE document_requests SET status = ? WHERE id = ?");
            $stmt->execute([$newStatus, $rid]);
        }
        // Record when the document became ready to claim and when it was claimed (shown on the student's slip).
        syncRequestMilestones($db, $rid);

        // Create notification for student
        $stmt = $db->prepare("SELECT studentId FROM document_requests WHERE id = ?");
        $stmt->execute([$rid]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($request) {
            // Get user ID and other info from studentId
            $stmt = $db->prepare("SELECT id, email, CONCAT(first_name, ' ', last_name) as name FROM users WHERE studentId = ?");
            $stmt->execute([$request['studentId']]);
            $studentUser = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($studentUser) {
                $notificationMessages = [
                    'Sent to Accountant' => ['Document Sent for Review', 'Your document request has been sent to the Accountant for clearance review.'],
                    'Processing' => ['Document Processing Started', 'Your document request is now being processed by the Registrar.'],
                    'Ready for Release' => ['Document Ready for Pickup', 'Your document is ready for release. Please visit the Registrar\'s Office to claim it.'],
                    'Claimed' => ['Document Claimed', 'Your document has been successfully claimed.'],
                    'Invalid' => ['Request Marked Invalid', isset($invalidMessage) ? $invalidMessage : 'Your document request has been marked as invalid. Please contact the Registrar\'s Office for details.'],
                    'On Hold' => ['Request On Hold', 'Your document request has been placed on hold. ' . $holdReason],
                    'Pending' => [$type === 'restore_invalid' ? 'Request Restored' : 'Request Restored', $type === 'restore_invalid' ? 'Your invalid request has been restored and is now pending review. Please address the issues and resubmit if necessary.' : 'Your document request has been restored and is now pending review.']
                ];

                if (isset($notificationMessages[$newStatus])) {
                    list($title, $message) = $notificationMessages[$newStatus];
                    $stmt = $db->prepare("INSERT INTO notifications (user_id, request_id, type, title, message) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([$studentUser['id'], $rid, 'status_update', $title, $message]);
                    
                    // Send email notification to student
                    if (isset($studentUser['email']) && !empty($studentUser['email'])) {
                        sendNotificationEmail($studentUser['email'], $studentUser['name'], $title, $message);
                    }
                }
            }
        }
        
        // Log the admin action
        if (isset($user)) {
            addLog($db, $user['name'], $user['role'], 'Updated Request Status', 'admin', $rid . ' - Status: ' . $newStatus);
        }
        
        // Create notification for superadmin (accountant) when admin performs key actions
        // Only notify about: Sent to Accountant and Ready for Release (Ready to Claim)
        $superadminNotifications = ['Sent to Accountant', 'Ready for Release'];
        if (in_array($newStatus, $superadminNotifications)) {
            try {
                // Ensure table exists
                $db->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    title VARCHAR(255) NOT NULL,
                    message TEXT,
                    type VARCHAR(50) DEFAULT 'info',
                    related_id VARCHAR(100),
                    related_type VARCHAR(100),
                    is_read TINYINT(1) DEFAULT 0,
                    role VARCHAR(50) DEFAULT 'admin',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX (is_read, role),
                    INDEX (created_at)
                )");
                
                // Get request details
                $stmt = $db->prepare("SELECT student FROM document_requests WHERE id = ?");
                $stmt->execute([$rid]);
                $req = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $notificationTitles = [
                    'Sent to Accountant' => 'Document Sent to Accountant',
                    'Ready for Release' => 'Ready to Claim'
                ];
                
                $notificationMessages = [
                    'Sent to Accountant' => 'Request #' . $rid . ' from ' . ($req['student'] ?? 'Student') . ' is waiting for your clearance.',
                    'Ready for Release' => 'Request #' . $rid . ' from ' . ($req['student'] ?? 'Student') . ' is ready for student to claim.'
                ];
                
                $title = $notificationTitles[$newStatus] ?? 'Request Updated';
                $message = $notificationMessages[$newStatus] ?? 'Request #' . $rid . ' status has been updated to ' . $newStatus;
                
                $notifStmt = $db->prepare("
                    INSERT INTO admin_notifications (title, message, type, related_id, related_type, is_read, role) 
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $notifStmt->execute([$title, $message, 'request_update', $rid, 'request', 0, 'superadmin']);
            } catch (Exception $e) {
                // Silently fail if notification creation fails
                error_log('Failed to create superadmin notification: ' . $e->getMessage());
            }
        }
        
        // Set toast message for the action
        $statusMessages = [
            'Sent to Accountant' => '✓ Request sent to Accountant for review',
            'Processing' => '✓ Request marked as Processing',
            'Ready for Release' => '✓ Request marked as Ready for Release',
            'Claimed' => '✓ Request marked as Claimed',
            'Invalid' => '✓ Request marked as Invalid',
            'On Hold' => '✓ Request placed on Hold',
            'Pending' => '✓ Request restored'
        ];
        
        $_SESSION['message'] = $statusMessages[$newStatus] ?? '✓ Request updated successfully';
        $_SESSION['message_type'] = 'success';
    }
    header('Location: requests.php');
    exit;
}

// Handle delete request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_request'])) {
    $rid = $_POST['req_id'] ?? '';

    if (!empty($rid)) {
        try {
            $stmt = $db->prepare("UPDATE document_requests SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?");
            $result = $stmt->execute([$rid]);

            if ($result) {
                $_SESSION['message'] = '✓ Request deleted successfully';
                $_SESSION['message_type'] = 'success';
            } else {
                $_SESSION['message'] = '✗ Failed to delete request';
                $_SESSION['message_type'] = 'error';
            }
        } catch (Exception $e) {
            $_SESSION['message'] = '✗ Error deleting request';
            $_SESSION['message_type'] = 'error';
        }
    } else {
        $_SESSION['message'] = '✗ Invalid request ID';
        $_SESSION['message_type'] = 'error';
    }
    header('Location: requests.php');
    exit;
}

// Handle restore request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_request'])) {
    $rid = $_POST['req_id'] ?? '';

    if (!empty($rid)) {
        try {
            $stmt = $db->prepare("UPDATE document_requests SET deleted_at = NULL WHERE id = ?");
            $result = $stmt->execute([$rid]);

            if ($result) {
                $_SESSION['message'] = '✓ Request restored successfully';
                $_SESSION['message_type'] = 'success';
            } else {
                $_SESSION['message'] = '✗ Failed to restore request';
                $_SESSION['message_type'] = 'error';
            }
        } catch (Exception $e) {
            $_SESSION['message'] = '✗ Error restoring request';
            $_SESSION['message_type'] = 'error';
        }
    } else {
        $_SESSION['message'] = 'Invalid request ID';
        $_SESSION['message_type'] = 'error';
    }
    header('Location: requests.php');
    exit;
}

// Fetch requests from database with pagination
$filter = $_GET['status'] ?? 'All';
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
// Newest first by default; the toggle above the table flips it.
$sort = ($_GET['sort'] ?? 'new') === 'old' ? 'old' : 'new';
// A single day picked from the calendar.
$dateFilter = trim((string) ($_GET['date'] ?? ''));
if ($dateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $dateFilter = '';
}
$sortSql = $sort === 'old' ? 'ASC' : 'DESC';
$perPage = 10; // Number of requests per page
$offset = ($page - 1) * $perPage;

// Get total count for pagination
$countQuery = "SELECT COUNT(*) as total FROM document_requests";
$countParams = [];
$where = [];
if ($dateFilter !== '') {
    $where[] = 'DATE(date) = ?';
    $countParams[] = $dateFilter;
}

if ($filter === 'Deleted') {
    $where[] = "deleted_at IS NOT NULL";
} else {
    $where[] = "deleted_at IS NULL";
    if ($filter !== 'All') {
        $where[] = "status = ?";
        $countParams[] = $filter;
    }
}

if (!empty($where)) {
    $countQuery .= ' WHERE ' . implode(' AND ', $where);
}

$stmt = $db->prepare($countQuery);
$stmt->execute($countParams);
$totalRequests = $stmt->fetch()['total'];
$totalPages = ceil($totalRequests / $perPage);

// Fetch paginated requests
$query = "SELECT * FROM document_requests";
$params = [];
$where = [];
if ($dateFilter !== '') {
    $where[] = 'DATE(date) = ?';
    $params[] = $dateFilter;
}

if ($filter === 'Deleted') {
    $where[] = "deleted_at IS NOT NULL";
} else {
    $where[] = "deleted_at IS NULL";
    if ($filter !== 'All') {
        $where[] = "status = ?";
        $params[] = $filter;
    }
}

if (!empty($where)) {
    $query .= ' WHERE ' . implode(' AND ', $where);
}

$query .= " ORDER BY date $sortSql LIMIT ? OFFSET ?";
$params[] = $perPage;
$params[] = $offset;

$stmt = $db->prepare($query);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Point out the students who are asking for the same document a second time.
$requests = flagRepeatRequests($db, $requests);

// Counts beside each status, narrowed by the date filter so they agree with
// what the list shows.
$statusCounts = [];
$countArgs = $dateFilter !== '' ? [$dateFilter] : [];
$dateClause = $dateFilter !== '' ? ' AND DATE(date) = ?' : '';
try {
    $stmt = $db->prepare("SELECT status, COUNT(*) AS c FROM document_requests WHERE deleted_at IS NULL$dateClause GROUP BY status");
    $stmt->execute($countArgs);
    foreach ($stmt as $row) { $statusCounts[$row['status']] = (int) $row['c']; }
    $stmt = $db->prepare("SELECT COUNT(*) FROM document_requests WHERE deleted_at IS NOT NULL$dateClause");
    $stmt->execute($countArgs);
    $statusCounts['Deleted'] = (int) $stmt->fetchColumn();
    $statusCounts['All'] = array_sum(array_diff_key($statusCounts, ['Deleted' => 0]));
} catch (Exception $e) {
    error_log('Status count error: ' . $e->getMessage());
}

require_once '../includes/request_calendar.php';
$calendarParams = ['status' => $filter === 'All' ? null : $filter, 'sort' => $sort === 'old' ? 'old' : null];

include '../includes/layout.php';

$statuses = ['All','Pending','Sent to Accountant','Cleared to Registrar','Processing','Ready for Release','On Hold','Claimed','Invalid','Deleted'];
?>

<div class="w-full px-6 flex flex-col h-full min-h-0">
  <div class="flex justify-between items-start mb-6 flex-shrink-0">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Document Requests</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Review, validate, and process student document requests</p>
    </div>
  </div>

  <!-- Ten status pills filled the whole row; one select does the same job and
       leaves the space for the order and day controls. -->
  <div class="request-toolbar mb-4 flex-shrink-0">
    <div class="request-toolbar-search">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input id="req-search" type="text" placeholder="Search by student or request ID..." class="form-input request-toolbar-search-input">
    </div>
    <form method="GET" class="request-toolbar-group">
      <?php if ($dateFilter !== ''): ?><input type="hidden" name="date" value="<?= htmlspecialchars($dateFilter) ?>"><?php endif; ?>
      <?php if ($sort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
      <select name="status" id="status-filter" class="request-toolbar-select" aria-label="Status" onchange="this.form.submit()">
        <?php foreach ($statuses as $st): $n = $statusCounts[$st] ?? 0; ?>
        <option value="<?= htmlspecialchars($st) ?>" <?= $st === $filter ? 'selected' : '' ?>><?= htmlspecialchars($st) ?> (<?= $n ?>)</option>
        <?php endforeach; ?>
      </select>
    </form>

    <a href="<?= htmlspecialchars('?' . http_build_query(array_filter(['status' => $filter === 'All' ? null : $filter, 'date' => $dateFilter ?: null, 'sort' => $sort === 'old' ? null : 'old']))) ?>"
       class="btn-outline text-xs request-toolbar-btn" title="Sort by date requested">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"<?= $sort === 'old' ? ' style="transform:scaleY(-1)"' : '' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
      <span class="sort-label"><span><?= $sort === 'old' ? 'Oldest first' : 'Newest first' ?></span><span aria-hidden="true"><?= $sort === 'old' ? 'Newest first' : 'Oldest first' ?></span></span>
    </a>

    <?php if ($dateFilter !== ''): ?>
    <span class="request-toolbar-chip">
      <strong><?= htmlspecialchars(date('M j, Y', strtotime($dateFilter))) ?></strong>
      &middot; <?= $totalRequests ?> <?= $totalRequests === 1 ? 'request' : 'requests' ?>
      <a href="<?= htmlspecialchars('?' . http_build_query(array_filter(['status' => $filter === 'All' ? null : $filter, 'sort' => $sort === 'old' ? 'old' : null]))) ?>"
         title="Clear the date filter" class="request-toolbar-chip-x">&times;</a>
    </span>
    <?php endif; ?>

    <span class="request-toolbar-spacer"></span>

    <?php renderRequestCalendarButton($dateFilter); ?>
  </div>


  <div class="grid lg:grid-cols-5 gap-4 flex-1 min-h-0 pb-1">
    <!-- Table -->
    <div class="lg:col-span-3 bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7;display:flex;flex-direction:column;min-height:0">
      <div class="table-wrap" style="flex:1 1 auto;min-height:0;overflow-y:auto;">
        <table class="w-full" style="border-collapse:collapse;border-spacing:0;">
          <thead class="sticky top-0" style="background:#FFF8F0;z-index:10">
            <tr style="border-bottom:2px solid #E8D5B7">
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Student</th>
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Document</th>
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Status</th>
              <?php if ($filter === 'Deleted'): ?>
              <th class="text-right px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Action</th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php
// Requests are bucketed by the day they came in, so a long list reads as a
// timeline. Today and Yesterday are named rather than dated.
$requestDateGroup = static function (string $date): string {
    $day = date('Y-m-d', strtotime($date));
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('F j, Y', strtotime($date));
};
$lastGroup = null;
?>
            <?php foreach ($requests as $req): ?>
            <?php $group = $requestDateGroup($req['date']); if ($group !== $lastGroup): $lastGroup = $group; ?>
            <tr class="req-group" data-group="<?= htmlspecialchars($group) ?>">
              <td colspan="<?= $filter === 'Deleted' ? 4 : 3 ?>" class="px-4 py-2 text-xs font-semibold uppercase tracking-wide" style="background:#F7ECDF;color:#7A5C62;border-top:1px solid #E8D5B7;border-bottom:1px solid #E8D5B7"><?= htmlspecialchars($group) ?></td>
            </tr>
            <?php endif; ?>
            <?php $isNew = (time() - strtotime($req['date'])) <= 86400; ?>
            <?php $rowStatus = !empty($req['deleted_at']) ? 'Deleted' : $req['status']; ?>
            <tr class="req-row cursor-pointer transition-colors tr-hover"
                data-group="<?= htmlspecialchars($group) ?>"
                data-status="<?= htmlspecialchars($rowStatus) ?>"
                data-new="<?= $isNew ? '1' : '0' ?>"
                data-search="<?= strtolower($req['id'].' '.$req['student'].' '.$req['type']) ?>"
                data-id="<?= htmlspecialchars($req['id']) ?>"
                onclick="selectReq(this)">
              <td class="px-4 py-3">
                <div class="flex flex-wrap items-center gap-2">
                  <p class="text-sm font-medium" style="color:var(--ink)"><?= htmlspecialchars($req['student']) ?></p>
                  <?php if ($isNew && empty($req['deleted_at'])): ?>
                  <span class="new-badge rounded-full bg-[#D1FAE5] px-2 py-0.5 text-[11px] font-semibold" style="color:#065F46">New</span>
                  <?php endif; ?>
                  <?php if (!empty($req['repeat_count'])): ?>
                  <span class="rounded-full bg-[#FEF3C7] px-2 py-0.5 text-[11px] font-semibold" style="color:#92400E" title="Asked for the same document before, on <?= date('M j, Y', strtotime($req['repeat_last'])) ?>">Repeat</span>
                  <?php endif; ?>
                </div>
                <p class="text-xs" style="color:#9B7A82"><?= htmlspecialchars($req['id']) ?></p>
              </td>
              <td class="px-4 py-3">
                <p class="text-xs" style="color:var(--ink)"><?= htmlspecialchars($req['type']) ?></p>
                <p class="text-xs" style="color:#9B7A82"><?= date('M j, Y', strtotime($req['date'])) ?></p>
              </td>
              <td class="px-4 py-3"><?= statusBadge($rowStatus) ?></td>
              <?php if ($filter === 'Deleted'): ?>
              <td class="px-4 py-3 text-right">
                <?php if (!empty($req['deleted_at'])): ?>
                <button type="button" onclick="event.stopPropagation();restoreRow('<?= htmlspecialchars($req['id']) ?>')" class="px-3 py-1 rounded-lg bg-[#ECFDF5] text-[#065F46] hover:bg-[#D1FAE5] transition-colors">Restore</button>
                <?php endif; ?>
              </td>
              <?php endif; ?>
            </tr>
            <?php endforeach; ?>
            <tr id="no-results" style="display:none"><td colspan="<?= $filter === 'Deleted' ? 4 : 3 ?>" class="text-center py-10 text-sm" style="color:#9B7A82">No requests found</td></tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <?php if ($totalPages > 1): ?>
      <div class="px-4 py-3 border-t flex items-center justify-between" style="border-color:#E8D5B7;background:#FFF8F0;flex-shrink:0">
        <div class="text-xs" style="color:#9B7A82">
          Showing <?= (($page - 1) * $perPage) + 1 ?> to <?= min($page * $perPage, $totalRequests) ?> of <?= $totalRequests ?> requests
        </div>
        <div class="flex items-center gap-2">
          <?php
          $baseUrl = '?';
          if ($filter !== 'All') $baseUrl .= 'status=' . urlencode($filter) . '&';
          if ($sort === 'old') $baseUrl .= 'sort=old&';
          if ($dateFilter !== '') $baseUrl .= 'date=' . urlencode($dateFilter) . '&';
          $baseUrl .= 'page=';

          // Previous button
          if ($page > 1): ?>
            <a href="<?= $baseUrl . ($page - 1) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Previous</a>
          <?php endif; ?>

          <?php
          // Page numbers
          $startPage = max(1, $page - 2);
          $endPage = min($totalPages, $page + 2);

          if ($startPage > 1): ?>
            <a href="<?= $baseUrl ?>1" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">1</a>
            <?php if ($startPage > 2): ?>
              <span class="px-2 py-1 text-xs" style="color:#9B7A82">...</span>
            <?php endif; ?>
          <?php endif; ?>

          <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
            <a href="<?= $baseUrl . $i ?>" class="px-2 py-1 text-xs rounded border transition-colors <?= $i === $page ? 'bg-[var(--brand)] text-white' : 'hover:bg-[#F5E6CC]' ?>" style="color:<?= $i === $page ? '#FFF8F0' : 'var(--brand)' ?>;border-color:#E8D5B7">
              <?= $i ?>
            </a>
          <?php endfor; ?>

          <?php if ($endPage < $totalPages): ?>
            <?php if ($endPage < $totalPages - 1): ?>
              <span class="px-2 py-1 text-xs" style="color:#9B7A82">...</span>
            <?php endif; ?>
            <a href="<?= $baseUrl . $totalPages ?>" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7"><?= $totalPages ?></a>
          <?php endif; ?>

          <?php
          // Next button
          if ($page < $totalPages): ?>
            <a href="<?= $baseUrl . ($page + 1) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Next</a>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Detail pane -->
    <div class="lg:col-span-2" style="display:flex;flex-direction:column;min-height:0">
      <div id="detail-empty" class="flex-1 flex items-center justify-center bg-white rounded-2xl border text-center p-8" style="border-color:#E8D5B7;height:100%;min-height:0">
        <div>
          <svg class="mx-auto mb-3 opacity-20" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          <p class="text-sm" style="color:#9B7A82">Click a request to view details</p>
        </div>
      </div>
      <div id="detail-pane" style="display:none;flex:1 1 auto;height:100%;min-height:0;overflow-y:auto;flex-direction:column"></div>
    </div>
  </div>
</div>

<!-- Delete modals -->
<?php foreach ($requests as $req): ?>
<div id="del-modal-<?= htmlspecialchars($req['id']) ?>" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FEE2E2">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
    </div>
    <h3 class="text-base font-bold mb-2" style="color:var(--ink)">Delete Request?</h3>
    <p class="text-sm mb-5" style="color:#7A5C62">This will move the request to the deleted view. You can restore it later if needed.</p>
    <div class="flex gap-3">
      <button type="button" onclick="closeModal('del-modal-<?= htmlspecialchars($req['id']) ?>')" class="btn-outline flex-1 justify-center">Cancel</button>
      <button type="button" onclick="deleteRow('<?= htmlspecialchars($req['id']) ?>')" class="btn-danger flex-1 justify-center">Delete</button>
    </div>
  </div>
</div>
<?php endforeach; ?>

<!-- Action confirm modal -->
<div id="action-modal" class="modal-overlay hidden">
  <div class="modal-box text-center" id="action-modal-content"></div>
</div>

<!-- File view modal -->
<div id="file-modal" class="file-viewer-overlay hidden" role="dialog" aria-modal="true" aria-label="Uploaded file preview">
  <button type="button" onclick="closeModal('file-modal')" class="file-viewer-close" aria-label="Close file preview" title="Close preview">
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
      </svg>
  </button>
  <div id="file-content" class="file-viewer-content"></div>
  <a id="download-link" href="" download class="file-viewer-download">Download File</a>
  </div>
</div>

<!-- Invalid action modal -->
<div id="invalid-modal" class="modal-overlay hidden">
  <div class="modal-box">
    <div class="flex items-center justify-between mb-4">
      <h3 class="text-lg font-semibold" style="color:var(--ink)">Mark Request as Invalid</h3>
      <button onclick="closeModal('invalid-modal')" class="p-1 rounded-lg hover:bg-gray-100">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>
    <p class="text-sm mb-4" style="color:#7A5C62">Select a reason for marking this request as invalid.</p>
    <select id="invalid-reason" class="form-input w-full mb-4" style="border-color:#E8D5B7">
      <option value="Incomplete/Missing Required Information">Incomplete/Missing Required Information</option>
      <option value="Incorrect Document Type Specified">Incorrect Document Type Specified</option>
      <option value="Enrollment Status Issue">Enrollment Status Issue</option>
      <option value="Missing Required Supporting Documents">Missing Required Supporting Documents</option>
      <option value="Contact the Registrar's Office for Clarification" selected>Contact the Registrar's Office for Clarification</option>
    </select>
    <div class="flex gap-3">
      <button type="button" onclick="closeModal('invalid-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
      <button type="button" onclick="submitInvalidAction()" class="btn-primary flex-1 justify-center">Mark as Invalid</button>
    </div>
  </div>
</div>

<!-- Report modal -->
<div id="report-modal" class="modal-overlay hidden">
  <div class="modal-box">
    <div class="flex items-center justify-between mb-3">
      <h3 class="text-base font-semibold" style="color:var(--ink)">Generate Report</h3>
      <button onclick="closeModal('report-modal')" class="p-0.5 rounded hover:bg-gray-100">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2">
          <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
      </button>
    </div>

    <form method="POST" class="space-y-3">
      <?= csrfField() ?>
      <div>
        <label class="block text-xs font-medium mb-1" style="color:#9B7A82">Type</label>
        <select name="report_type" class="form-input w-full text-xs" style="border-color:#E8D5B7;padding:0.4rem 0.5rem">
          <option value="csv">CSV Export</option>
        </select>
      </div>

      <div class="bg-white rounded-lg p-2.5" style="background:#FFF8F0">
        <p class="text-xs font-medium mb-2" style="color:var(--ink)">Date Range</p>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label class="block text-xs mb-0.5" style="color:#7A5C62">From</label>
            <input type="date" name="start_date" class="form-input w-full text-xs" style="border-color:#E8D5B7;padding:0.4rem 0.5rem">
          </div>
          <div>
            <label class="block text-xs mb-0.5" style="color:#7A5C62">To</label>
            <input type="date" name="end_date" class="form-input w-full text-xs" style="border-color:#E8D5B7;padding:0.4rem 0.5rem">
          </div>
        </div>
      </div>

      <div>
        <label class="block text-xs font-medium mb-1" style="color:#9B7A82">Status</label>
        <select name="status_filter" class="form-input w-full text-xs" style="border-color:#E8D5B7;padding:0.4rem 0.5rem">
          <option value="all">All</option>
          <option value="Pending">Pending</option>
          <option value="Processing">Processing</option>
          <option value="Ready for Release">Ready for Release</option>
          <option value="Claimed">Claimed</option>
          <option value="On Hold">On Hold</option>
          <option value="Invalid">Invalid</option>
        </select>
      </div>

      <div class="flex gap-2 pt-2">
        <button type="button" onclick="closeModal('report-modal')" class="flex-1 px-3 py-1.5 rounded-lg text-xs border" style="border-color:#E8D5B7;color:#7A5C62">Cancel</button>
        <button type="submit" name="generate_report" value="1" class="flex-1 px-3 py-1.5 rounded-lg text-xs font-medium" style="background:var(--brand);color:#FFF8F0">Generate</button>
      </div>
    </form>
  </div>
</div>

<script>
const reqData = <?= json_encode($requests) ?>;
let selectedId = null;

function appendCsrfToken(form) {
    if (!form || !form.tagName || form.tagName !== 'FORM') return;
    if (form.querySelector('input[name="csrf_token"]')) return;
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    if (!token) return;
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'csrf_token';
    input.value = token;
    form.appendChild(input);
}

function selectReq(row) {
    document.querySelectorAll('.req-row').forEach(r => r.style.background = '');
    row.style.background = '#FFF0F0';
    selectedId = row.dataset.id;
    const req = reqData.find(r => r.id === selectedId);
    if (!req) return;
    const newBadge = row.querySelector('.new-badge');
    if (newBadge) {
        newBadge.style.display = 'none';
        localStorage.setItem('reqViewed_' + selectedId, '1');
    }
    renderDetail(req);
}

// Auto-load request from URL parameter (for notification links)
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const requestId = urlParams.get('id');
    
    if (requestId) {
        // First, try to find in current page data
        const rows = document.querySelectorAll('.req-row');
        let found = false;
        
        rows.forEach(row => {
            // Compare as strings to handle type differences
            if (String(row.dataset.id) === String(requestId)) {
                selectReq(row);
                row.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                found = true;
            }
        });
        
        // If not found on current page, fetch from database via AJAX
        if (!found) {
            const reqInData = reqData.find(r => String(r.id) === String(requestId));
            if (reqInData) {
                selectedId = requestId;
                renderDetail(reqInData);
                const detailPane = document.getElementById('detail-pane');
                if (detailPane) {
                    detailPane.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            } else {
                // Fetch from server
                fetch('?ajax=get_request&req_id=' + encodeURIComponent(requestId))
                    .then(response => response.json())
                    .then(data => {
                        if (data && !data.error) {
                            selectedId = requestId;
                            renderDetail(data);
                            const detailPane = document.getElementById('detail-pane');
                            if (detailPane) {
                                detailPane.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            }
                        }
                    })
                    .catch(err => console.error('Error loading request:', err));
            }
        }
    }
});

function renderDetail(req) {
    document.getElementById('detail-empty').style.display = 'none';
    const pane = document.getElementById('detail-pane');
    pane.style.display = '';

    // Facts are grouped rather than listed flat, so the panel can be read at a
    // glance instead of scanned line by line.
    const groups = [
        ['Student', [
            ['LRN', req.studentId],
            ['School Year', req.school_year || '—'],
            ['Adviser', req.adviser || '—'],
        ]],
        ['Document', [
            ['Type', req.type],
            ['Purpose', req.purpose],
            ['Copies', String(req.copies)],
        ]],
        ['Processing', [
            ['Date Filed', formatDetailDate(req.date)],
            ['Accountant', req.accountantCleared
                ? '<span class="rd-chip rd-chip-ok">Cleared</span>'
                : '<span class="rd-chip rd-chip-wait">Awaiting clearance</span>', true],
        ]],
    ];

    const groupsHTML = groups.map(([title, rows]) => `
      <section class="rd-group">
        <h4 class="rd-group-title">${title}</h4>
        ${rows.map(([label, value, isHtml]) => `
          <div class="rd-row">
            <span class="rd-label">${label}</span>
            <span class="rd-value">${isHtml ? value : escapeDetail(value)}</span>
          </div>`).join('')}
      </section>`).join('');

    // The uploaded file gets a card of its own: thumbnail when it is an image,
    // otherwise a named row you can open.
    let fileHTML;
    if (req.uploaded_file) {
        const ext = req.uploaded_file.split('.').pop().toLowerCase();
        const isImage = ['jpg','jpeg','png','gif','bmp','webp'].includes(ext);
        const thumb = isImage
            ? `<img src="../student/uploads/${req.uploaded_file}" class="rd-thumb" alt="">`
            : `<span class="rd-fileicon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg></span>`;
        fileHTML = `
          <button type="button" class="rd-file" onclick="viewFile('${req.uploaded_file}')" title="Open ${escapeDetail(req.uploaded_file)}">
            ${thumb}
            <span class="rd-file-text">
              <span class="rd-file-name">${escapeDetail(req.uploaded_file)}</span>
              <span class="rd-file-hint">${ext.toUpperCase()} &middot; Tap to view</span>
            </span>
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          </button>`;
    } else {
        fileHTML = `<p class="rd-none">No file was attached to this request.</p>`;
    }

    const attachHTML = `
      <section class="rd-group rd-group-card">
        <h4 class="rd-group-title">Attachment</h4>
        ${fileHTML}
      </section>
      <section class="rd-group rd-group-card">
        <h4 class="rd-group-title">Remarks</h4>
        ${req.remarks
            ? `<p class="rd-note">${escapeDetail(req.remarks)}</p>`
            : `<p class="rd-none">No remarks were added.</p>`}
      </section>`;

    let actionsHTML = '';
    if (req.deleted_at) {
        actionsHTML += `<p class="rd-banner rd-banner-warn">This request is deleted. Restoring returns it to the active list.</p>`;
        actionsHTML += `<button onclick="restoreRow('${req.id}')" class="btn-success flex-1 justify-center">Restore Request</button>`;
    } else {
        if (req.status === 'Pending') {
            actionsHTML += `<button onclick="doAction('confirm')" class="btn-primary flex-1 justify-center">Confirm &amp; Send to Accountant</button>`;
        } else if (req.status === 'Cleared to Registrar') {
            actionsHTML += `<button onclick="doAction('process')" class="btn-primary flex-1 justify-center">Confirm &amp; Process</button>`;
        } else if (req.status === 'Sent to Accountant' && !req.accountantCleared) {
            actionsHTML += `<p class="rd-banner rd-banner-warn">Waiting on the Accountant's clearance review.</p>`;
        }
        if (req.status === 'Processing') {
            actionsHTML += `<button onclick="doAction('ready')" class="btn-success flex-1 justify-center">Mark Ready for Release</button>`;
        }
        if (req.status === 'Ready for Release') {
            actionsHTML += `<button onclick="doAction('claim')" class="btn-success flex-1 justify-center">Mark as Claimed</button>`;
        }
        if (['Pending','Processing'].includes(req.status)) {
            actionsHTML += `<button onclick="openInvalidModal('${req.id}')" class="rd-danger flex-1 justify-center">Mark as Invalid</button>`;
        }
        if (req.status === 'On Hold') {
            actionsHTML += `<button onclick="doAction('restore_hold')" class="btn-success flex-1 justify-center">Restore Request</button>`;
        }
        if (req.status === 'Invalid') {
            actionsHTML += `<button onclick="doAction('restore_invalid')" class="btn-success flex-1 justify-center">Restore to Pending</button>`;
            actionsHTML += `<button onclick="event.stopPropagation();openModal('del-modal-${req.id}')" class="rd-danger flex-1 justify-center">Delete</button>`;
        }
        if (req.status === 'Claimed') {
            actionsHTML += `<p class="rd-banner rd-banner-ok">This document has been claimed by the student.</p>`;
        }
    }

    const tone = detailStatusTone(req.status);

    // A short note when this student already asked for the same document before.
    let repeatHTML = '';
    const repeatCount = Number(req.repeat_count || 0);
    if (repeatCount > 0) {
        const times = repeatCount === 1 ? 'once' : repeatCount + ' times';
        repeatHTML = `
          <div class="rd-repeat">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
            <span>Repeat request &middot; this student already asked for the same document ${times}, last on ${formatDetailDate(req.repeat_last)}.</span>
          </div>`;
    }

    pane.innerHTML = `
    <div class="rd-card">
      <div class="rd-head">
        <div class="rd-head-text">
          <h3 class="rd-student">${escapeDetail(req.student)}</h3>
          <p class="rd-ref">${escapeDetail(req.id)}</p>
        </div>
        <button onclick="closeDetail()" class="rd-close" aria-label="Close details">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div class="rd-statusbar" style="background:${tone.bg}">
        <span class="rd-dot" style="background:${tone.dot}"></span>
        <span style="color:${tone.color}">${escapeDetail(req.status)}</span>
      </div>
      ${repeatHTML}
      <div class="rd-body">${groupsHTML}${attachHTML}</div>
      <div class="rd-foot">
        <p class="rd-foot-title">Actions</p>
        <div class="rd-actions">${actionsHTML}</div>
      </div>
    </div>`;
}

/** Escape anything that reaches the panel as text. */
function escapeDetail(value) {
    return String(value ?? '').replace(/[&<>"']/g, c => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

function formatDetailDate(value) {
    const d = new Date(String(value) + 'T00:00:00');
    return isNaN(d) ? String(value)
        : d.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' });
}

/** Same palette the status badges use elsewhere. */
function detailStatusTone(status) {
    const tones = {
        'Pending':              { bg:'#FEF3C7', color:'#92400E', dot:'#F59E0B' },
        'Sent to Accountant':   { bg:'#FEF3C7', color:'#92400E', dot:'#F59E0B' },
        'Cleared to Registrar': { bg:'#D1FAE5', color:'#065F46', dot:'#10B981' },
        'Processing':           { bg:'#DBEAFE', color:'#1E40AF', dot:'#3B82F6' },
        'Ready for Release':    { bg:'#D1FAE5', color:'#065F46', dot:'#10B981' },
        'Claimed':              { bg:'#F3F4F6', color:'#374151', dot:'#9CA3AF' },
        'On Hold':              { bg:'#FFE4E6', color:'#9F1239', dot:'#F43F5E' },
        'Invalid':              { bg:'#FEE2E2', color:'#991B1B', dot:'#EF4444' },
    };
    return tones[status] || { bg:'#F3F4F6', color:'#374151', dot:'#9CA3AF' };
}


function closeDetail() {
    document.getElementById('detail-pane').style.display = 'none';
    document.getElementById('detail-empty').style.display = '';
    document.querySelectorAll('.req-row').forEach(r => r.style.background = '');
    selectedId = null;
}

function doAction(type) {
    if (!selectedId) return;
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `<input name="action_type" value="${type}"><input name="req_id" value="${selectedId}">`;
    appendCsrfToken(form);
    document.body.appendChild(form);
    form.submit();
}

let pendingInvalidId = null;

function openInvalidModal(id) {
    pendingInvalidId = id;
    openModal('invalid-modal');
}

function submitInvalidAction() {
    if (!pendingInvalidId) return;
    const reason = document.getElementById('invalid-reason').value.trim();
    if (!reason) {
        alert('Please select a reason');
        return;
    }
    closeModal('invalid-modal');
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `<input name="action_type" value="invalid"><input name="req_id" value="${pendingInvalidId}"><input name="invalid_message" value="${reason.replace(/"/g, '&quot;')}">`;
    appendCsrfToken(form);
    document.body.appendChild(form);
    form.submit();
}

function restoreRow(id) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `<input name="restore_request" value="1"><input name="req_id" value="${id}">`;
    appendCsrfToken(form);
    document.body.appendChild(form);
    form.submit();
}

function deleteRow(id) {
    closeModal('del-modal-' + id);
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `<input name="delete_request" value="1"><input name="req_id" value="${id}">`;
    appendCsrfToken(form);
    document.body.appendChild(form);
    form.submit();
}

function viewFile(filename) {
    const filePath = '../student/uploads/' + filename;
    const fileExt = filename.split('.').pop().toLowerCase();
    const isImage = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'].includes(fileExt);

    let content = '';
    if (isImage) {
        content = `<img src="${filePath}" alt="Uploaded document" class="max-w-full max-h-full object-contain">`;
    } else {
        content = `
            <div class="bg-white p-8 rounded-lg max-w-md text-center">
                <svg class="mx-auto mb-4 opacity-50" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14,2 14,8 20,8"/>
                </svg>
                <p class="text-sm mb-4" style="color:#9B7A82">This file type cannot be previewed directly.</p>
                <p class="text-xs" style="color:#7A5C62">File: ${filename}</p>
            </div>
        `;
    }

    document.getElementById('file-content').innerHTML = content;
    document.getElementById('download-link').href = filePath;
    document.getElementById('download-link').download = filename;
    openModal('file-modal');
}

let activeStatusFilter = '<?= $filter ?>';
let activeSearchQuery = '';

function openReportModal() {
    openModal('report-modal');
}

function updateRequestFilter() {
    const rows = document.querySelectorAll('.req-row');
    let any = false;
    rows.forEach(row => {
        const matchesSearch = row.dataset.search.includes(activeSearchQuery);
        const matchesStatus = activeStatusFilter === 'All' || row.dataset.status === activeStatusFilter;
        const show = matchesSearch && matchesStatus;
        row.style.display = show ? '' : 'none';
        if (show) any = true;
    });
    // A date heading with nothing left under it should go too.
    document.querySelectorAll('.req-group').forEach(head => {
        const group = head.dataset.group;
        const populated = Array.from(document.querySelectorAll('.req-row'))
            .some(r => r.dataset.group === group && r.style.display !== 'none');
        head.style.display = populated ? '' : 'none';
    });
    document.getElementById('no-results').style.display = any ? 'none' : '';
}

document.getElementById('req-search').addEventListener('input', function() {
    activeSearchQuery = this.value.toLowerCase();
    updateRequestFilter();
});

// Hide New badges after reload if they were viewed before
document.querySelectorAll('.req-row').forEach(row => {
    const id = row.dataset.id;
    if (localStorage.getItem('reqViewed_' + id)) {
        const newBadge = row.querySelector('.new-badge');
        if (newBadge) newBadge.style.display = 'none';
    }
});

updateRequestFilter();
</script>

<?php if (isset($_GET['reports'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    openReportModal();
});
</script>
<?php endif; ?>

<?php renderRequestCalendarModal($dateFilter, $calendarParams); ?>

<?php include '../includes/layout_end.php'; ?>
