<?php
require_once __DIR__ . '/config.php';

$helpRole = $user['role'] ?? '';
$helpUser = $user ?? currentUser() ?? [];
$helpSettingsHref = APP_BASE . '/' . ($helpRole === 'superadmin' ? 'superadmin' : 'admin') . '/settings.php';
$pageTitle = 'Help Center';
$db = getDBConnection();
ensureHelpTables($db);
ensureNotificationsRequestIdColumn($db);
ensureUserSettingsTable($db);

/** Link that keeps the current filter, search and sort. */
function helpUrl(array $overrides = []): string {
    $params = array_intersect_key($_GET, array_flip(['filter', 'sort', 'page', 'q']));
    $params = array_merge($params, $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    if (($params['filter'] ?? 'all') === 'all') unset($params['filter']);
    if (($params['sort'] ?? 'new') === 'new')   unset($params['sort']);
    if ((int) ($params['page'] ?? 1) === 1)     unset($params['page']);
    return 'help.php' . ($params ? '?' . http_build_query($params) : '');
}

/** "5m ago", "3h ago", "2d ago", then a short date. */
function helpAgo(string $datetime): string {
    $ts = strtotime($datetime);
    if ($ts === false) return '';
    $diff = max(0, time() - $ts);
    if ($diff < 60)        return 'Just now';
    if ($diff < 3600)      return floor($diff / 60) . 'm ago';
    if ($diff < 86400)     return floor($diff / 3600) . 'h ago';
    if ($diff < 7 * 86400) return floor($diff / 86400) . 'd ago';
    return date('M j', $ts) . (date('Y', $ts) !== date('Y') ? ', ' . date('Y', $ts) : '');
}

/** Up to two initials for the avatar circle. */
function helpInitials(string $name): string {
    $words = preg_split('/\s+/', trim($name)) ?: [];
    $letters = array_map(static fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(array_filter($words), 0, 2));
    return implode('', $letters) ?: 'S';
}

// ── Reply ─────────────────────────────────────────────────
// The form posts back to the current view, then redirects, so refreshing the
// page can never send the same reply twice.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    if (($_POST['action'] ?? '') === 'reply_request') {
        $requestId = (int) ($_POST['request_id'] ?? 0);
        $response = trim((string) ($_POST['response'] ?? ''));
        // Text pasted from Word or older tools can arrive as Windows-1252; the
        // column only takes UTF-8, so convert it rather than fail the save.
        if (!mb_check_encoding($response, 'UTF-8')) {
            $response = mb_convert_encoding($response, 'UTF-8', 'Windows-1252');
        }
        $requestStmt = $db->prepare('SELECT student_id, subject, message, status FROM help_requests WHERE id = ?');
        $requestStmt->execute([$requestId]);
        $helpRequest = $requestStmt->fetch(PDO::FETCH_ASSOC);

        if (!$helpRequest) {
            $_SESSION['message'] = 'That help request no longer exists.';
            $_SESSION['message_type'] = 'error';
        } elseif ($response === '') {
            $_SESSION['message'] = 'Write a reply before sending.';
            $_SESSION['message_type'] = 'error';
        } elseif (mb_strlen($response) > 5000) {
            $_SESSION['message'] = 'Keep the reply under 5,000 characters.';
            $_SESSION['message_type'] = 'error';
        } else {
            $wasAnswered = $helpRequest['status'] === 'answered';
            $stmt = $db->prepare("UPDATE help_requests SET response = ?, status = 'answered', responded_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$response, (int) ($helpUser['id'] ?? 0), $requestId]);
            // The student's notification carries the whole exchange; the reply
            // modal parses this exact layout.
            $notificationStmt = $db->prepare('INSERT INTO notifications (user_id, request_id, type, title, message) VALUES (?, ?, ?, ?, ?)');
            $notificationStmt->execute([
                (int) $helpRequest['student_id'],
                (string) $requestId,
                'help_reply',
                'Reply to your help request',
                "Your question:\n" . $helpRequest['subject'] . "\n\n" . $helpRequest['message'] . "\n\nRegistrar reply:\n" . $response,
            ]);
            if (!empty($helpUser['name'])) {
                addLog($db, $helpUser['name'], $helpRole, $wasAnswered ? 'Updated Help Reply' : 'Replied to Help Request', 'help', 'Request #' . $requestId);
            }
            $_SESSION['message'] = $wasAnswered ? 'Reply updated. The student has been notified.' : 'Reply sent. The student has been notified.';
            $_SESSION['message_type'] = 'success';
        }
    }
    header('Location: ' . helpUrl());
    exit;
}

