<?php
/**
 * Announcements — shared by the Registrar and the Accountant
 * (superadmin/announcements.php includes this file).
 */

require_once '../includes/config.php';
$requiredRoles = ['admin', 'superadmin'];
require_once '../includes/auth.php';

$pageTitle = 'Announcements';
$db = getDBConnection();

// Older installs may be missing these columns.
try {
    $columns = $db->query("DESCRIBE announcements")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('created_at', $columns, true)) {
        $db->exec("ALTER TABLE announcements ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER target");
    }
    if (!in_array('updated_at', $columns, true)) {
        $db->exec("ALTER TABLE announcements ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
    }
    if (!in_array('expires_at', $columns, true)) {
        $db->exec("ALTER TABLE announcements ADD COLUMN expires_at TIMESTAMP NULL DEFAULT NULL AFTER updated_at");
    }
    if (!in_array('deleted_at', $columns, true)) {
        $db->exec("ALTER TABLE announcements ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER expires_at");
    }
    if (!in_array('archived_by', $columns, true)) {
        $db->exec("ALTER TABLE announcements ADD COLUMN archived_by INT NULL DEFAULT NULL AFTER deleted_at");
    }
} catch (PDOException $e) {
    // Optional; the page still works against the existing columns.
}

// Keep form limits in step with the database column.
$titleMax = 150;
try {
    $len = $db->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'title'")->fetchColumn();
    if ($len && (int) $len < 1000) $titleMax = (int) $len;
} catch (PDOException $e) {}

$audiences = ['All Students', 'All Staff', 'Everyone'];

/** Send the user back to the list, keeping the view they were on. */
function annRedirect(string $message, string $type = 'success'): void {
    $_SESSION['message'] = $message;
    $_SESSION['message_type'] = $type;
    $back = 'announcements.php';
    $query = array_intersect_key($_POST, array_flip(['return_view', 'return_q', 'return_sort']));
    $params = [];
    if (!empty($query['return_view']) && $query['return_view'] !== 'active') $params['view'] = $query['return_view'];
    if (!empty($query['return_q'])) $params['q'] = $query['return_q'];
    if (!empty($query['return_sort']) && $query['return_sort'] !== 'newest') $params['sort'] = $query['return_sort'];
    header('Location: ' . $back . ($params ? '?' . http_build_query($params) : ''));
    exit;
}

// ── Actions ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $actor  = $user['name'] ?? 'Staff';
    $role   = $user['role'] ?? 'admin';

    if ($action === 'create' || $action === 'edit') {
        $id      = (int) ($_POST['ann_id'] ?? 0);
        // Text pasted from Word or older tools can arrive as Windows-1252;
        // the column only accepts UTF-8, so convert instead of failing.
        $clean = static function (string $value): string {
            $value = trim($value);
            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        };
        $title   = $clean((string) ($_POST['ann_title'] ?? ''));
        $body    = $clean((string) ($_POST['ann_body'] ?? ''));
        $target  = in_array($_POST['ann_target'] ?? '', $audiences, true) ? $_POST['ann_target'] : 'All Students';
        $pinned  = isset($_POST['ann_pinned']) ? 1 : 0;
        $expires = trim($_POST['ann_expires'] ?? '');
        $expiresAt = null;
        if ($expires !== '') {
            $ts = strtotime(str_replace('T', ' ', $expires));
            if ($ts === false) annRedirect('The expiry date is not valid.', 'error');
            if ($ts <= time()) annRedirect('The expiry date must be in the future.', 'error');
            $expiresAt = date('Y-m-d H:i:s', $ts);
        }

        if ($title === '' || $body === '') annRedirect('Add a title and a message before posting.', 'error');
        if (mb_strlen($title) > $titleMax) annRedirect("Keep the title under $titleMax characters.", 'error');

        try {
            if ($action === 'create') {
                $stmt = $db->prepare("INSERT INTO announcements (title, body, target, pinned, author, expires_at) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $body, $target, $pinned, $actor, $expiresAt]);
                $newId = (int) $db->lastInsertId();
                addLog($db, $actor, $role, 'Posted Announcement', 'announcement', $title);
                // Posts meant for students also land in their notifications.
                $sent = 0;
                if (in_array($target, ['All Students', 'Everyone'], true)) {
                    try {
                        $sent = notifyStudentsOfAnnouncement($db, $newId, $title, $body);
                    } catch (PDOException $e) {
                        error_log('Announcement notify error: ' . $e->getMessage());
                    }
                }
                annRedirect($sent > 0 ? 'Announcement posted and sent to ' . $sent . ' student' . ($sent === 1 ? '' : 's') . '.' : 'Announcement posted.');
            }

            // Only live announcements can be edited.
            $stmt = $db->prepare("UPDATE announcements SET title = ?, body = ?, target = ?, pinned = ?, expires_at = ? WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$title, $body, $target, $pinned, $expiresAt, $id]);
            addLog($db, $actor, $role, 'Updated Announcement', 'announcement', $title);
            annRedirect($stmt->rowCount() ? 'Announcement updated.' : 'No changes were saved.', $stmt->rowCount() ? 'success' : 'info');
        } catch (PDOException $e) {
            error_log('Announcement save error: ' . $e->getMessage());
            annRedirect('The announcement could not be saved. Please try again.', 'error');
        }
    }

    if ($action === 'toggle_pin') {
        $id = (int) ($_POST['ann_id'] ?? 0);
        $stmt = $db->prepare("UPDATE announcements SET pinned = 1 - pinned WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $pinnedNow = (int) $db->query("SELECT pinned FROM announcements WHERE id = " . $id)->fetchColumn();
        annRedirect($pinnedNow ? 'Announcement pinned to the top.' : 'Announcement unpinned.');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['ann_id'] ?? 0);
        $ok = archiveRecord($db, 'announcements', (string) $id, $user['id'] ?? null, 'Deleted via ' . $role . ' announcements');
        if ($ok) {
            try { removeAnnouncementNotifications($db, $id); } catch (PDOException $e) { error_log('Announcement notify cleanup error: ' . $e->getMessage()); }
            addLog($db, $actor, $role, 'Deleted Announcement', 'announcement', 'ID ' . $id);
        }
        annRedirect($ok ? 'Announcement moved to the Archive.' : 'The announcement could not be deleted.', $ok ? 'success' : 'error');
    }
}

if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Announcements', $user['role'], 'Accessed announcements management');
}

