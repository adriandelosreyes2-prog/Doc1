<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
$pageTitle = 'Clearance Review';
$db = getDBConnection();
$db->exec("CREATE TABLE IF NOT EXISTS balance_imports (
  id INT AUTO_INCREMENT PRIMARY KEY,
  original_filename VARCHAR(255) NOT NULL,
  stored_filename VARCHAR(255) NOT NULL,
  rows_updated INT NOT NULL DEFAULT 0,
  uploaded_by INT NULL,
  uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

require_once __DIR__ . '/../includes/balance_import.php';


// Balance uploads and the "already uploaded" decision are shared with the Student Balances page.
ensureBalanceStorage($db);
handleBalanceUploadRequest($db, $user ?? [], 'requests.php');

// Handle AJAX request for fetching a specific request
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax']) && $_GET['ajax'] === 'get_request' && isset($_GET['req_id'])) {
    $reqId = $_GET['req_id'];
    $stmt = $db->prepare("SELECT dr.*, sb.remaining_balance, sb.plan, sb.tuition_gross, sb.section FROM document_requests dr LEFT JOIN student_balances sb ON dr.studentId = sb.studentId WHERE dr.id = ? AND dr.deleted_at IS NULL");
    $stmt->execute([$reqId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($request) {
        header('Content-Type: application/json');
        echo json_encode($request);
    } else {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Request not found']);
    }
    exit;
}

// Get all clearance requests from database to match admin data
$query = "SELECT dr.*, sb.remaining_balance, sb.plan, sb.tuition_gross, sb.section FROM document_requests dr LEFT JOIN student_balances sb ON dr.studentId = sb.studentId WHERE dr.deleted_at IS NULL ORDER BY dr.date DESC";
$stmt = $db->prepare($query);
$stmt->execute();
$saRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sa_action'])) {
    $rid = $_POST['req_id'] ?? '';
    $act = $_POST['sa_action'];
    error_log('Superadmin action received: rid=' . $rid . ', action=' . $act);
    
    try {
        $db = getDBConnection();
        if ($act === 'clear') {
            error_log('Processing CLEAR action for request: ' . $rid);
            $stmt = $db->prepare('UPDATE document_requests SET status = ?, accountantCleared = ? WHERE id = ?');
            $stmt->execute(['Cleared to Registrar', 1, $rid]);
            error_log('Request status updated to Cleared to Registrar');

            // Create notification
            error_log('About to call createStatusNotification for request: ' . $rid);
            createStatusNotification($db, $rid, 'Cleared to Registrar', 'Document Cleared by Accountant', 'Your document request has been cleared by the Accountant and sent back to the Registrar for processing.');
            error_log('createStatusNotification completed for request: ' . $rid);
            
            $_SESSION['message'] = '✓ Request cleared to Registrar successfully';
            $_SESSION['message_type'] = 'success';
        } elseif ($act === 'hold') {
            error_log('Processing HOLD action for request: ' . $rid);
            $reason = trim($_POST['hold_reason'] ?? '');
            if ($reason === '') {
                $reason = 'Your document request has been placed on hold. Please visit the office for more information.';
            }
            $stmt = $db->prepare('UPDATE document_requests SET status = ?, accountantCleared = ?, remarks = ? WHERE id = ?');
            $stmt->execute(['On Hold', 0, $reason, $rid]);
            error_log('Request status updated to On Hold');

            // Create notification with the reason
            error_log('About to call createStatusNotification for request: ' . $rid);
            createStatusNotification($db, $rid, 'On Hold', 'Document Request On Hold', $reason);
            error_log('createStatusNotification completed for request: ' . $rid);
            
            $_SESSION['message'] = '✓ Request placed on hold';
            $_SESSION['message_type'] = 'success';
        }
    } catch (Exception $e) {
        error_log('ERROR in superadmin action: ' . $e->getMessage());
        error_log('Error code: ' . $e->getCode());
        error_log('Error file: ' . $e->getFile() . ' on line ' . $e->getLine());
        error_log('Full trace: ' . $e->getTraceAsString());
        
        $_SESSION['message'] = '✗ Error: ' . $e->getMessage();
        $_SESSION['message_type'] = 'error';
        
        if (!isset($_SESSION['sa_overrides'])) $_SESSION['sa_overrides'] = [];
        if ($act === 'clear') {
            $_SESSION['sa_overrides'][$rid] = ['status'=>'Cleared to Registrar','accountCleared'=>true,'remarks'=>'Cleared to Registrar.'];
        } elseif ($act === 'hold') {
            $reason = $_POST['hold_reason'] ?? 'On hold pending Accountant Office clearance.';
            $_SESSION['sa_overrides'][$rid] = ['status'=>'On Hold','accountCleared'=>false,'remarks'=>$reason];
        }
    }
    header('Location: requests.php');
    exit;
}

$db->exec("CREATE TABLE IF NOT EXISTS student_balances (
  studentId VARCHAR(20) PRIMARY KEY,
  student_name VARCHAR(255),
  remaining_balance DECIMAL(10, 2) DEFAULT 0.00,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

function createStatusNotification($db, $requestId, $status, $title, $message) {
    error_log('createStatusNotification called: requestId=' . $requestId . ', status=' . $status);
    
    try {
        // Get student info
        $stmt = $db->prepare("SELECT studentId, student FROM document_requests WHERE id = ?");
        $stmt->execute([$requestId]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        error_log('Request data fetched: ' . json_encode($request));

        if ($request && $request['studentId']) {
            // Get user ID and email (use CONCAT for name since users table has first_name/last_name)
            $stmt = $db->prepare("SELECT id, email, CONCAT(first_name, ' ', last_name) as name FROM users WHERE studentId = ?");
            $stmt->execute([$request['studentId']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            error_log('User data fetched: ' . json_encode($user));

            if ($user && $user['id']) {
                // Create student notification
                $stmt = $db->prepare("INSERT INTO notifications (user_id, request_id, type, title, message) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$user['id'], $requestId, 'status_update', $title, $message]);
                error_log('Student notification created');
                
                // Send email notification to student (non-critical)
                if (isset($user['email']) && !empty($user['email'])) {
                    try {
                        sendNotificationEmail($user['email'], $user['name'], $title, $message);
                    } catch (Exception $e) {
                        error_log('Email send failed (non-critical): ' . $e->getMessage());
                    }
                }
            }
        }
        
        // Create notification for admin/registrar when superadmin takes action
        if ($status === 'Cleared to Registrar' || $status === 'On Hold') {
            error_log('Status is ' . $status . ' - creating notification for admin/registrar');
            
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
            
            $adminNotifStmt = $db->prepare("
                INSERT INTO admin_notifications (title, message, type, related_id, related_type, is_read, role) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            
            $studentName = (isset($request) && isset($request['student'])) ? $request['student'] : 'Student';
            $adminNotifStmt->execute([
                $title,
                'Request #' . $requestId . ' from ' . $studentName . ': ' . $message,
                $status === 'Cleared to Registrar' ? 'request_cleared' : 'request_hold',
                $requestId,
                'request',
                0,
                'admin'
            ]);
            
            error_log('Admin notification created for request: ' . $requestId);
            
            // Send email notification to all admin/registrar users
            try {
                $adminStmt = $db->prepare("SELECT email, CONCAT(first_name, ' ', last_name) as name FROM users WHERE role = 'admin'");
                $adminStmt->execute();
                $admins = $adminStmt->fetchAll(PDO::FETCH_ASSOC);
                
                foreach ($admins as $admin) {
                    if (isset($admin['email']) && !empty($admin['email'])) {
                        try {
                            sendNotificationEmail($admin['email'], $admin['name'], $title, $message);
                        } catch (Exception $e) {
                            error_log('Failed to send email to admin ' . $admin['email'] . ': ' . $e->getMessage());
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('Failed to fetch admin users for email notification: ' . $e->getMessage());
            }
        }
    } catch (Exception $e) {
        error_log('Exception in createStatusNotification: ' . $e->getMessage());
        throw $e;
    }
}

// Pagination logic
$filter = $_GET['status'] ?? 'Sent to Accountant';
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$perPage = 10;
// Newest first by default; the toggle above the table flips it.
$sort = ($_GET['sort'] ?? 'new') === 'old' ? 'old' : 'new';
// A single day picked from the calendar.
$dateFilter = trim((string) ($_GET['date'] ?? ''));
if ($dateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $dateFilter = '';
}

// Apply session overrides when DB is not available
if (!empty($_SESSION['sa_overrides'])) {
    foreach ($saRequests as &$r) {
        if (isset($_SESSION['sa_overrides'][$r['id']])) {
            $r = array_merge($r, $_SESSION['sa_overrides'][$r['id']]);
        }
    }
    unset($r);
}

if ($dateFilter !== '') {
    $saRequests = array_values(array_filter($saRequests, static function ($r) use ($dateFilter) {
        return substr((string) ($r['date'] ?? ''), 0, 10) === $dateFilter;
    }));
}

// Counts beside each status, taken after the date filter so they agree
// with what the list shows.
$statusCounts = ['All' => count($saRequests)];
foreach ($saRequests as $r) {
    $statusCounts[$r['status']] = ($statusCounts[$r['status']] ?? 0) + 1;
}

// Filter by status if not 'All'
if ($filter !== 'All') {
    $saRequests = array_filter($saRequests, function($r) use ($filter) {
        return $r['status'] === $filter;
    });
    // Re-index array after filter
    $saRequests = array_values($saRequests);
}

// Get total count for filtered results
if ($sort === 'old') { $saRequests = array_reverse($saRequests); }
$totalRequests = count($saRequests);
$totalPages = ceil($totalRequests / $perPage);
$offset = ($page - 1) * $perPage;

// Slice for current page
$saRequests = array_slice($saRequests, $offset, $perPage);

require_once '../includes/request_calendar.php';
$calendarParams = ['status' => $filter, 'sort' => $sort === 'old' ? 'old' : null];

include '../includes/layout.php';

$statuses = ['Sent to Accountant','All','Pending','Cleared to Registrar','Processing','Ready for Release','On Hold','Claimed','Invalid'];
?>

<div class="w-full flex flex-col h-full min-h-0">
  <div class="mb-5 px-4 sm:px-6 lg:px-8 flex-shrink-0">
    <div class="flex items-center justify-between gap-4">
      <div>
        <h1 class="text-xl font-bold" style="color:var(--ink)">Document Requests — Clearance Review</h1>
        <p class="text-sm mt-1" style="color:#7A5C62">Review requests and check outstanding student balances before clearing.</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <a href="balances.php" class="btn-outline">Manage Balances</a>
        <button type="button" onclick="openModal('upload-modal')" class="btn-primary flex items-center gap-2 text-white" style="background:var(--brand)">Upload Balance File</button>
      </div>
    </div>
  </div>

  <div class="flex flex-wrap gap-3 mb-4 px-4 sm:px-6 lg:px-8 flex-shrink-0">
    <!-- Ten status pills filled the whole row; one select does the same job and
         leaves the space for the order and day controls. -->
    <div class="request-toolbar w-full">
      <form method="GET" class="request-toolbar-group">
        <?php if ($dateFilter !== ''): ?><input type="hidden" name="date" value="<?= htmlspecialchars($dateFilter) ?>"><?php endif; ?>
        <?php if ($sort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
        <select name="status" id="status-filter" class="request-toolbar-select" onchange="this.form.submit()">
          <?php foreach ($statuses as $st): $n = $statusCounts[$st] ?? 0; ?>
          <option value="<?= htmlspecialchars($st) ?>" <?= $st === $filter ? 'selected' : '' ?>><?= htmlspecialchars($st) ?> (<?= $n ?>)</option>
          <?php endforeach; ?>
        </select>
      </form>

      <a href="<?= htmlspecialchars('?' . http_build_query(array_filter(['status' => $filter, 'date' => $dateFilter ?: null] + ($sort === 'old' ? [] : ['sort' => 'old'])))) ?>"
         class="btn-outline text-xs request-toolbar-btn" title="Sort by date requested">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"<?= $sort === 'old' ? ' style="transform:scaleY(-1)"' : '' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        <span class="sort-label"><span><?= $sort === 'old' ? 'Oldest first' : 'Newest first' ?></span><span aria-hidden="true"><?= $sort === 'old' ? 'Newest first' : 'Oldest first' ?></span></span>
      </a>

      <?php if ($dateFilter !== ''): ?>
      <span class="request-toolbar-chip">
        <strong><?= htmlspecialchars(date('M j, Y', strtotime($dateFilter))) ?></strong>
        &middot; <?= $totalRequests ?> <?= $totalRequests === 1 ? 'request' : 'requests' ?>
        <a href="<?= htmlspecialchars('?' . http_build_query(array_filter(['status' => $filter, 'sort' => $sort === 'old' ? 'old' : null]))) ?>"
           title="Clear the date filter" class="request-toolbar-chip-x">&times;</a>
      </span>
      <?php endif; ?>

      <span class="request-toolbar-spacer"></span>

      <!-- This page carries two header buttons, so search lives on the
           toolbar row instead of taking one of its own. -->
      <div class="relative" style="width:16rem;flex-shrink:0">
        <svg class="absolute left-3 top-1/2 -translate-y-1/2" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input id="sa-search" type="text" placeholder="Search student or ID..." class="form-input pl-9 w-full" style="padding-top:.38rem;padding-bottom:.38rem;font-size:.78rem">
      </div>

      <?php renderRequestCalendarButton($dateFilter); ?>
    </div>

    <style>
      /* ---- Balance callout ----
         The balance is the decision this page exists to make, so it leads the
         panel rather than sitting among the other rows. */
      .sa-balance {
        display:flex; flex-direction:column; gap:.1rem;
        margin:.85rem 0 .25rem; padding:.7rem .85rem;
        border:1px solid; border-radius:.75rem;
      }
      .sa-balance-label { font-size:.68rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
      .sa-balance-amount { font-size:1.35rem; font-weight:700; line-height:1.15; }
      .sa-balance-note { font-size:.7rem; line-height:1.4; }
      .sa-balance-due { background:#FEF2F2; border-color:#FCA5A5; color:#9F1239; }
      .sa-balance-clear { background:#ECFDF5; border-color:#A7F3D0; color:#065F46; }
      .sa-balance-unknown { background:#F9FAFB; border-color:#E5E7EB; color:#4B5563; }

      /* The payment plan letter from the accounting file, beside the student. */
      .sa-plan {
        display:inline-flex; align-items:center; gap:.35rem; padding:.15rem .5rem .15rem .3rem;
        border-radius:999px; background:#F7ECDF; color:#5A4044; font-size:.72rem; font-weight:500; white-space:nowrap;
      }
      .sa-plan b {
        display:inline-flex; align-items:center; justify-content:center;
        width:1.05rem; height:1.05rem; border-radius:999px; background:var(--brand); color:#FFF8F0; font-size:.63rem;
      }
    </style>
  </div>

  <div class="grid lg:grid-cols-5 gap-4 px-4 sm:px-6 lg:px-8 flex-1 min-h-0 pb-1">
    <div class="lg:col-span-3 bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7;display:flex;flex-direction:column;min-height:0">
      <div class="table-wrap" style="flex:1 1 auto;min-height:0;overflow-y:auto;">
        <table class="w-full">
          <thead>
            <tr style="background:#FFF8F0;border-bottom:2px solid #E8D5B7">
              <?php foreach (['Student','Document','Status','Balance'] as $h): ?>
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82"><?= $h ?></th>
              <?php endforeach; ?>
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
            <?php foreach ($saRequests as $r):
              $group = $requestDateGroup($r['date']);
            ?>
            <?php if ($group !== $lastGroup): $lastGroup = $group; ?>
            <tr class="sa-group" data-group="<?= htmlspecialchars($group) ?>">
              <td colspan="4" class="px-4 py-2 text-xs font-semibold uppercase tracking-wide" style="background:#F7ECDF;color:#7A5C62;border-top:1px solid #E8D5B7;border-bottom:1px solid #E8D5B7"><?= htmlspecialchars($group) ?></td>
            </tr>
            <?php endif; ?>
            <tr class="sa-row border-t cursor-pointer transition-colors tr-hover"
                data-group="<?= htmlspecialchars($group) ?>"
                data-status="<?= htmlspecialchars($r['status']) ?>"
                data-search="<?= strtolower($r['student'].' '.$r['id']) ?>"
                data-id="<?= htmlspecialchars($r['id']) ?>"
                data-balance="<?= isset($r['remaining_balance']) ? htmlspecialchars((string) $r['remaining_balance']) : '' ?>"
                style="border-color:#F5E6CC"
                onclick="selectSAReq(this)">
              <td class="px-4 py-3">
                <div class="flex flex-wrap items-center gap-2">
                  <p class="text-sm font-medium" style="color:var(--ink)"><?= htmlspecialchars($r['student']) ?></p>
                  <?php $rowPlan = balanceCleanPlan($r['plan'] ?? ''); ?>
                  <?php if ($rowPlan !== ''): ?>
                  <span class="sa-plan" title="Payment plan <?= $rowPlan ?> &middot; <?= htmlspecialchars(balancePlanLabels()[$rowPlan]) ?>">
                    <b><?= $rowPlan ?></b><?= htmlspecialchars(balancePlanLabels()[$rowPlan]) ?>
                  </span>
                  <?php endif; ?>
                </div>
                <p class="text-xs" style="color:#9B7A82">LRN: <?= htmlspecialchars($r['studentId']) ?><?= !empty($r['section']) ? ' &middot; ' . htmlspecialchars($r['section']) : '' ?></p>
              </td>
              <td class="px-4 py-3"><p class="text-xs" style="color:var(--ink)"><?= htmlspecialchars($r['type']) ?></p><p class="text-xs" style="color:#9B7A82"><?= date('M j, Y', strtotime($r['date'])) ?></p></td>
              <td class="px-4 py-3"><?= statusBadge($r['status']) ?></td>
              <td class="px-4 py-3">
                <?php if (!isset($r['remaining_balance'])): ?><span class="text-xs" style="color:#9B7A82">Not uploaded</span>
                <?php elseif ((float) $r['remaining_balance'] > 0): ?><span class="text-xs font-semibold text-red-700">PHP <?= number_format((float) $r['remaining_balance'], 2) ?></span><span class="block text-[10px] text-red-600">Outstanding</span>
                <?php else: ?><span class="text-xs font-semibold text-green-700">PHP 0.00</span><span class="block text-[10px] text-green-600">Account clear</span><?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            <tr id="no-results" style="display:none"><td colspan="4" class="text-center py-10 text-sm" style="color:#9B7A82">No requests found</td></tr>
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
          $baseUrl = '?status=' . urlencode($filter) . ($sort === 'old' ? '&sort=old' : '') . ($dateFilter !== '' ? '&date=' . urlencode($dateFilter) : '') . '&page=';

          if ($page > 1): ?>
            <a href="<?= $baseUrl . ($page - 1) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Previous</a>
          <?php endif; ?>

          <?php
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
          if ($page < $totalPages): ?>
            <a href="<?= $baseUrl . ($page + 1) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Next</a>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <div class="lg:col-span-2" style="display:flex;flex-direction:column;min-height:0">
      <div id="sa-empty" class="flex-1 flex items-center justify-center bg-white rounded-2xl border text-center p-8" style="border-color:#E8D5B7;height:100%;min-height:0">
        <p class="text-sm" style="color:#9B7A82">Select a request to review</p>
      </div>
      <div id="sa-detail" class="flex-1" style="display:none;height:100%;min-height:0"></div>
    </div>
  </div>
</div>

<!-- Upload Balances Modal and the replace/update decision -->
<?php renderBalanceUploadModals('requests.php'); ?>

<!-- Hold reason modal -->
<div id="hold-modal" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FFE4E6">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#9F1239" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
    </div>
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Mark as On Hold?</h3>
    <p class="text-sm mb-4" style="color:#7A5C62">Select a reason for placing this document on hold. The student will be notified.</p>
    <form method="POST">
      <input type="hidden" name="sa_action" value="hold">
      <input type="hidden" name="req_id" id="hold-req-id">
      <div class="mb-4">
        <select name="hold_reason" id="hold-reason-select" required class="w-full px-4 py-2 rounded-lg border" style="border-color:#E8D5B7;background:white">
          <option value="">-- Select a reason --</option>
          <option value="Student has an outstanding balance. Please visit the Accounting Office to settle payment.">Outstanding Balance - Settlement Required</option>
          <option value="Missing required documents for verification. Please submit the necessary documents to proceed.">Missing Required Documents</option>
          <option value="Incomplete information in your request. Please update your details and resubmit.">Incomplete Information</option>
          <option value="Academic clearance required before document release. Please obtain clearance from your department.">Academic Clearance Required</option>
          <option value="Administrative verification in progress. Please check back soon.">Administrative Verification In Progress</option>
          <option value="Your request requires additional review. This may take a few more days.">Additional Review Required</option>
          <option value="Custom reason">Custom Reason</option>
        </select>
      </div>
      <textarea name="hold_reason_custom" id="hold-reason-custom" rows="2" placeholder="Enter custom reason..." class="form-input resize-none mb-4 hidden" style="text-align:left;display:none;width:100%;padding:8px;border:1px solid #E8D5B7;border-radius:8px;font-family:inherit;font-size:inherit"></textarea>
      <div class="flex gap-3">
        <button type="button" onclick="closeModal('hold-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-danger flex-1 justify-center">Confirm Hold</button>
      </div>
    </form>
  </div>
</div>

<!-- File view modal -->
<div id="sa-file-modal" class="file-viewer-overlay hidden" role="dialog" aria-modal="true" aria-label="Uploaded document preview">
  <button type="button" onclick="closeModal('sa-file-modal')" class="file-viewer-close" aria-label="Close file preview" title="Close preview">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
      <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
    </svg>
  </button>
  <div id="sa-file-content" class="file-viewer-content"></div>
  <a id="sa-download-link" href="" download class="file-viewer-download">Download File</a>
</div>

<script>
const saData = <?= json_encode($saRequests) ?>;
let selectedSAId = null;

function selectSAReq(row) {
    document.querySelectorAll('.sa-row').forEach(r => r.style.background = '');
    row.style.background = '#FFF0F0';
    selectedSAId = row.dataset.id;
    const req = saData.find(r => r.id === selectedSAId);
    if (!req) return;
    renderSADetail(req);
}

// Auto-load request from URL parameter (for notification links)
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const requestId = urlParams.get('id');
    
    if (requestId) {
        // First, try to find in current page data
        const rows = document.querySelectorAll('.sa-row');
        let found = false;
        
        rows.forEach(row => {
            if (String(row.dataset.id) === String(requestId)) {
                selectSAReq(row);
                row.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                found = true;
            }
        });
        
        // If not found on current page, check the data
        if (!found) {
            const reqInData = saData.find(r => String(r.id) === String(requestId));
            if (reqInData) {
                selectedSAId = requestId;
                renderSADetail(reqInData);
                const detPane = document.getElementById('sa-detail');
                if (detPane) {
                    detPane.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            } else {
                // Fetch from server
                fetch('?ajax=get_request&req_id=' + encodeURIComponent(requestId))
                    .then(response => response.json())
                    .then(data => {
                        if (data && !data.error) {
                            selectedSAId = requestId;
                            renderSADetail(data);
                            const detPane = document.getElementById('sa-detail');
                            if (detPane) {
                                detPane.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            }
                        }
                    })
                    .catch(err => console.error('Error loading request:', err));
            }
        }
    }
});

function renderSADetail(req) {
    document.getElementById('sa-empty').style.display = 'none';
    const det = document.getElementById('sa-detail');
    det.style.display = '';

    const cleared = !!(req.accountantCleared || req.accountCleared);
    const balance = Number(req.remaining_balance);
    const hasBalance = !Number.isNaN(balance);

    // The payment plan the student is on, as the accounting file spells it.
    const planNames = { A: 'Cash', B: 'Semestral', C: 'Quarterly', D: 'Monthly' };
    const planLetter = String(req.plan || '').trim().toUpperCase();
    const planLabel = planNames[planLetter]
        ? `<span class="sa-plan"><b>${planLetter}</b>${planNames[planLetter]}</span>`
        : '<span class="rd-chip rd-chip-wait">Not on file</span>';
    const tuition = Number(req.tuition_gross);

    const groups = [
        ['Student', [
            ['LRN', req.studentId],
            ['Class', req.section || '—'],
            ['School Year', req.school_year || '—'],
            ['Adviser', req.adviser || '—'],
        ]],
        ['Payment plan', [
            ['Plan', planLabel, true],
            ['Tuition', Number.isNaN(tuition) || tuition <= 0
                ? '—'
                : 'PHP ' + tuition.toLocaleString('en-US', { maximumFractionDigits: 0 })],
        ]],
        ['Request', [
            ['Document', req.type],
            ['Purpose', req.purpose || '—'],
            ['Date Filed', formatSADate(req.date)],
        ]],
        ['Clearance', [
            ['Registrar stage', req.status],
            ['Accountant', cleared
                ? '<span class="rd-chip rd-chip-ok">Cleared</span>'
                : '<span class="rd-chip rd-chip-wait">Needs review</span>', true],
        ]],
    ];

    const groupsHTML = groups.map(([title, rows]) => `
      <section class="rd-group">
        <h4 class="rd-group-title">${title}</h4>
        ${rows.map(([label, value, isHtml]) => `
          <div class="rd-row">
            <span class="rd-label">${label}</span>
            <span class="rd-value">${isHtml ? value : escapeSA(value)}</span>
          </div>`).join('')}
      </section>`).join('');

    // The balance is the decision this page exists to make, so it is stated
    // once, plainly, rather than buried among the other rows.
    let balanceHTML;
    if (!hasBalance) {
        balanceHTML = `<div class="sa-balance sa-balance-unknown">
            <span class="sa-balance-label">No balance on file</span>
            <span class="sa-balance-note">No balance record has been uploaded for this student.</span>
          </div>`;
    } else if (balance > 0) {
        balanceHTML = `<div class="sa-balance sa-balance-due">
            <span class="sa-balance-label">Outstanding balance</span>
            <span class="sa-balance-amount">PHP ${balance.toLocaleString('en-US', { maximumFractionDigits: 0 })}</span>
            <span class="sa-balance-note">Settle with Accounting before clearing this request.</span>
          </div>`;
    } else {
        balanceHTML = `<div class="sa-balance sa-balance-clear">
            <span class="sa-balance-label">Account clear</span>
            <span class="sa-balance-amount">PHP 0</span>
            <span class="sa-balance-note">Nothing outstanding for this student.</span>
          </div>`;
    }

    const extrasHTML = `
      <section class="rd-group rd-group-card">
        <h4 class="rd-group-title">Attachment</h4>
        ${req.uploaded_file
            ? `<button type="button" class="rd-file" onclick="viewSAFile('${req.uploaded_file}')" title="Open ${escapeSA(req.uploaded_file)}">
                 <span class="rd-fileicon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg></span>
                 <span class="rd-file-text">
                   <span class="rd-file-name">${escapeSA(req.uploaded_file)}</span>
                   <span class="rd-file-hint">Tap to view</span>
                 </span>
                 <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
               </button>`
            : `<p class="rd-none">No file was attached to this request.</p>`}
      </section>
      <section class="rd-group rd-group-card">
        <h4 class="rd-group-title">Remarks</h4>
        ${req.remarks ? `<p class="rd-note">${escapeSA(req.remarks)}</p>` : `<p class="rd-none">No remarks were added.</p>`}
      </section>`;

    let actionsHTML = '';
    if (['Sent to Accountant', 'On Hold'].includes(req.status)) {
        actionsHTML += `
        <form method="POST" style="flex:1 1 auto">
          <input type="hidden" name="sa_action" value="clear">
          <input type="hidden" name="req_id" value="${req.id}">
          <button type="submit" class="btn-success w-full justify-center">Clear to Registrar</button>
        </form>`;
        if (req.status === 'Sent to Accountant') {
            actionsHTML += `<button onclick="document.getElementById('hold-req-id').value='${req.id}';openModal('hold-modal')" class="rd-danger flex-1 justify-center">Mark as On Hold</button>`;
        }
    } else {
        actionsHTML += `<p class="rd-banner" style="background:#F3F4F6;color:#4B5563">Nothing to do at this stage — this request does not need Accountant review.</p>`;
    }
    if (req.status === 'On Hold') {
        actionsHTML += `<p class="rd-banner" style="background:#FFE4E6;color:#9F1239">The student has been notified about the hold.</p>`;
    }
    if (req.status === 'Cleared to Registrar') {
        actionsHTML += `<p class="rd-banner rd-banner-ok">Cleared and sent back to the Registrar.</p>`;
    }

    const tone = saStatusTone(req.status);

    det.innerHTML = `
    <div class="rd-card">
      <div class="rd-head">
        <div class="rd-head-text">
          <h3 class="rd-student">${escapeSA(req.student)}</h3>
          <p class="rd-ref">${escapeSA(req.id)}</p>
        </div>
        <button class="rd-close" aria-label="Close details"
                onclick="document.getElementById('sa-detail').style.display='none';document.getElementById('sa-empty').style.display=''">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div class="rd-statusbar" style="background:${tone.bg}">
        <span class="rd-dot" style="background:${tone.dot}"></span>
        <span style="color:${tone.color}">${escapeSA(req.status)}</span>
      </div>
      <div class="rd-body">
        ${balanceHTML}
        ${groupsHTML}
        ${extrasHTML}
      </div>
      <div class="rd-foot">
        <p class="rd-foot-title">Actions</p>
        <div class="rd-actions">${actionsHTML}</div>
      </div>
    </div>`;
}

/** Escape anything reaching the panel as text. */
function escapeSA(value) {
    return String(value ?? '').replace(/[&<>"']/g, c => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

function formatSADate(value) {
    const d = new Date(String(value) + 'T00:00:00');
    return isNaN(d) ? String(value)
        : d.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' });
}

/** The palette the status badges use everywhere else. */
function saStatusTone(status) {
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

function viewSAFile(filename) {
    const path = `../student/uploads/${filename}`;
    const ext = filename.split('.').pop().toLowerCase();
    const isImage = ['jpg','jpeg','png','gif','bmp','webp'].includes(ext);
    
    if (isImage) {
      document.getElementById('sa-file-content').innerHTML = `<img src="${path}" alt="Uploaded document" class="max-w-full max-h-full object-contain">`;
    } else {
        document.getElementById('sa-file-content').innerHTML = `<p class="text-xs" style="color:#7A5C62">File type not directly viewable. Download to view.</p>`;
    }
    document.getElementById('sa-download-link').href = path;
    document.getElementById('sa-download-link').download = filename;
    openModal('sa-file-modal');
}

// Navigate to a specific request (from notification or direct call)
// Handles requests on different pages by fetching data via API
function navigateSARequest(requestId) {
    // First try to find it in the current page's data
    const req = saData.find(r => r.id === requestId);
    if (req) {
        const row = document.querySelector(`[data-id="${requestId}"]`);
        if (row) {
            selectSAReq(row);
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
    }
    
    // If not found in current page, fetch from API
    fetch(`/Doc1/api/get_request.php?id=${encodeURIComponent(requestId)}`, {
        method: 'GET',
        credentials: 'include'
    })
    .then(response => response.json())
    .then(data => {
        if (data.success && data.request) {
            // Display the request in detail pane even if it's not on current page
            document.getElementById('sa-empty').style.display = 'none';
            renderSADetail(data.request);
        }
    })
    .catch(error => console.error('Error fetching request:', error));
}

document.getElementById('sa-search').addEventListener('input', function() {
    const q = this.value.toLowerCase();
    document.querySelectorAll('.sa-row').forEach(row => {
        row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
    // Drop date headings whose rows have all been filtered away.
    document.querySelectorAll('.sa-group').forEach(head => {
        const populated = Array.from(document.querySelectorAll('.sa-row'))
            .some(r => r.dataset.group === head.dataset.group && r.style.display !== 'none');
        head.style.display = populated ? '' : 'none';
    });
});


// Filter pills


// Handle hold reason dropdown
document.getElementById('hold-reason-select').addEventListener('change', function() {
    const customTextarea = document.getElementById('hold-reason-custom');
    if (this.value === 'Custom reason') {
        customTextarea.style.display = 'block';
        customTextarea.required = true;
    } else {
        customTextarea.style.display = 'none';
        customTextarea.required = false;
        customTextarea.value = '';
    }
});

// Handle hold form submission
document.querySelector('#hold-modal form').addEventListener('submit', function(e) {
    const select = document.getElementById('hold-reason-select');
    const customInput = document.getElementById('hold-reason-custom');
    
    if (select.value === 'Custom reason') {
        if (!customInput.value.trim()) {
            e.preventDefault();
            alert('Please enter a custom reason');
            return;
        }
        // Set the textarea value to the custom input
        const hiddenInput = document.createElement('input');
        hiddenInput.type = 'hidden';
        hiddenInput.name = 'hold_reason';
        hiddenInput.value = customInput.value;
        // Remove old hidden input if exists
        const oldInput = this.querySelector('input[name="hold_reason"][type="hidden"]');
        if (oldInput) oldInput.remove();
        this.appendChild(hiddenInput);
    } else if (select.value) {
        // Use the selected option value as the reason
        const hiddenInput = document.createElement('input');
        hiddenInput.type = 'hidden';
        hiddenInput.name = 'hold_reason';
        hiddenInput.value = select.value;
        // Remove old hidden input if exists
        const oldInput = this.querySelector('input[name="hold_reason"][type="hidden"]');
        if (oldInput) oldInput.remove();
        this.appendChild(hiddenInput);
    }
});
</script>

<?php renderRequestCalendarModal($dateFilter, $calendarParams); ?>

<?php include '../includes/layout_end.php'; ?>