// ── Queue view ────────────────────────────────────────────
// Filter, search, sort and pagination all happen in SQL, so the controls act
// on every request rather than just the ones on screen.
$helpFilters = ['all' => 'All', 'pending' => 'Needs reply', 'answered' => 'Answered'];
$helpFilter = array_key_exists($_GET['filter'] ?? '', $helpFilters) ? $_GET['filter'] : 'all';
$helpSort = ($_GET['sort'] ?? 'new') === 'old' ? 'old' : 'new';
$helpPage = max(1, (int) ($_GET['page'] ?? 1));
$helpQuery = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$helpPerPage = 10;

$searchSql = '';
$searchArgs = [];
if ($helpQuery !== '') {
    $like = '%' . $helpQuery . '%';
    $searchSql = " AND (hr.subject LIKE :q1 OR hr.message LIKE :q2 OR CONCAT_WS(' ', u.first_name, u.last_name) LIKE :q3 OR u.email LIKE :q4)";
    $searchArgs = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
}
$fromSql = 'FROM help_requests hr LEFT JOIN users u ON u.id = hr.student_id WHERE 1=1';

// Tab counts follow the search, so each number is what that tab would show.
$helpCounts = ['all' => 0, 'pending' => 0, 'answered' => 0];
$countStmt = $db->prepare("SELECT hr.status, COUNT(*) AS c $fromSql $searchSql GROUP BY hr.status");
$countStmt->execute($searchArgs);
foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $countRow) {
    if (isset($helpCounts[$countRow['status']])) $helpCounts[$countRow['status']] = (int) $countRow['c'];
    $helpCounts['all'] += (int) $countRow['c'];
}