// ── Listing ────────────────────────────────────────────────
$views = [
    'active'  => 'Active',
    'expired' => 'Expired',
    'deleted' => 'Deleted',
];
$sorts = [
    'newest'   => 'Newest first',
    'oldest'   => 'Oldest first',
    'expiring' => 'Expiring soonest',
];
$view  = array_key_exists($_GET['view'] ?? '', $views) ? $_GET['view'] : 'active';
$sort  = array_key_exists($_GET['sort'] ?? '', $sorts) ? $_GET['sort'] : 'newest';
$query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$viewWhere = [
    'active'  => 'deleted_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())',
    'expired' => 'deleted_at IS NULL AND expires_at IS NOT NULL AND expires_at <= NOW()',
    'deleted' => 'deleted_at IS NOT NULL',
];

$counts = array_fill_keys(array_keys($views), 0);
$overview = ['pinned' => 0, 'expiring' => 0, 'posted30' => 0];
$announcements = [];
try {
    $row = $db->query(
        "SELECT SUM({$viewWhere['active']}) AS active,
                SUM({$viewWhere['expired']}) AS expired,
                SUM({$viewWhere['deleted']}) AS deleted,
                SUM(({$viewWhere['active']}) AND pinned = 1) AS pinned,
                SUM(({$viewWhere['active']}) AND expires_at IS NOT NULL AND expires_at <= NOW() + INTERVAL 7 DAY) AS expiring,
                SUM(deleted_at IS NULL AND created_at >= NOW() - INTERVAL 30 DAY) AS posted30
         FROM announcements"
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach ($counts as $k => $_) $counts[$k] = (int) ($row[$k] ?? 0);
    foreach ($overview as $k => $_) $overview[$k] = (int) ($row[$k] ?? 0);

    $sql = "SELECT * FROM announcements WHERE {$viewWhere[$view]}";
    $args = [];
    if ($query !== '') {
        $sql .= " AND (title LIKE ? OR body LIKE ? OR author LIKE ?)";
        $like = '%' . $query . '%';
        $args = [$like, $like, $like];
    }
    $order = [
        'newest'   => 'created_at DESC',
        'oldest'   => 'created_at ASC',
        'expiring' => 'expires_at IS NULL, expires_at ASC, created_at DESC',
    ][$sort];
    // Pinned posts lead the active list; history views are plain chronology.
    $sql .= ' ORDER BY ' . ($view === 'active' ? 'pinned DESC, ' : '') . ($view === 'deleted' && $sort === 'newest' ? 'deleted_at DESC' : $order) . ' LIMIT 100';
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Announcements list error: ' . $e->getMessage());
    $listError = 'Announcements could not be loaded. Please try again.';
}

/** Link to this page with one filter changed. */
function annHref(array $overrides): string {
    $params = array_merge(array_intersect_key($_GET, array_flip(['view', 'q', 'sort'])), $overrides);
    if (($params['view'] ?? 'active') === 'active') unset($params['view']);
    if (($params['sort'] ?? 'newest') === 'newest') unset($params['sort']);
    if (($params['q'] ?? '') === '') unset($params['q']);
    return 'announcements.php' . ($params ? '?' . http_build_query($params) : '');
}

/** "in 3 days", "2 hours ago" — short relative time for the cards. */
function annRelative(int $ts): string {
    $diff = $ts - time();
    $abs = abs($diff);
    if ($abs < 3600)        { $n = max(1, (int) round($abs / 60));    $unit = 'minute'; }
    elseif ($abs < 86400)   { $n = (int) round($abs / 3600);          $unit = 'hour'; }
    elseif ($abs < 86400 * 45) { $n = (int) round($abs / 86400);      $unit = 'day'; }
    else                    { $n = (int) round($abs / (86400 * 30));  $unit = 'month'; }
    $label = $n . ' ' . $unit . ($n === 1 ? '' : 's');
    return $diff >= 0 ? 'in ' . $label : $label . ' ago';
}

$emptyText = [
    'active'  => ['No active announcements', 'Post an announcement to share news, schedules or reminders.'],
    'expired' => ['Nothing has expired', 'Announcements with an expiry date move here once it passes.'],
    'deleted' => ['No deleted announcements', 'Deleted announcements are kept here and in the Archive.'],
];

include '../includes/layout.php';
?>

<div class="an w-full px-6 pb-8">
  <!-- Header -->
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Announcements</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Share news, schedules and reminders with students and staff</p>
    </div>
    <button type="button" onclick="openAnnouncementForm()" class="btn-primary">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Announcement
    </button>
  </div>

  <div class="an-layout">
    <!-- Main column -->
    <div class="an-main">
      <div class="an-toolbar">
        <nav class="an-tabs" aria-label="Announcement views">
          <?php foreach ($views as $key => $label): $on = $view === $key; ?>
          <a href="<?= htmlspecialchars(annHref(['view' => $key])) ?>" class="an-tab<?= $on ? ' is-on' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>>
            <?= $label ?> <span class="an-tab-count"><?= $counts[$key] ?></span>
          </a>
          <?php endforeach; ?>
        </nav>
        <form method="GET" class="an-filters" role="search">
          <?php if ($view !== 'active'): ?><input type="hidden" name="view" value="<?= htmlspecialchars($view) ?>"><?php endif; ?>
          <div class="an-search">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input type="text" name="q" id="an-search" value="<?= htmlspecialchars($query) ?>" placeholder="Search announcements..." aria-label="Search announcements" autocomplete="off">
            <?php if ($query !== ''): ?><a href="<?= htmlspecialchars(annHref(['q' => ''])) ?>" class="an-search-clear" aria-label="Clear search">&times;</a><?php endif; ?>
          </div>
          <select name="sort" class="an-sort" aria-label="Sort announcements" onchange="this.form.submit()">
            <?php foreach ($sorts as $key => $label): ?>
            <option value="<?= $key ?>" <?= $sort === $key ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <?php if (!empty($listError)): ?>
      <div class="px-4 py-3 rounded-xl text-sm mb-3" style="background:#FEE2E2;color:#991B1B"><?= htmlspecialchars($listError) ?></div>
      <?php endif; ?>

      <?php if ($query !== ''): ?>
      <p class="an-result-note"><?= count($announcements) ?> result<?= count($announcements) === 1 ? '' : 's' ?> for &ldquo;<?= htmlspecialchars($query) ?>&rdquo;</p>
      <?php endif; ?>

      <div class="an-list">
        <?php foreach ($announcements as $a):
          $createdTs = strtotime($a['created_at']);
          $expiresTs = !empty($a['expires_at']) && $a['expires_at'] !== '0000-00-00 00:00:00' ? strtotime($a['expires_at']) : null;
          $deletedTs = !empty($a['deleted_at']) ? strtotime($a['deleted_at']) : null;
          $isDeleted = $deletedTs !== null;
          $isExpired = !$isDeleted && $expiresTs !== null && $expiresTs <= time();
          $isLive    = !$isDeleted && !$isExpired;
          $isPinned  = $isLive && (int) $a['pinned'] === 1;
          $soon      = $isLive && $expiresTs !== null && $expiresTs - time() <= 7 * 86400;
          $initial   = strtoupper(mb_substr(trim($a['author']) ?: 'S', 0, 1));
          $payload   = [
              'id' => (int) $a['id'], 'title' => $a['title'], 'body' => $a['body'], 'target' => $a['target'],
              'pinned' => (int) $a['pinned'] === 1, 'expires' => $expiresTs ? date('Y-m-d\TH:i', $expiresTs) : '',
          ];
        ?>
        <article class="an-card<?= $isPinned ? ' is-pinned' : '' ?><?= $isLive ? '' : ' is-past' ?>">
          <div class="an-card-top">
            <div class="an-badges">
              <?php if ($isPinned): ?>
              <span class="an-badge an-badge-pin"><svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor"><path d="M16 3a1 1 0 0 1 .7 1.7L15 6.4v4.2l2.7 2.7A1 1 0 0 1 17 15h-4v6l-1 1-1-1v-6H7a1 1 0 0 1-.7-1.7L9 10.6V6.4L7.3 4.7A1 1 0 0 1 8 3h8z"/></svg>Pinned</span>
              <?php endif; ?>
              <span class="an-badge an-badge-aud"><?= htmlspecialchars($a['target']) ?></span>
              <?php if ($isDeleted): ?>
              <span class="an-badge an-badge-del">Deleted</span>
              <?php elseif ($isExpired): ?>
              <span class="an-badge an-badge-exp">Expired</span>
              <?php elseif ($soon): ?>
              <span class="an-badge an-badge-soon">Expires <?= annRelative($expiresTs) ?></span>
              <?php endif; ?>
            </div>

            <?php if ($isLive): ?>
            <div class="an-actions">
              <form method="POST">
                <input type="hidden" name="action" value="toggle_pin">
                <input type="hidden" name="ann_id" value="<?= (int) $a['id'] ?>">
                <input type="hidden" name="return_view" value="<?= htmlspecialchars($view) ?>">
                <input type="hidden" name="return_q" value="<?= htmlspecialchars($query) ?>">
                <input type="hidden" name="return_sort" value="<?= htmlspecialchars($sort) ?>">
                <button type="submit" class="an-icon-btn<?= $isPinned ? ' is-on' : '' ?>" title="<?= $isPinned ? 'Unpin' : 'Pin to top' ?>" aria-label="<?= $isPinned ? 'Unpin' : 'Pin to top' ?>">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="<?= $isPinned ? 'currentColor' : 'none' ?>" stroke="currentColor" stroke-width="2"><path d="M16 3a1 1 0 0 1 .7 1.7L15 6.4v4.2l2.7 2.7A1 1 0 0 1 17 15h-4v6l-1 1-1-1v-6H7a1 1 0 0 1-.7-1.7L9 10.6V6.4L7.3 4.7A1 1 0 0 1 8 3h8z"/></svg>
                </button>
              </form>
              <button type="button" class="an-icon-btn" title="Edit" aria-label="Edit" data-ann="<?= htmlspecialchars(json_encode($payload), ENT_QUOTES) ?>" onclick="openAnnouncementForm(this)">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
              </button>
              <button type="button" class="an-icon-btn is-danger" title="Delete" aria-label="Delete" data-id="<?= (int) $a['id'] ?>" data-title="<?= htmlspecialchars($a['title']) ?>" onclick="openAnnouncementDelete(this)">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6M14 11v6"/></svg>
              </button>
            </div>
            <?php elseif ($isExpired): ?>
            <div class="an-actions">
              <button type="button" class="an-icon-btn is-danger" title="Delete" aria-label="Delete" data-id="<?= (int) $a['id'] ?>" data-title="<?= htmlspecialchars($a['title']) ?>" onclick="openAnnouncementDelete(this)">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6M14 11v6"/></svg>
              </button>
            </div>
            <?php endif; ?>
          </div>

          <h3 class="an-title"><?= htmlspecialchars($a['title']) ?></h3>
          <p class="an-body" data-clamp><?= nl2br(htmlspecialchars($a['body'])) ?></p>
          <button type="button" class="an-more" hidden onclick="toggleAnnouncementBody(this)">Show more</button>

          <footer class="an-meta">
            <span class="an-author"><span class="an-avatar"><?= htmlspecialchars($initial) ?></span><?= htmlspecialchars($a['author']) ?></span>
            <span class="an-dot" aria-hidden="true"></span>
            <span title="<?= date('F j, Y g:i A', $createdTs) ?>">Posted <?= date('M j, Y · g:i A', $createdTs) ?></span>
            <?php if ($isDeleted): ?>
              <span class="an-dot" aria-hidden="true"></span>
              <span>Deleted <?= date('M j, Y', $deletedTs) ?></span>
              <a href="archive.php?tab=announcements" class="an-link">Restore from Archive</a>
            <?php elseif ($expiresTs !== null): ?>
              <span class="an-dot" aria-hidden="true"></span>
              <span title="<?= date('F j, Y g:i A', $expiresTs) ?>"><?= $isExpired ? 'Expired' : 'Expires' ?> <?= date('M j, Y · g:i A', $expiresTs) ?></span>
            <?php else: ?>
              <span class="an-dot" aria-hidden="true"></span>
              <span>No expiry</span>
            <?php endif; ?>
          </footer>
        </article>
        <?php endforeach; ?>

        <?php if (!$announcements && empty($listError)): ?>
        <div class="an-empty">
          <span class="an-empty-icon"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg></span>
          <?php if ($query !== ''): ?>
          <p class="an-empty-title">No matches</p>
          <p class="an-empty-text">Nothing in <?= strtolower($views[$view]) ?> announcements matches &ldquo;<?= htmlspecialchars($query) ?>&rdquo;.</p>
          <?php else: ?>
          <p class="an-empty-title"><?= $emptyText[$view][0] ?></p>
          <p class="an-empty-text"><?= $emptyText[$view][1] ?></p>
          <?php if ($view === 'active'): ?>
          <button type="button" onclick="openAnnouncementForm()" class="btn-primary mt-4">New Announcement</button>
          <?php endif; ?>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Side column -->
    <aside class="an-side">
      <section class="an-panel">
        <h2 class="an-panel-title">Overview</h2>
        <dl class="an-stats">
          <div><dt><i style="background:#10B981"></i>Active</dt><dd><?= $counts['active'] ?></dd></div>
          <div><dt><i style="background:var(--brand)"></i>Pinned</dt><dd><?= $overview['pinned'] ?></dd></div>
          <div><dt><i style="background:#F59E0B"></i>Expiring in 7 days</dt><dd><?= $overview['expiring'] ?></dd></div>
          <div><dt><i style="background:#9CA3AF"></i>Expired</dt><dd><?= $counts['expired'] ?></dd></div>
          <div><dt><i style="background:#EF4444"></i>Deleted</dt><dd><?= $counts['deleted'] ?></dd></div>
        </dl>
        <p class="an-panel-foot"><?= $overview['posted30'] ?> posted in the last 30 days</p>
      </section>

      <section class="an-panel">
        <h2 class="an-panel-title">Good to know</h2>
        <ul class="an-tips">
          <li>Posts for <strong>All Students</strong> or <strong>Everyone</strong> appear on the student dashboard and notify students when posted.</li>
          <li><strong>Pinned</strong> posts always stay at the top of the list.</li>
          <li>Set an <strong>expiry date</strong> for time-limited notices; they move to Expired on their own.</li>
          <li>Deleted posts go to the <a href="archive.php?tab=announcements" class="an-link">Archive</a>, where they can be restored.</li>
        </ul>
      </section>
    </aside>
  </div>
</div>

<!-- Create / edit -->
<div id="announcement-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="announcement-modal-title">
  <div class="modal-box modal-box-lg">
    <form method="POST" id="announcement-form" class="flex flex-col min-h-0 flex-1">
      <input type="hidden" name="action" id="an-action" value="create">
      <input type="hidden" name="ann_id" id="an-id" value="">
      <input type="hidden" name="return_view" value="<?= htmlspecialchars($view) ?>">
      <input type="hidden" name="return_q" value="<?= htmlspecialchars($query) ?>">
      <input type="hidden" name="return_sort" value="<?= htmlspecialchars($sort) ?>">

      <div class="modal-head">
        <div>
          <h3 id="announcement-modal-title" class="font-bold text-base" style="color:var(--ink)">New Announcement</h3>
          <p id="announcement-modal-sub" class="text-xs mt-0.5" style="color:#9B7A82">It will appear as soon as you post it.</p>
        </div>
        <button type="button" onclick="closeModal('announcement-modal')" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>

      <div class="modal-body">
        <div class="an-field">
          <div class="an-label-row">
            <label class="modal-label" for="an-title">Title</label>
            <span class="an-counter" id="an-title-count">0 / <?= $titleMax ?></span>
          </div>
          <input type="text" name="ann_title" id="an-title" class="form-input" maxlength="<?= $titleMax ?>" placeholder="e.g. No classes on Friday" required>
        </div>

        <div class="an-field">
          <label class="modal-label" for="an-body">Message</label>
          <textarea name="ann_body" id="an-body" rows="6" class="form-input an-textarea" placeholder="Write the details students and staff need to know..." required></textarea>
        </div>

        <div class="modal-grid">
          <div>
            <label class="modal-label" for="an-target">Audience</label>
            <select name="ann_target" id="an-target" class="form-input">
              <?php foreach ($audiences as $aud): ?><option value="<?= $aud ?>"><?= $aud ?></option><?php endforeach; ?>
            </select>
            <p class="text-xs mt-1" style="color:#9B7A82">All Students and Everyone show on the student dashboard and notify students.</p>
          </div>
          <div>
            <span class="modal-label">Visibility</span>
            <label class="an-switch">
              <input type="checkbox" name="ann_pinned" id="an-pinned">
              <span class="an-switch-track" aria-hidden="true"><span></span></span>
              <span class="an-switch-text">Pin to the top</span>
            </label>
          </div>
          <div class="col-full">
            <label class="modal-label" for="an-expires">Expires <span>(optional)</span></label>
            <div class="an-expiry">
              <input type="datetime-local" name="ann_expires" id="an-expires" class="form-input">
              <div class="an-quick" role="group" aria-label="Quick expiry">
                <button type="button" data-days="0">No expiry</button>
                <button type="button" data-days="1">1 day</button>
                <button type="button" data-days="7">1 week</button>
                <button type="button" data-days="30">1 month</button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="modal-foot">
        <button type="button" onclick="closeModal('announcement-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" id="an-submit" class="btn-primary flex-1 justify-center">Post Announcement</button>
      </div>
    </form>
  </div>
</div>

<!-- Delete -->
<div id="announcement-delete-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="an-delete-heading">
  <div class="modal-box" style="max-width:26rem">
    <form method="POST" class="flex flex-col">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="ann_id" id="an-delete-id">
      <input type="hidden" name="return_view" value="<?= htmlspecialchars($view) ?>">
      <input type="hidden" name="return_q" value="<?= htmlspecialchars($query) ?>">
      <input type="hidden" name="return_sort" value="<?= htmlspecialchars($sort) ?>">
      <div class="modal-body">
        <div class="flex items-start gap-3">
          <span class="w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0" style="background:#FEE2E2;color:#DC2626">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg>
          </span>
          <div class="min-w-0">
            <h3 id="an-delete-heading" class="font-bold text-base" style="color:var(--ink)">Delete this announcement?</h3>
            <p class="text-sm mt-1" style="color:#7A5C62"><strong id="an-delete-title" style="color:var(--ink)"></strong> will be removed from the list and moved to the Archive, where it can be restored.</p>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" onclick="closeModal('announcement-delete-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-danger flex-1 justify-center">Delete</button>
      </div>
    </form>
  </div>
</div>

<style>
  .an-layout { display:grid; grid-template-columns:minmax(0,1fr) 18rem; gap:1.25rem; align-items:start; }
  @media (max-width:1100px) { .an-layout { grid-template-columns:1fr; } }

  /* Toolbar */
  .an-toolbar {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem;
    padding:.5rem .6rem; margin-bottom:.9rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem;
  }
  .an-tabs { display:flex; gap:.25rem; }
  .an-tab { display:inline-flex; align-items:center; gap:.45rem; padding:.45rem .8rem; border-radius:.65rem; font-size:.82rem; font-weight:500; color:#7A5C62; }
  .an-tab:hover { background:#FFF8F0; color:var(--brand); }
  .an-tab.is-on { background:var(--brand); color:#FFF8F0; font-weight:600; }
  .an-tab-count { min-width:1.35rem; padding:0 .4rem; border-radius:999px; font-size:.68rem; font-weight:600; line-height:1.2rem; text-align:center; background:#F5E6CC; color:var(--brand); }
  .an-tab.is-on .an-tab-count { background:rgba(255,248,240,.22); color:#FFF8F0; }
  /* Tabs, search and sort share one row; they only wrap on narrow screens. */
  .an-filters { display:flex; align-items:center; gap:.5rem; flex:1 1 auto; justify-content:flex-end; min-width:0; }
  .an-search { position:relative; flex:1 1 9rem; min-width:9rem; max-width:16rem; }
  @media (max-width:760px) { .an-filters { flex-wrap:wrap; justify-content:flex-start; } .an-search { max-width:none; } }
  .an-search svg { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .an-search input { width:100%; padding:.45rem 1.9rem .45rem 2rem; font-size:.8rem; border:1px solid #E8D5B7; border-radius:.65rem; background:#FFF8F0; color:var(--ink); outline:none; }
  .an-search input:focus { border-color:var(--brand); background:#FFFFFF; }
  .an-search-clear { position:absolute; right:.6rem; top:50%; transform:translateY(-50%); color:#9B7A82; font-size:1.05rem; line-height:1; }
  .an-sort { padding:.45rem 1.8rem .45rem .7rem; font-size:.8rem; font-weight:500; color:var(--brand); border:1px solid #E8D5B7; border-radius:.65rem; background:#FFFFFF; cursor:pointer; }
  .an-result-note { font-size:.78rem; color:#7A5C62; margin:0 0 .6rem .2rem; }

  /* Cards */
  .an-list { display:flex; flex-direction:column; gap:.75rem; }
  .an-card {
    position:relative; padding:1rem 1.25rem .85rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem;
    transition:border-color .15s, box-shadow .15s;
  }
  .an-card:hover { border-color:#D4AF8F; box-shadow:0 4px 14px rgba(61,0,16,.06); }
  .an-card.is-pinned { border-color:#E3B9C2; background:linear-gradient(#FFFFFF,#FFFFFF) padding-box; box-shadow:inset 4px 0 0 var(--brand); }
  .an-card.is-past .an-title, .an-card.is-past .an-body { color:#8E7A7E; }
  .an-card-top { display:flex; align-items:flex-start; justify-content:space-between; gap:.75rem; min-height:1.9rem; }
  .an-badges { display:flex; flex-wrap:wrap; gap:.35rem; padding-top:.2rem; }
  .an-badge { display:inline-flex; align-items:center; gap:.3rem; padding:.12rem .55rem; border-radius:999px; font-size:.68rem; font-weight:600; white-space:nowrap; }
  .an-badge-pin  { background:var(--brand); color:#FFF8F0; }
  .an-badge-aud  { background:#F5E6CC; color:#7A3B00; }
  .an-badge-soon { background:#FEF3C7; color:#92400E; }
  .an-badge-exp  { background:#F3F4F6; color:#4B5563; }
  .an-badge-del  { background:#FEE2E2; color:#B91C1C; }
  .an-actions { display:flex; gap:.25rem; flex-shrink:0; }
  .an-actions form { display:contents; }
  .an-icon-btn { width:1.9rem; height:1.9rem; display:inline-flex; align-items:center; justify-content:center; border-radius:.55rem; color:#9B7A82; }
  .an-icon-btn:hover { background:#FFF3E6; color:var(--brand); }
  .an-icon-btn.is-on { color:var(--brand); }
  .an-icon-btn.is-danger:hover { background:#FEF2F2; color:#DC2626; }
  .an-title { margin-top:.45rem; font-size:1rem; font-weight:700; line-height:1.35; color:var(--ink); word-break:break-word; }
  .an-body { margin-top:.35rem; font-size:.86rem; line-height:1.6; color:#5A4044; word-break:break-word; }
  .an-body.is-clamped { display:-webkit-box; -webkit-line-clamp:3; line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
  .an-more { margin-top:.25rem; font-size:.76rem; font-weight:600; color:var(--brand); }
  .an-more:hover { text-decoration:underline; }
  .an-meta { display:flex; flex-wrap:wrap; align-items:center; gap:.35rem .55rem; margin-top:.85rem; padding-top:.7rem; border-top:1px solid #F5EADB; font-size:.74rem; color:#9B7A82; }
  .an-author { display:inline-flex; align-items:center; gap:.4rem; font-weight:600; color:#5A4044; }
  .an-avatar { width:1.35rem; height:1.35rem; border-radius:999px; display:inline-flex; align-items:center; justify-content:center; background:#F5E6CC; color:var(--brand); font-size:.62rem; font-weight:700; }
  .an-dot { width:.2rem; height:.2rem; border-radius:999px; background:#D9C6B5; }
  .an-link { font-weight:600; color:var(--brand); }
  .an-link:hover { text-decoration:underline; }
  .an-meta .an-link { margin-left:auto; }

  .an-empty { padding:3rem 1.5rem; text-align:center; background:#FFFFFF; border:1px dashed #E0C9AE; border-radius:1rem; }
  .an-empty-icon { width:3rem; height:3rem; margin:0 auto .75rem; border-radius:1rem; display:flex; align-items:center; justify-content:center; background:#F5E6CC; color:var(--brand); }
  .an-empty-title { font-size:.95rem; font-weight:700; color:var(--ink); }
  .an-empty-text { margin-top:.25rem; font-size:.82rem; color:#9B7A82; }

  /* Side */
  .an-side { display:flex; flex-direction:column; gap:.9rem; position:sticky; top:0; }
  .an-panel { padding:1rem 1.1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; }
  .an-panel-title { font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#9B7A82; margin-bottom:.5rem; }
  .an-stats { margin:0; }
  .an-stats div { display:flex; align-items:center; justify-content:space-between; padding:.45rem 0; }
  .an-stats div + div { border-top:1px solid #F7EEE2; }
  .an-stats dt { display:flex; align-items:center; gap:.5rem; font-size:.82rem; color:#5A4044; }
  .an-stats dt i { width:.5rem; height:.5rem; border-radius:999px; }
  .an-stats dd { margin:0; font-size:.95rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }
  .an-panel-foot { margin-top:.5rem; padding-top:.6rem; border-top:1px solid #F0E2CF; font-size:.74rem; color:#9B7A82; }
  .an-tips { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; gap:.55rem; }
  .an-tips li { position:relative; padding-left:.9rem; font-size:.78rem; line-height:1.5; color:#7A5C62; }
  .an-tips li::before { content:''; position:absolute; left:0; top:.55rem; width:.3rem; height:.3rem; border-radius:999px; background:#C9A77F; }
  .an-tips strong { color:var(--ink); font-weight:600; }

  /* Form */
  .an-field { margin-bottom:.9rem; }
  .an-label-row { display:flex; align-items:baseline; justify-content:space-between; }
  .an-counter { font-size:.7rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .an-counter.is-near { color:#B45309; }
  .an-textarea { resize:vertical; min-height:7rem; line-height:1.55; }
  .an-switch { display:flex; align-items:center; gap:.6rem; min-height:2.6rem; cursor:pointer; }
  .an-switch input { position:absolute; opacity:0; width:1px; height:1px; }
  .an-switch-track { position:relative; width:2.5rem; height:1.45rem; border-radius:999px; background:#E8D5B7; transition:background .15s; flex-shrink:0; }
  .an-switch-track span { position:absolute; top:.2rem; left:.2rem; width:1.05rem; height:1.05rem; border-radius:999px; background:#FFFFFF; box-shadow:0 1px 2px rgba(0,0,0,.2); transition:transform .15s; }
  .an-switch input:checked + .an-switch-track { background:var(--brand); }
  .an-switch input:checked + .an-switch-track span { transform:translateX(1.05rem); }
  .an-switch input:focus-visible + .an-switch-track { outline:2px solid var(--brand); outline-offset:2px; }
  .an-switch-text { font-size:.85rem; color:var(--ink); }
  .an-expiry { display:flex; flex-direction:column; gap:.45rem; }
  .an-quick { display:flex; flex-wrap:wrap; gap:.35rem; }
  .an-quick button { padding:.3rem .65rem; border:1px solid #E8D5B7; border-radius:999px; background:#FFFFFF; font-size:.74rem; color:#7A5C62; }
  .an-quick button:hover, .an-quick button.is-on { border-color:var(--brand); color:var(--brand); background:#FFF8F0; }
</style>

<script>
(function () {
  const modal   = document.getElementById('announcement-modal');
  const form    = document.getElementById('announcement-form');
  const title   = document.getElementById('an-title');
  const counter = document.getElementById('an-title-count');
  const expires = document.getElementById('an-expires');
  const max     = <?= (int) $titleMax ?>;

  function updateCounter() {
    counter.textContent = title.value.length + ' / ' + max;
    counter.classList.toggle('is-near', title.value.length > max * 0.85);
  }

  function markQuick() {
    const buttons = modal.querySelectorAll('.an-quick button');
    buttons.forEach(b => b.classList.toggle('is-on', b.dataset.days === '0' && !expires.value));
  }

  // Local "YYYY-MM-DDTHH:MM" for a datetime-local input.
  function localValue(date) {
    const pad = n => String(n).padStart(2, '0');
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
  }

  window.openAnnouncementForm = function (button) {
    const data = button ? JSON.parse(button.dataset.ann) : null;
    form.reset();
    document.getElementById('an-action').value = data ? 'edit' : 'create';
    document.getElementById('an-id').value = data ? data.id : '';
    document.getElementById('announcement-modal-title').textContent = data ? 'Edit Announcement' : 'New Announcement';
    document.getElementById('announcement-modal-sub').textContent = data ? 'Changes show up right away.' : 'It will appear as soon as you post it.';
    document.getElementById('an-submit').textContent = data ? 'Save Changes' : 'Post Announcement';
    title.value = data ? data.title : '';
    document.getElementById('an-body').value = data ? data.body : '';
    document.getElementById('an-target').value = data ? data.target : 'All Students';
    // Posts saved with an older audience name keep it as an option.
    const target = document.getElementById('an-target');
    if (data && target.value !== data.target) {
      const legacy = new Option(data.target, data.target, true, true);
      legacy.dataset.legacy = '1';
      target.add(legacy);
    }
    document.getElementById('an-pinned').checked = data ? data.pinned : false;
    expires.value = data ? data.expires : '';
    expires.min = localValue(new Date());
    updateCounter();
    markQuick();
    openModal('announcement-modal');
    setTimeout(() => title.focus(), 50);
  };

  window.openAnnouncementDelete = function (button) {
    document.getElementById('an-delete-id').value = button.dataset.id;
    document.getElementById('an-delete-title').textContent = '“' + button.dataset.title + '”';
    openModal('announcement-delete-modal');
  };

  window.toggleAnnouncementBody = function (button) {
    const body = button.previousElementSibling;
    const clamped = body.classList.toggle('is-clamped');
    button.textContent = clamped ? 'Show more' : 'Show less';
  };

  title.addEventListener('input', updateCounter);
  expires.addEventListener('input', markQuick);
  modal.querySelectorAll('.an-quick button').forEach(button => {
    button.addEventListener('click', () => {
      const days = Number(button.dataset.days);
      if (!days) { expires.value = ''; }
      else { const d = new Date(); d.setDate(d.getDate() + days); d.setSeconds(0, 0); expires.value = localValue(d); }
      modal.querySelectorAll('.an-quick button').forEach(b => b.classList.toggle('is-on', b === button));
    });
  });

  // Remove any audience option that was only added for one edit.
  modal.addEventListener('click', e => { if (e.target === modal) cleanup(); });
  function cleanup() { modal.querySelectorAll('option[data-legacy]').forEach(o => o.remove()); }
  form.addEventListener('reset', cleanup);

  // Clamp long messages to three lines with a toggle.
  document.querySelectorAll('.an-body[data-clamp]').forEach(body => {
    body.classList.add('is-clamped');
    if (body.scrollHeight > body.clientHeight + 2) body.nextElementSibling.hidden = false;
    else body.classList.remove('is-clamped');
  });

  // Search runs on the server; reload shortly after typing stops.
  const search = document.getElementById('an-search');
  let timer;
  search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => search.form.submit(), 450); });
  if (search.value) { search.focus(); search.setSelectionRange(search.value.length, search.value.length); }

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') { closeModal('announcement-modal'); closeModal('announcement-delete-modal'); }
  });
})();
</script>

<?php include '../includes/layout_end.php'; ?>
