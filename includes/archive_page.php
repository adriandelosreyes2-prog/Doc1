<?php
// ============================================================
//  Documate — Archive page (shared by Registrar and Accountant)
// ============================================================
//  Both portals showed the same archive with the same two tabs,
//  so the markup lives here once. The role only changes which
//  log entries are written and where the tab links point.
// ============================================================

/**
 * Handle a restore / permanent-delete post. Redirects and exits on success.
 *
 * @param string $role 'admin' (Registrar) or 'superadmin' (Accountant)
 */
function handleArchiveAction(PDO $db, ?array $user, string $role): void
{
    require_once __DIR__ . '/retention.php';

    // Downloading a backup, and the weekly safety net, happen on a plain visit.
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $download = (string) ($_GET['download'] ?? '');
        if ($download !== '') {
            retentionSendBackup(($_GET['kind'] ?? 'archive') === 'database' ? 'database' : 'archive', $download);
        }
        retentionSafetyNet($db, $user);
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['action'])) {
        return;
    }

    $action    = $_POST['action'];
    $recordId  = $_POST['record_id'] ?? '';
    $tableName = ($_POST['table_name'] ?? '') === 'announcements' ? 'announcements' : 'document_requests';
    $logRole   = $role === 'superadmin' ? 'accountant' : 'admin';

    // Retention housekeeping: back up and clear what is past its two years, or
    // save a copy of the whole database. Neither needs a record id.
    if ($action === 'run_cleanup' || $action === 'backup_database') {
        require_once __DIR__ . '/retention.php';

        // Both read the whole database and write a file, so they are capped.
        $allowed = rateLimitHit('retention_' . $action, 3, 300);
        if (!$allowed['ok']) {
            $_SESSION['message'] = 'That was just done. Please try again ' . rateLimitWait($allowed['retry_after']) . '.';
            $_SESSION['message_type'] = 'error';
            header('Location: archive.php?tab=' . ($_POST['tab'] ?? 'requests'));
            exit;
        }

        $result = $action === 'run_cleanup'
            ? retentionRunCleanup($db, $user, 'manual')
          : retentionBackupDatabase($db, $user, false);
        if ($action === 'backup_database' && $result['status'] === 'ok') {
          retentionSendBackup('database', $result['backup'], true);
        }
        $_SESSION['message'] = $result['message'];
        $_SESSION['message_type'] = $result['status'] === 'failed' ? 'error' : ($result['status'] === 'nothing' ? 'info' : 'success');
        header('Location: archive.php?tab=' . ($_POST['tab'] ?? 'requests'));
        exit;
    }

    if ($recordId === '') {
        return;
    }

    if ($action === 'restore') {
        if (restoreRecord($db, $tableName, $recordId, $_SESSION['user']['id'] ?? null)) {
            $_SESSION['message'] = 'Record restored successfully.';
            $_SESSION['message_type'] = 'success';
            if ($user) {
                addLog($db, $user['name'], $user['role'], 'Restored Archive Record', $logRole,
                    'Record ID: ' . $recordId . ' - Table: ' . $tableName);
            }
        } else {
            $_SESSION['message'] = 'Failed to restore record.';
            $_SESSION['message_type'] = 'error';
        }
    } elseif ($action === 'permanent_delete') {
        try {
            // $tableName is pinned to one of two literals above, never user input.
            $stmt = $db->prepare("DELETE FROM $tableName WHERE id = ?");
            $stmt->execute([$recordId]);
            $_SESSION['message'] = 'Record permanently deleted.';
            $_SESSION['message_type'] = 'success';
            if ($user) {
                addLog($db, $user['name'], $user['role'], 'Permanently Deleted Archive Record', $logRole,
                    'Record ID: ' . $recordId . ' - Table: ' . $tableName);
            }
        } catch (Exception $e) {
            $_SESSION['message'] = 'Failed to permanently delete record.';
            $_SESSION['message_type'] = 'error';
        }
    } else {
        return;
    }

    header('Location: archive.php?tab=' . ($tableName === 'announcements' ? 'announcements' : 'requests'));
    exit;
}