// Headline figures describe the whole inbox, not the current search.
$stats = $db->query(
    "SELECT SUM(status = 'pending') AS waiting,
            MIN(CASE WHEN status = 'pending' THEN created_at END) AS oldest_waiting,
            SUM(status = 'answered' AND updated_at >= NOW() - INTERVAL 7 DAY) AS answered_week
     FROM help_requests"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$helpTotal = $helpCounts[$helpFilter] ?? 0;
$helpPages = max(1, (int) ceil($helpTotal / $helpPerPage));
$helpPage = min($helpPage, $helpPages);
$helpOffset = ($helpPage - 1) * $helpPerPage;

$statusSql = $helpFilter === 'all' ? '' : ' AND hr.status = :status';
$statusArgs = $helpFilter === 'all' ? [] : [':status' => $helpFilter];
// Unanswered questions stay on top of either sort order; they are the work.
$orderSql = "ORDER BY CASE WHEN hr.status = 'pending' THEN 0 ELSE 1 END, hr.created_at " . ($helpSort === 'old' ? 'ASC' : 'DESC');

$selectSql = "SELECT hr.*, CONCAT_WS(' ', u.first_name, u.last_name) AS student_name, u.email, us.avatar_color,
                     CASE WHEN hrr.user_id IS NULL THEN 0 ELSE 1 END AS is_seen
              FROM help_requests hr
              LEFT JOIN users u ON u.id = hr.student_id
              LEFT JOIN user_settings us ON us.user_id = hr.student_id
              LEFT JOIN help_request_reads hrr ON hrr.request_id = hr.id AND hrr.user_id = :viewer
              WHERE 1=1";
$requestStmt = $db->prepare("$selectSql $statusSql $searchSql $orderSql LIMIT $helpPerPage OFFSET $helpOffset");
$requestStmt->execute($statusArgs + $searchArgs + [':viewer' => (int) ($helpUser['id'] ?? 0)]);
$requests = $requestStmt->fetchAll(PDO::FETCH_ASSOC);

$statusLabels = ['pending' => 'Needs reply', 'answered' => 'Answered', 'closed' => 'Closed'];

/** Everything the reply modal needs about one request. */
function helpPayload(array $r, array $statusLabels): array {
    $name = trim((string) ($r['student_name'] ?? '')) ?: 'Student';
    return [
        'id'           => (int) $r['id'],
        'subject'      => (string) $r['subject'],
        'message'      => (string) $r['message'],
        'response'     => (string) ($r['response'] ?? ''),
        'status'       => (string) $r['status'],
        'status_label' => $statusLabels[$r['status']] ?? ucfirst((string) $r['status']),
        'student_name' => $name,
        'email'        => (string) ($r['email'] ?? ''),
        // The colour the student picked for their initials on the Profile page.
        'avatar_color' => avatarColorFor($r['avatar_color'] ?? null),
        'created'      => date('M j, Y · g:i A', strtotime($r['created_at'])),
        'updated'      => !empty($r['response']) && !empty($r['updated_at']) ? helpAgo($r['updated_at']) : '',
    ];
}

// A link from the help popover (?request=ID) opens that request straight away,
// even when it is not on the current page of the list.
$focusPayload = null;
$focusId = (int) ($_GET['request'] ?? 0);
if ($focusId > 0) {
    $focusStmt = $db->prepare("$selectSql AND hr.id = :fid");
    $focusStmt->execute([':viewer' => (int) ($helpUser['id'] ?? 0), ':fid' => $focusId]);
    if ($focusRow = $focusStmt->fetch(PDO::FETCH_ASSOC)) {
        $focusPayload = helpPayload($focusRow, $statusLabels);
        $focusPayload['is_seen'] = (int) $focusRow['is_seen'];
    }
}

$waitingCount = (int) ($stats['waiting'] ?? 0);
$oldestWaiting = !empty($stats['oldest_waiting']) ? helpAgo($stats['oldest_waiting']) : '';
$answeredWeek = (int) ($stats['answered_week'] ?? 0);

include __DIR__ . '/layout.php';
?>
<div class="hp w-full px-6 flex flex-col h-full min-h-0">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5 flex-shrink-0">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Help Center</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Answer student questions. Replies reach the student in their notifications.</p>
    </div>
    <a href="<?= htmlspecialchars($helpSettingsHref) ?>" class="btn-outline text-sm">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
      Manage Guide Topics
    </a>
  </div>

  <!-- Headline figures -->
  <div class="hp-stats">
    <div class="hp-stat">
      <span class="hp-stat-icon" style="background:#FEF3C7;color:#92400E"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
      <span><span class="hp-stat-value"><?= $waitingCount ?></span><span class="hp-stat-label">Waiting for a reply</span></span>
    </div>
    <div class="hp-stat">
      <span class="hp-stat-icon" style="background:#FFE4E6;color:#9F1239"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
      <span><span class="hp-stat-value"><?= $oldestWaiting !== '' ? htmlspecialchars($oldestWaiting) : '—' ?></span><span class="hp-stat-label">Oldest unanswered question</span></span>
    </div>
    <div class="hp-stat">
      <span class="hp-stat-icon" style="background:#D1FAE5;color:#065F46"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></span>
      <span><span class="hp-stat-value"><?= $answeredWeek ?></span><span class="hp-stat-label">Answered in the last 7 days</span></span>
    </div>
  </div>

  <section class="hp-card">
    <div class="hp-bar">
      <nav class="hp-tabs" aria-label="Filter requests">
        <?php foreach ($helpFilters as $key => $label): $on = $helpFilter === $key; ?>
        <a href="<?= htmlspecialchars(helpUrl(['filter' => $key, 'page' => 1])) ?>" class="hp-tab<?= $on ? ' is-on' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>>
          <?= $label ?> <span class="hp-tab-count"><?= (int) ($helpCounts[$key] ?? 0) ?></span>
        </a>
        <?php endforeach; ?>
      </nav>
      <div class="hp-tools">
        <form method="get" class="hp-search" role="search">
          <?php if ($helpFilter !== 'all'): ?><input type="hidden" name="filter" value="<?= htmlspecialchars($helpFilter) ?>"><?php endif; ?>
          <?php if ($helpSort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="hp-search" name="q" value="<?= htmlspecialchars($helpQuery) ?>" placeholder="Search questions or students..." aria-label="Search help requests" autocomplete="off">
          <?php if ($helpQuery !== ''): ?><a href="<?= htmlspecialchars(helpUrl(['q' => '', 'page' => 1])) ?>" class="hp-search-clear" aria-label="Clear search">&times;</a><?php endif; ?>
        </form>
        <a href="<?= htmlspecialchars(helpUrl(['sort' => $helpSort === 'old' ? 'new' : 'old', 'page' => 1])) ?>"
           class="btn-outline text-xs" style="padding:.4rem .75rem;flex-shrink:0" title="Sort by date received">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"<?= $helpSort === 'old' ? ' style="transform:scaleY(-1)"' : '' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
          <span class="sort-label"><span><?= $helpSort === 'old' ? 'Oldest first' : 'Newest first' ?></span><span aria-hidden="true"><?= $helpSort === 'old' ? 'Newest first' : 'Oldest first' ?></span></span>
        </a>
      </div>
    </div>

    <div class="hp-list" id="help-request-queue">
      <?php foreach ($requests as $request):
        $payload = helpPayload($request, $statusLabels);
        $isNew = $request['status'] === 'pending' && empty($request['is_seen']);
      ?>
      <button type="button" class="hp-row<?= $isNew ? ' is-new' : '' ?>" id="help-request-<?= (int) $request['id'] ?>" data-id="<?= (int) $request['id'] ?>"
              data-help="<?= htmlspecialchars(json_encode($payload), ENT_QUOTES) ?>" onclick="openHelpRequest(this)">
        <span class="hp-avatar" style="background:<?= htmlspecialchars($payload['avatar_color']) ?>"><?= htmlspecialchars(helpInitials($payload['student_name'])) ?></span>
        <span class="hp-row-main">
          <span class="hp-row-top">
            <span class="hp-row-subject"><?= htmlspecialchars($request['subject']) ?></span>
            <?php if ($isNew): ?><span class="hp-new">New</span><?php endif; ?>
          </span>
          <span class="hp-row-preview"><?= htmlspecialchars(preg_replace('/\s+/', ' ', $request['message'])) ?></span>
          <span class="hp-row-meta"><?= htmlspecialchars($payload['student_name']) ?><?= $payload['email'] !== '' ? ' · ' . htmlspecialchars($payload['email']) : '' ?></span>
        </span>
        <span class="hp-row-side">
          <span class="hp-status is-<?= htmlspecialchars($request['status']) ?>"><?= htmlspecialchars($payload['status_label']) ?></span>
          <span class="hp-row-time" title="<?= htmlspecialchars($payload['created']) ?>"><?= htmlspecialchars(helpAgo($request['created_at'])) ?></span>
        </span>
      </button>
      <?php endforeach; ?>

      <?php if (!$requests): ?>
      <div class="hp-empty">
        <span class="hp-empty-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
        <?php if ($helpQuery !== ''): ?>
        <p class="hp-empty-title">No matches</p>
        <p class="hp-empty-text">No request matches &ldquo;<?= htmlspecialchars($helpQuery) ?>&rdquo;.</p>
        <?php elseif ($helpFilter === 'pending'): ?>
        <p class="hp-empty-title">All caught up</p>
        <p class="hp-empty-text">Every student question has been answered.</p>
        <?php else: ?>
        <p class="hp-empty-title">No questions yet</p>
        <p class="hp-empty-text">Questions students send from the help icon will appear here.</p>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="hp-foot">
      <p class="text-xs" style="color:#9B7A82">
        <?php if ($helpTotal > 0): ?>
          Showing <?= $helpOffset + 1 ?>&ndash;<?= min($helpOffset + count($requests), $helpTotal) ?> of <?= $helpTotal ?> requests
        <?php else: ?>
          No requests to show
        <?php endif; ?>
      </p>
      <div class="flex items-center gap-1.5">
        <?php $pageLink = static function (int $target, string $text, bool $disabled = false, bool $current = false): void {
            if ($disabled) { echo '<span class="hp-page-btn is-disabled">' . $text . '</span>'; return; }
            echo '<a href="' . htmlspecialchars(helpUrl(['page' => $target])) . '" class="hp-page-btn' . ($current ? ' is-on' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . $text . '</a>';
        }; ?>
        <?php $pageLink($helpPage - 1, '&lsaquo; Prev', $helpPage <= 1); ?>
        <?php for ($i = max(1, $helpPage - 2); $i <= min($helpPages, $helpPage + 2); $i++) $pageLink($i, (string) $i, false, $i === $helpPage); ?>
        <?php $pageLink($helpPage + 1, 'Next &rsaquo;', $helpPage >= $helpPages); ?>
      </div>
    </div>
  </section>
</div>

<!-- Reply -->
<div id="help-request-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="hp-modal-subject">
  <div class="hp-modal">
    <div class="hp-modal-head">
      <span class="hp-avatar hp-avatar-lg" id="hp-modal-avatar"></span>
      <div class="hp-modal-who">
        <p class="hp-modal-name" id="hp-modal-name"></p>
        <p class="hp-modal-sub" id="hp-modal-sub"></p>
      </div>
      <span class="hp-status" id="hp-modal-status"></span>
      <button type="button" class="hc-close" onclick="closeModal('help-request-modal')" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <form method="post" action="<?= htmlspecialchars(helpUrl()) ?>" class="hp-modal-form">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="reply_request">
      <input type="hidden" name="request_id" id="hp-modal-id">
      <div class="hp-modal-body">
        <div class="hp-question">
          <p class="hp-block-label">Question</p>
          <h3 id="hp-modal-subject" class="hp-question-subject"></h3>
          <p id="hp-modal-message" class="hp-question-text"></p>
        </div>
        <div class="hp-current" id="hp-modal-current" hidden>
          <p class="hp-block-label">Current reply <span id="hp-modal-replied"></span></p>
          <p id="hp-modal-reply" class="hp-question-text"></p>
        </div>
        <div>
          <div class="hp-compose-head">
            <label for="hp-modal-response" class="hp-block-label" id="hp-modal-compose-label">Your reply</label>
            <span class="hp-count" id="hp-modal-count">0 / 5000</span>
          </div>
          <textarea id="hp-modal-response" name="response" required maxlength="5000" rows="6" class="form-input hp-textarea" placeholder="Answer clearly and say what the student should do next."></textarea>
          <p class="hp-hint">The student receives this in their notifications.</p>
        </div>
      </div>
      <div class="hp-modal-foot">
        <button type="button" class="btn-outline" onclick="closeModal('help-request-modal')">Cancel</button>
        <button type="submit" class="btn-primary" id="hp-modal-submit">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          <span id="hp-modal-submit-label">Send reply</span>
        </button>
      </div>
    </form>
  </div>
</div>

<style>
  .hp-stats { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.75rem; margin-bottom:1rem; flex-shrink:0; }
  .hp-stat { display:flex; align-items:center; gap:.75rem; padding:.8rem 1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; }
  .hp-stat > span:last-child { display:flex; flex-direction:column; min-width:0; }
  .hp-stat-icon { width:2.3rem; height:2.3rem; border-radius:.7rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
  .hp-stat-value { font-size:1.2rem; font-weight:700; line-height:1.15; color:var(--ink); }
  .hp-stat-label { font-size:.74rem; color:#7A5C62; }

  .hp-card { flex:1 1 auto; min-height:20rem; display:flex; flex-direction:column; overflow:hidden; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; margin-bottom:.25rem; }
  .hp-bar { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.6rem; padding:.7rem 1rem; border-bottom:1px solid #F0E2CF; flex-shrink:0; }
  .hp-tabs { display:inline-flex; gap:.2rem; padding:.2rem; background:#FFF8F0; border:1px solid #E8D5B7; border-radius:.75rem; }
  .hp-tab { display:inline-flex; align-items:center; gap:.4rem; padding:.35rem .75rem; border-radius:.55rem; font-size:.78rem; font-weight:500; color:#7A5C62; white-space:nowrap; }
  .hp-tab:hover { color:var(--brand); }
  .hp-tab.is-on { background:#FFFFFF; color:var(--brand); font-weight:600; box-shadow:0 1px 3px rgba(61,0,16,.12); }
  .hp-tab-count { min-width:1.3rem; padding:0 .35rem; border-radius:999px; background:#F5E6CC; color:var(--brand); font-size:.66rem; font-weight:600; line-height:1.15rem; text-align:center; }
  .hp-tab.is-on .hp-tab-count { background:var(--brand); color:#FFF8F0; }
  .hp-tools { display:flex; align-items:center; gap:.45rem; flex:1 1 18rem; justify-content:flex-end; min-width:0; }
  .hp-search { position:relative; flex:1 1 12rem; max-width:19rem; }
  .hp-search svg { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .hp-search input { width:100%; padding:.45rem 1.9rem .45rem 2rem; font-size:.8rem; color:var(--ink); background:#FFF8F0; border:1px solid #E8D5B7; border-radius:.65rem; outline:none; }
  .hp-search input:focus { background:#FFFFFF; border-color:var(--brand); }
  .hp-search-clear { position:absolute; right:.6rem; top:50%; transform:translateY(-50%); font-size:1.05rem; line-height:1; color:#9B7A82; }
  .hp-search-clear:hover { color:var(--brand); }

  .hp-list { flex:1 1 auto; min-height:0; overflow-y:auto; scrollbar-width:thin; scrollbar-color:#D4AF8F #FFF8F0; }
  .hp-row { position:relative; width:100%; display:flex; align-items:center; gap:.85rem; padding:.8rem 1.1rem; text-align:left; background:#FFFFFF; border-bottom:1px solid #F5EADB; transition:background .12s; }
  .hp-row:hover { background:#FFFAF5; }
  .hp-row:focus-visible { outline:2px solid var(--brand); outline-offset:-2px; }
  .hp-row.is-new::before { content:''; position:absolute; left:0; top:.6rem; bottom:.6rem; width:3px; border-radius:0 3px 3px 0; background:var(--brand); }
  .hp-avatar { width:2.2rem; height:2.2rem; border-radius:999px; display:flex; align-items:center; justify-content:center; flex-shrink:0; background:var(--brand); color:#FFF8F0; font-size:.72rem; font-weight:700; }
  .hp-avatar-lg { width:2.6rem; height:2.6rem; font-size:.82rem; }
  .hp-row-main { flex:1; min-width:0; display:flex; flex-direction:column; gap:.1rem; }
  .hp-row-top { display:flex; align-items:center; gap:.45rem; min-width:0; }
  .hp-row-subject { font-size:.88rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hp-row.is-new .hp-row-subject { font-weight:700; }
  .hp-new { flex-shrink:0; padding:.05rem .4rem; border-radius:999px; background:var(--brand); color:#FFF8F0; font-size:.62rem; font-weight:700; }
  .hp-row-preview { font-size:.8rem; color:#5A4044; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hp-row-meta { font-size:.72rem; color:#9B7A82; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hp-row-side { display:flex; flex-direction:column; align-items:flex-end; gap:.3rem; flex-shrink:0; }
  .hp-row-time { font-size:.72rem; color:#9B7A82; white-space:nowrap; }
  .hp-status { display:inline-flex; align-items:center; gap:.35rem; padding:.15rem .55rem; border-radius:999px; font-size:.7rem; font-weight:600; white-space:nowrap; flex-shrink:0; }
  .hp-status::before { content:''; width:.4rem; height:.4rem; border-radius:999px; background:currentColor; }
  .hp-status.is-pending { background:#FEF3C7; color:#92400E; }
  .hp-status.is-answered { background:#D1FAE5; color:#065F46; }
  .hp-status.is-closed { background:#F3F4F6; color:#4B5563; }
  .hp-empty { padding:3.5rem 1rem; text-align:center; }
  .hp-empty-icon { width:3rem; height:3rem; margin:0 auto .75rem; border-radius:1rem; display:flex; align-items:center; justify-content:center; background:#F5E6CC; color:var(--brand); }
  .hp-empty-title { font-size:.95rem; font-weight:700; color:var(--ink); }
  .hp-empty-text { margin-top:.2rem; font-size:.82rem; color:#9B7A82; }

  .hp-foot { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem; padding:.65rem 1rem; border-top:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0; }
  .hp-page-btn { min-width:1.9rem; height:1.9rem; padding:0 .55rem; display:inline-flex; align-items:center; justify-content:center; border-radius:.5rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.74rem; font-weight:500; }
  .hp-page-btn:hover { background:#F5E6CC; }
  .hp-page-btn.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .hp-page-btn.is-disabled { color:#C9B3A0; background:transparent; cursor:default; }

  /* Reply modal */
  .hp-modal { width:min(640px, calc(100vw - 2rem)); max-height:min(760px, calc(100vh - 2rem)); display:flex; flex-direction:column; overflow:hidden; background:#FFFFFF; border-radius:1.1rem; box-shadow:0 24px 64px rgba(61,0,16,.28); }
  .hp-modal-head { display:flex; align-items:center; gap:.75rem; padding:1rem 1.25rem; border-bottom:1px solid #F0E2CF; flex-shrink:0; }
  .hp-modal-who { flex:1; min-width:0; }
  .hp-modal-name { font-size:.95rem; font-weight:700; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hp-modal-sub { font-size:.74rem; color:#9B7A82; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hp-modal-form { flex:1 1 auto; min-height:0; display:flex; flex-direction:column; }
  .hp-modal-body { flex:1 1 auto; min-height:0; overflow-y:auto; padding:1.1rem 1.25rem; display:flex; flex-direction:column; gap:.9rem; scrollbar-width:thin; scrollbar-color:#D4AF8F #FFF8F0; }
  .hp-block-label { font-size:.66rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#9B7A82; }
  .hp-block-label span { font-weight:500; letter-spacing:0; text-transform:none; }
  .hp-question { padding:.9rem 1rem; border-radius:.9rem; background:#FFF8F0; border:1px solid #EFE2D0; }
  .hp-question-subject { margin-top:.25rem; font-size:1rem; font-weight:700; color:var(--ink); overflow-wrap:anywhere; }
  .hp-question-text { margin-top:.3rem; font-size:.87rem; line-height:1.6; color:#5A4044; white-space:pre-line; overflow-wrap:anywhere; }
  .hp-current { padding:.9rem 1rem; border-radius:.9rem; background:#ECFDF5; border:1px solid #BBF7D0; }
  .hp-current[hidden] { display:none; }
  .hp-current .hp-block-label { color:#047857; }
  .hp-current .hp-question-text { color:#064E3B; }
  .hp-compose-head { display:flex; align-items:baseline; justify-content:space-between; margin-bottom:.35rem; }
  .hp-count { font-size:.7rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .hp-textarea { width:100%; min-height:7.5rem; resize:vertical; line-height:1.55; }
  .hp-hint { margin-top:.35rem; font-size:.72rem; color:#9B7A82; }
  .hp-modal-foot { display:flex; justify-content:flex-end; gap:.5rem; padding:.85rem 1.25rem; border-top:1px solid #F0E2CF; background:#FFF8F0; flex-shrink:0; }

  @media (max-width:760px) {
    .hp-stats { grid-template-columns:1fr; }
    .hp-row-meta { display:none; }
    .hp-tools { justify-content:flex-start; }
    .hp-search { max-width:none; }
    .hp-modal-head .hp-status { display:none; }
  }
</style>

<script>
(function () {
  const response = document.getElementById('hp-modal-response');
  const count = document.getElementById('hp-modal-count');

  function initials(name) {
    return (name || 'S').trim().split(/\s+/).slice(0, 2).map((word) => word.charAt(0).toUpperCase()).join('') || 'S';
  }
  function updateCount() {
    count.textContent = response.value.length + ' / ' + (response.maxLength > 0 ? response.maxLength : 5000);
  }

  // Accepts a list row, or the request data itself for a deep link.
  window.openHelpRequest = function (source) {
    const isRow = source && source.dataset && source.dataset.help;
    const data = isRow ? JSON.parse(source.dataset.help) : source;
    if (!data) return;
    document.getElementById('hp-modal-id').value = data.id;
    document.getElementById('hp-modal-avatar').textContent = initials(data.student_name);
    document.getElementById('hp-modal-avatar').style.background = data.avatar_color || '#800020';
    document.getElementById('hp-modal-name').textContent = data.student_name || 'Student';
    document.getElementById('hp-modal-sub').textContent = [data.email, 'Received ' + data.created].filter(Boolean).join(' · ');
    const status = document.getElementById('hp-modal-status');
    status.className = 'hp-status is-' + data.status;
    status.textContent = data.status_label;
    document.getElementById('hp-modal-subject').textContent = data.subject;
    document.getElementById('hp-modal-message').textContent = data.message;

    const answered = Boolean(data.response);
    document.getElementById('hp-modal-current').hidden = !answered;
    document.getElementById('hp-modal-reply').textContent = data.response || '';
    document.getElementById('hp-modal-replied').textContent = answered && data.updated ? '· sent ' + data.updated : '';
    document.getElementById('hp-modal-compose-label').textContent = answered ? 'Edit reply' : 'Your reply';
    document.getElementById('hp-modal-submit-label').textContent = answered ? 'Update reply' : 'Send reply';
    response.value = data.response || '';
    updateCount();
    openModal('help-request-modal');
    setTimeout(() => response.focus(), 60);

    // Opening a new question marks it as seen for this staff member.
    const row = isRow ? source : document.querySelector('.hp-row[data-id="' + data.id + '"]');
    if ((row && row.classList.contains('is-new')) || (!isRow && data.is_seen === 0)) {
      if (row) { row.classList.remove('is-new'); row.querySelector('.hp-new')?.remove(); }
      const body = new URLSearchParams();
      body.append('request_ids[]', data.id);
      fetch('/Doc1/api/mark_help_seen.php', { method: 'POST', body }).catch(() => {});
    }
  };

  response.addEventListener('input', updateCount);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeModal('help-request-modal');
  });

  // Search runs on the server; the list reloads shortly after typing stops.
  const search = document.getElementById('hp-search');
  if (search) {
    let timer;
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => search.form.submit(), 450); });
    if (search.value) { search.focus(); search.setSelectionRange(search.value.length, search.value.length); }
  }

  // Links that name a request open it once the page has loaded; the shared
  // modal helpers in main.js load after this script.
  document.addEventListener('DOMContentLoaded', () => {
    <?php if ($focusPayload): ?>
    openHelpRequest(document.querySelector('.hp-row[data-id="<?= (int) $focusPayload['id'] ?>"]') || <?= json_encode($focusPayload) ?>);
    history.replaceState(null, '', <?= json_encode(helpUrl()) ?>);
    <?php else: ?>
    // Older links point at #help-request-ID.
    const legacy = window.location.hash.match(/^#help-request-(\d+)$/);
    if (legacy) {
      const row = document.querySelector('.hp-row[data-id="' + legacy[1] + '"]');
      if (row) { row.scrollIntoView({ block: 'center' }); openHelpRequest(row); }
      history.replaceState(null, '', window.location.pathname + window.location.search);
    }
    <?php endif; ?>
  });
})();
</script>
<?php include __DIR__ . '/layout_end.php'; ?>