/** Render the whole archive page body. Call between layout.php and layout_end.php. */
function renderArchivePage(PDO $db): void
{
    $activeTab = ($_GET['tab'] ?? 'requests') === 'announcements' ? 'announcements' : 'requests';
    $table     = $activeTab === 'announcements' ? 'announcements' : 'document_requests';
    $search    = trim((string) ($_GET['q'] ?? ''));
    $sort      = ($_GET['sort'] ?? 'new') === 'old' ? 'old' : 'new';
    $page      = max(1, (int) ($_GET['page'] ?? 1));
    $perPage   = 10;

    // Tab counts ignore the search box so the tabs stay a stable index of
    // what is archived; the table below is what the search narrows.
    $tabCounts = [
        'requests'      => countArchivedRecords($db, 'document_requests'),
        'announcements' => countArchivedRecords($db, 'announcements'),
    ];

    $total      = countArchivedRecords($db, $table, $search);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page       = min($page, $totalPages);
    $rows       = queryArchivedRecords($db, $table, $search, $sort, $perPage, ($page - 1) * $perPage);

    /** Keep the current view (tab, search, sort) intact when changing one thing. */
    $url = static function (array $overrides = []) use ($activeTab, $search, $sort, $page): string {
        $params = array_filter(
            array_merge(['tab' => $activeTab, 'q' => $search, 'sort' => $sort, 'page' => $page], $overrides),
            static fn($v) => $v !== '' && $v !== null
        );
        if (($params['sort'] ?? 'new') === 'new')  unset($params['sort']);
        if ((int) ($params['page'] ?? 1) === 1)    unset($params['page']);
        return 'archive.php?' . http_build_query($params);
    };

    $sortLabel = $sort === 'old' ? 'Oldest first' : 'Newest first';
    $noun      = $activeTab === 'announcements' ? 'announcements' : 'requests';

    // Retention: what is past two years, when the last cleanup ran, and the
    // backups on disk.
    require_once __DIR__ . '/retention.php';
    $dueCounts   = retentionDueCounts($db);
    $duePreview  = $dueCounts['total'] > 0 ? retentionDueRecords($db, 5) : [];
    $lastRun     = retentionRecentRuns($db, 1)[0] ?? null;
    $archiveZips = retentionBackupList('archive', 4);
    $dbZips      = retentionBackupList('database', 4);
    $retentionOpen = $dueCounts['total'] > 0;
    ?>
<style>
  .rt { margin-bottom:1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; overflow:hidden; }
  .rt-head { display:flex; flex-wrap:wrap; align-items:center; gap:.9rem; padding:.85rem 1.15rem; }
  .rt-head-text { flex:1 1 18rem; min-width:0; }
  .rt-title { display:flex; align-items:center; gap:.5rem; margin:0; font-size:.92rem; font-weight:700; color:var(--ink); }
  .rt-sub { margin:.2rem 0 0; font-size:.76rem; color:#7A5C62; }
  .rt-pill { display:inline-flex; align-items:center; gap:.3rem; padding:.1rem .5rem; border-radius:999px; font-size:.68rem; font-weight:700; }
  .rt-pill.is-due { background:#FEF3C7; color:#92400E; }
  .rt-pill.is-clear { background:#DCFCE7; color:#065F46; }
  .rt-actions { display:flex; flex-wrap:wrap; gap:.5rem; margin-left:auto; }
  .rt-actions form { display:inline; }
  .rt-body { border-top:1px solid #F5E6CC; padding:.9rem 1.15rem 1rem; background:#FFFDFA; }
  .rt-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(15rem, 1fr)); gap:1rem; }
  .rt-block h3 { margin:0 0 .45rem; font-size:.66rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#9B7A82; }
  .rt-list { list-style:none; margin:0; padding:0; font-size:.76rem; color:#5A4044; }
  .rt-list li { display:flex; align-items:baseline; justify-content:space-between; gap:.75rem; padding:.28rem 0; border-bottom:1px solid #F7EEE2; }
  .rt-list li:last-child { border-bottom:0; }
  .rt-list .rt-when { flex-shrink:0; font-size:.7rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .rt-list a { color:var(--brand); }
  .rt-name { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  .rt-none { margin:0; font-size:.74rem; color:#9B7A82; }
  .rt-note { margin:.7rem 0 0; font-size:.72rem; color:#7A5C62; }
  .rt-toggle { background:none; font-size:.74rem; font-weight:600; color:var(--brand); }
  .backup-modal { position:fixed; inset:0; margin:auto; width:min(32rem, calc(100vw - 2rem)); max-height:calc(100vh - 2rem); padding:0; border:1px solid #E8D5B7; border-radius:.75rem; color:var(--ink); }
  .backup-modal::backdrop { background:rgba(31, 22, 23, .48); }
</style>

<?php ?>
<div class="w-full px-4 sm:px-6 lg:px-8 flex flex-col h-full min-h-0">
  <div class="mb-5 flex-shrink-0">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Archive</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Deleted records are kept here. Restore them or remove them for good.</p>
  </div>
<div class="rt">
  <div class="rt-head">
    <div class="rt-head-text">
      <h2 class="rt-title">
        Retention &amp; backups
        <?php if ($dueCounts['total'] > 0): ?>
        <span class="rt-pill is-due"><?= number_format($dueCounts['total']) ?> past <?= RETENTION_YEARS ?> years</span>
        <?php else: ?>
        <span class="rt-pill is-clear">Nothing due</span>
        <?php endif; ?>
      </h2>
      <p class="rt-sub">Download a copy of the records and the files students attached.</p>
    </div>
    <div class="rt-actions">
      <button type="button" class="btn-outline text-sm" onclick="toggleRetention(this)" aria-expanded="<?= $retentionOpen ? 'true' : 'false' ?>">
        <span class="rt-toggle-label"><?= $retentionOpen ? 'Hide details' : 'Show details' ?></span>
      </button>
      <form method="POST" onsubmit="return confirm('Back up and remove every archived record older than <?= RETENTION_YEARS ?> years? A backup file is written and checked first.');">
        <input type="hidden" name="action" value="run_cleanup">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
        <button type="submit" class="btn-outline text-sm"<?= $dueCounts['total'] === 0 ? ' disabled style="opacity:.55;cursor:not-allowed"' : '' ?>>Run cleanup now</button>
      </form>
      <button type="button" class="btn-primary text-sm" onclick="document.getElementById('backup-dialog').showModal()">Back up database</button>
    </div>
  </div>

  <dialog id="backup-dialog" class="backup-modal">
    <div class="p-5">
      <h2 class="text-base font-semibold" style="color:var(--ink)">Download a database backup?</h2>
      <p class="mt-2 text-sm" style="color:#7A5C62">A snapshot of the current database will be created and downloaded as a ZIP file. Your browser will choose where it is saved. The temporary server copy is removed after download.</p>
      <form method="POST" class="mt-5 flex justify-end gap-2">
        <input type="hidden" name="action" value="backup_database">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
        <button type="button" class="btn-outline text-sm" onclick="this.closest('dialog').close()">Cancel</button>
        <button type="submit" class="btn-primary text-sm">Create &amp; download</button>
      </form>
    </div>
  </dialog>

  <div class="rt-body" id="rt-body"<?= $retentionOpen ? '' : ' style="display:none"' ?>>
    <div class="rt-grid">
      <div class="rt-block">
        <h3>Next to be removed</h3>
        <?php if ($dueCounts['total'] > 0): ?>
        <ul class="rt-list">
          <?php foreach ($duePreview as $table => $rows): foreach ($rows as $row): ?>
          <li>
            <span class="rt-name"><?= htmlspecialchars($table === 'announcements' ? (string) $row['title'] : $row['id'] . ' &middot; ' . $row['student'], ENT_QUOTES) ?></span>
            <span class="rt-when">archived <?= date('M j, Y', strtotime($row['deleted_at'])) ?></span>
          </li>
          <?php endforeach; endforeach; ?>
        </ul>
        <p class="rt-note"><?= number_format($dueCounts['document_requests']) ?> request<?= $dueCounts['document_requests'] === 1 ? '' : 's' ?>
          and <?= number_format($dueCounts['announcements']) ?> announcement<?= $dueCounts['announcements'] === 1 ? '' : 's' ?> are past <?= RETENTION_YEARS ?> years.</p>
        <?php else: ?>
        <p class="rt-none">Nothing in the archive has reached <?= RETENTION_YEARS ?> years yet.</p>
        <?php endif; ?>
      </div>

      <div class="rt-block">
        <h3>Archive backups</h3>
        <?php if ($archiveZips): ?>
        <ul class="rt-list">
          <?php foreach ($archiveZips as $zipFile): ?>
          <li>
            <a class="rt-name" href="archive.php?download=<?= urlencode($zipFile['name']) ?>"><?= htmlspecialchars($zipFile['name']) ?></a>
            <span class="rt-when"><?= retentionSize($zipFile['bytes']) ?> &middot; <?= date('M j, Y', $zipFile['time']) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <p class="rt-none">No cleanup backup has been written yet.</p>
        <?php endif; ?>
      </div>

      <div class="rt-block">
        <h3>Database backups</h3>
        <?php if ($dbZips): ?>
        <ul class="rt-list">
          <?php foreach ($dbZips as $zipFile): ?>
          <li>
            <a class="rt-name" href="archive.php?download=<?= urlencode($zipFile['name']) ?>&amp;kind=database"><?= htmlspecialchars($zipFile['name']) ?></a>
            <span class="rt-when"><?= retentionSize($zipFile['bytes']) ?> &middot; <?= date('M j, Y', $zipFile['time']) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <p class="rt-none">No database backup has been taken yet.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
function toggleRetention(button) {
  const body = document.getElementById('rt-body');
  const open = body.style.display === 'none';
  body.style.display = open ? '' : 'none';
  button.setAttribute('aria-expanded', open ? 'true' : 'false');
  button.querySelector('.rt-toggle-label').textContent = open ? 'Hide details' : 'Show details';
}
</script>

  <div class="bg-white rounded-2xl border overflow-hidden flex flex-col flex-1 min-h-0" style="border-color:#E8D5B7">
    <div class="flex border-b flex-shrink-0" style="border-color:#E8D5B7">
      <?php foreach (['requests' => 'Archived Requests', 'announcements' => 'Archived Announcements'] as $tab => $label): ?>
      <a href="archive.php?tab=<?= $tab ?>" class="flex-1 px-6 py-4 text-sm font-semibold transition-colors text-center"
         style="color:<?= $activeTab === $tab ? 'var(--brand)' : '#7A5C62' ?>;border-bottom:<?= $activeTab === $tab ? '2px solid var(--brand)' : 'none' ?>">
        <?= $label ?> (<?= $tabCounts[$tab] ?>)
      </a>
      <?php endforeach; ?>
    </div>

    <!-- Search + sort -->
    <div class="px-4 py-3 border-b flex flex-wrap items-center gap-2 flex-shrink-0" style="border-color:#E8D5B7;background:#FFFDFA">
      <form method="GET" class="flex items-center gap-2 flex-1 min-w-0">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
        <?php if ($sort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
        <div class="relative flex-1 min-w-0" style="max-width:22rem">
          <svg class="absolute" style="left:.7rem;top:50%;transform:translateY(-50%);color:#9B7A82" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="search" name="q" value="<?= htmlspecialchars($search) ?>"
                 placeholder="<?= $activeTab === 'announcements' ? 'Search title or author…' : 'Search ID, student or type…' ?>"
                 class="form-input text-sm w-full" style="padding-left:2.1rem">
        </div>
        <button type="submit" class="btn-primary text-sm" style="flex-shrink:0">Search</button>
        <?php if ($search !== ''): ?>
        <a href="archive.php?tab=<?= $activeTab ?>" class="btn-outline text-sm" style="flex-shrink:0">Clear</a>
        <?php endif; ?>
      </form>

      <a href="<?= htmlspecialchars($url(['sort' => $sort === 'old' ? 'new' : 'old', 'page' => 1])) ?>"
         class="btn-outline text-sm" style="flex-shrink:0" title="Sort by date archived">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"<?= $sort === 'old' ? ' style="transform:scaleY(-1)"' : '' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        <span class="sort-label"><span><?= $sortLabel ?></span><span aria-hidden="true"><?= $sort === 'old' ? 'Newest first' : 'Oldest first' ?></span></span>
      </a>
    </div>

    <div class="table-wrap flex-1 overflow-y-auto" style="min-height:0">
      <table class="w-full">
        <thead class="sticky top-0" style="background:#FFF8F0;z-index:10">
          <tr style="background:#FFF8F0">
            <?php
            $headers = $activeTab === 'announcements'
              ? ['ID', 'Title', 'Author', 'Created', 'Archived']
              : ['Request ID', 'Student', 'Type', 'Status', 'Archived'];
            foreach ($headers as $h): ?>
            <th class="text-left px-5 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82"><?= $h ?></th>
            <?php endforeach; ?>
            <th class="text-center px-5 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($rows): ?>
            <?php
            $lastGroup = null;
            foreach ($rows as $row):
              // Rows are grouped by the month they were archived, so a long
              // archive reads as a timeline instead of an undated list.
              $group = date('F Y', strtotime($row['archived_at']));
              if ($group !== $lastGroup):
                $lastGroup = $group; ?>
          <tr>
            <td colspan="6" class="px-5 py-2 text-xs font-semibold uppercase tracking-wide" style="background:#FFF8F0;color:#9B7A82"><?= htmlspecialchars($group) ?></td>
          </tr>
          <?php endif; ?>
          <tr class="border-t tr-hover" style="border-color:#F5E6CC">
            <?php if ($activeTab === 'announcements'): ?>
            <td class="px-5 py-3.5"><span class="text-xs font-mono font-semibold" style="color:var(--brand)">#<?= htmlspecialchars((string) $row['id']) ?></span></td>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:var(--ink)"><?= htmlspecialchars(mb_strimwidth((string) $row['title'], 0, 60, '…')) ?></span></td>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:var(--ink)"><?= htmlspecialchars((string) $row['author']) ?></span></td>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:#9B7A82"><?= date('M d, Y', strtotime($row['created_at'])) ?></span></td>
            <?php else: ?>
            <td class="px-5 py-3.5"><span class="text-xs font-mono font-semibold" style="color:var(--brand)">#<?= htmlspecialchars((string) $row['id']) ?></span></td>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:var(--ink)"><?= htmlspecialchars((string) $row['student']) ?></span></td>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:var(--ink)"><?= htmlspecialchars((string) $row['type']) ?></span></td>
            <td class="px-5 py-3.5"><?= statusBadge($row['status']) ?></td>
            <?php endif; ?>
            <td class="px-5 py-3.5"><span class="text-sm" style="color:#9B7A82"><?= date('M d, Y', strtotime($row['archived_at'])) ?></span></td>
            <td class="px-5 py-3.5 text-center">
              <div class="flex items-center justify-center gap-2">
                <form method="POST" style="display:inline" onsubmit="return confirm('Restore this record?');">
                  <input type="hidden" name="action" value="restore">
                  <input type="hidden" name="record_id" value="<?= htmlspecialchars((string) $row['id']) ?>">
                  <input type="hidden" name="table_name" value="<?= $table ?>">
                  <button type="submit" aria-label="Restore" title="Restore" class="inline-flex items-center justify-center w-8 h-8 rounded-lg border hover:bg-[#E8D5B7] transition-colors" style="border-color:#E8D5B7;color:#065F46"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-5"/></svg></button>
                </form>
                <form method="POST" style="display:inline" onsubmit="return confirm('Permanently delete? This cannot be undone.');">
                  <input type="hidden" name="action" value="permanent_delete">
                  <input type="hidden" name="record_id" value="<?= htmlspecialchars((string) $row['id']) ?>">
                  <input type="hidden" name="table_name" value="<?= $table ?>">
                  <button type="submit" aria-label="Permanently delete" title="Permanently delete" class="inline-flex items-center justify-center w-8 h-8 rounded-lg border hover:bg-[#FEE2E2] transition-colors" style="border-color:#FCA5A5;color:#9F1239"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg></button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php else: ?>
          <tr>
            <td colspan="6" class="px-5 py-10 text-center">
              <div style="color:#9B7A82">
                <?php if ($search !== ''): ?>
                <p class="text-sm font-medium mb-2">No archived <?= $noun ?> match “<?= htmlspecialchars($search) ?>”.</p>
                <p class="text-xs opacity-75"><a href="archive.php?tab=<?= $activeTab ?>" style="color:var(--brand);text-decoration:underline">Clear the search</a> to see everything.</p>
                <?php else: ?>
                <p class="text-sm font-medium mb-2">No archived <?= $noun ?> yet.</p>
                <p class="text-xs opacity-75">Deleting <?= $activeTab === 'announcements' ? 'an announcement' : 'a document request' ?> moves it here.</p>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="px-4 py-3 border-t flex items-center justify-between gap-3 flex-shrink-0" style="border-color:#E8D5B7;background:#FFF8F0">
      <div class="text-xs" style="color:#9B7A82">
        <?php if ($total > 0): ?>
        Showing <?= (($page - 1) * $perPage) + 1 ?>–<?= min($page * $perPage, $total) ?> of <?= $total ?> <?= $noun ?>
        <?php else: ?>
        No <?= $noun ?> to show
        <?php endif; ?>
      </div>
      <?php if ($totalPages > 1): ?>
      <div class="flex items-center gap-2">
        <?php if ($page > 1): ?>
        <a href="<?= htmlspecialchars($url(['page' => $page - 1])) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Previous</a>
        <?php endif; ?>
        <?php
        $startPage = max(1, $page - 2);
        $endPage   = min($totalPages, $page + 2);
        if ($startPage > 1): ?>
          <a href="<?= htmlspecialchars($url(['page' => 1])) ?>" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">1</a>
          <?php if ($startPage > 2): ?><span class="px-1 text-xs" style="color:#9B7A82">…</span><?php endif; ?>
        <?php endif; ?>
        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
        <a href="<?= htmlspecialchars($url(['page' => $i])) ?>" class="px-2 py-1 text-xs rounded border transition-colors <?= $i === $page ? '' : 'hover:bg-[#F5E6CC]' ?>"
           style="border-color:#E8D5B7;<?= $i === $page ? 'background:var(--brand);color:#FFF8F0' : 'color:var(--brand)' ?>"><?= $i ?></a>
        <?php endfor; ?>
        <?php if ($endPage < $totalPages): ?>
          <?php if ($endPage < $totalPages - 1): ?><span class="px-1 text-xs" style="color:#9B7A82">…</span><?php endif; ?>
          <a href="<?= htmlspecialchars($url(['page' => $totalPages])) ?>" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7"><?= $totalPages ?></a>
        <?php endif; ?>
        <?php if ($page < $totalPages): ?>
        <a href="<?= htmlspecialchars($url(['page' => $page + 1])) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Next</a>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php
}
