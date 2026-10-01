<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
require_once '../includes/log_export.php';
$pageTitle = 'Activity Logs';
$db = getDBConnection();

$filters = logFilters($_GET);

// Exports use exactly the filters on screen.
$exportFormat = (string) ($_GET['export'] ?? '');
if (in_array($exportFormat, ['pdf', 'xlsx', 'csv'], true)) {
    exportLogs($db, $filters, $exportFormat, $user ?? []);
    exit;
}

$categories = logCategories();
$perPage = 15;
$totalLogs = countLogs($db, $filters);
$totalPages = max(1, (int) ceil($totalLogs / $perPage));
$page = min(max(1, (int) ($_GET['page'] ?? 1)), $totalPages);
$offset = ($page - 1) * $perPage;
$logs = fetchLogs($db, $filters, $perPage, $offset);

// Each category chip shows what choosing it would give with the other filters kept.
$chipFilters = $filters;
$chipFilters['cat'] = '';
$categoryCounts = logBreakdown($db, $chipFilters)['categories'];
$allCount = array_sum($categoryCounts);

$filtersActive = $filters['q'] !== '' || $filters['cat'] !== '' || $filters['role'] !== ''
    || $filters['from'] !== '' || $filters['to'] !== '' || $filters['views'] === 'hide';

/** Rebuild the current URL with some parameters changed. */
function logsUrl(array $overrides = []): string {
    $params = array_intersect_key($_GET, array_flip(['q', 'cat', 'role', 'from', 'to', 'views', 'sort', 'page']));
    $params = array_merge($params, $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    if (($params['sort'] ?? 'new') === 'new') unset($params['sort']);
    if (isset($params['page']) && (int) $params['page'] <= 1) unset($params['page']);
    return 'logs.php' . ($params ? '?' . http_build_query($params) : '');
}

function logInitials(string $name): string {
    $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    return mb_strtoupper(implode('', array_map(static fn($w) => mb_substr($w, 0, 1), array_slice($words, 0, 2)))) ?: '?';
}

function logAgo(string $datetime): string {
    $diff = max(0, time() - strtotime($datetime));
    if ($diff < 60)        return 'Just now';
    if ($diff < 3600)      return floor($diff / 60) . 'm ago';
    if ($diff < 86400)     return floor($diff / 3600) . 'h ago';
    if ($diff < 7 * 86400) return floor($diff / 86400) . 'd ago';
    return '';
}

function logDayLabel(string $datetime): string {
    $day = date('Y-m-d', strtotime($datetime));
    if ($day === date('Y-m-d'))                         return 'Today · ' . date('F j, Y', strtotime($datetime));
    if ($day === date('Y-m-d', strtotime('-1 day')))    return 'Yesterday · ' . date('F j, Y', strtotime($datetime));
    return date('l · F j, Y', strtotime($datetime));
}

$exportIcons = [
    'pdf'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M9 15h6"/><path d="M9 11h2"/><path d="M9 19h4"/></svg>',
    'xlsx' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h2"/><path d="M14 13h2"/><path d="M8 17h2"/><path d="M14 17h2"/></svg>',
    'csv'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h8"/></svg>',
];

include '../includes/layout.php';
?>

<div class="lg w-full px-4 sm:px-6 lg:px-8">
  <!-- Header -->
  <div class="lg-head">
    <div class="min-w-0">
      <h1 class="lg-title">Activity Logs</h1>
      <p class="lg-sub">Sign-ins, request updates and changes made across Documate.</p>
    </div>
    <div class="lg-export">
      <button type="button" class="btn-primary lg-export-btn" id="log-export-btn" onclick="toggleExportMenu(event)" aria-haspopup="menu" aria-expanded="false" aria-controls="log-export-menu">
        <svg class="lg-export-idle" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        <span class="lg-spinner" aria-hidden="true"></span>
        <svg class="lg-export-check" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
        <span class="lg-export-text">Export</span>
        <svg class="lg-export-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
      </button>
      <span id="log-export-status" class="sr-only" role="status" aria-live="polite"></span>
      <div class="lg-export-menu" id="log-export-menu" role="menu" hidden>
        <p class="lg-export-note">
          <?= number_format($totalLogs) ?> entr<?= $totalLogs === 1 ? 'y' : 'ies' ?> matching the current filters
        </p>
        <?php foreach ([
          'pdf'  => ['PDF report', 'Formatted for printing and sharing' . ($totalLogs > LOG_PDF_ROW_LIMIT ? ' · latest ' . number_format(LOG_PDF_ROW_LIMIT) . ' entries' : ''), 'is-pdf'],
          'xlsx' => ['Excel workbook', 'Filterable columns and a summary sheet', 'is-xlsx'],
          'csv'  => ['CSV file', 'Plain data for other tools', 'is-csv'],
        ] as $format => [$label, $hint, $tone]): ?>
        <a role="menuitem" href="<?= htmlspecialchars(logsUrl(['export' => $format, 'page' => null])) ?>" class="lg-export-item" data-export="<?= $format ?>" onclick="startLogExport(event, this)">
          <span class="lg-export-icon <?= $tone ?>"><?= $exportIcons[$format] ?></span>
          <span class="min-w-0">
            <span class="lg-export-label"><?= $label ?></span>
            <span class="lg-export-hint"><?= htmlspecialchars($hint) ?></span>
          </span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Categories -->
  <nav class="lg-cats" aria-label="Filter by category">
    <a href="<?= htmlspecialchars(logsUrl(['cat' => null, 'page' => null])) ?>" class="lg-cat<?= $filters['cat'] === '' ? ' is-on' : '' ?>" <?= $filters['cat'] === '' ? 'aria-current="true"' : '' ?>>
      <span class="lg-cat-label">All activity</span>
      <span class="lg-cat-count"><?= number_format($allCount) ?></span>
    </a>
    <?php foreach ($categories as $key => $category): $isOn = $filters['cat'] === $key; ?>
    <a href="<?= htmlspecialchars(logsUrl(['cat' => $key, 'page' => null])) ?>" class="lg-cat<?= $isOn ? ' is-on' : '' ?>" <?= $isOn ? 'aria-current="true"' : '' ?>>
      <i class="lg-dot" style="background:<?= $category['fg'] ?>"></i>
      <span class="lg-cat-label"><?= htmlspecialchars($category['label']) ?></span>
      <span class="lg-cat-count"><?= number_format($categoryCounts[$key]) ?></span>
    </a>
    <?php endforeach; ?>
  </nav>

  <section class="lg-card">
    <!-- Filters -->
    <form method="GET" class="lg-bar" id="log-filters">
      <?php if ($filters['cat'] !== ''): ?><input type="hidden" name="cat" value="<?= htmlspecialchars($filters['cat']) ?>"><?php endif; ?>
      <?php if ($filters['sort'] === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
      <div class="lg-search">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="search" name="q" value="<?= htmlspecialchars($filters['q']) ?>" class="form-input" placeholder="Search user, action or details" aria-label="Search logs">
      </div>
      <select name="role" class="form-input lg-select" aria-label="Role" onchange="this.form.submit()">
        <option value="">All roles</option>
        <?php foreach (['student' => 'Students', 'admin' => 'Registrar', 'superadmin' => 'Accountant'] as $value => $label): ?>
        <option value="<?= $value ?>" <?= $filters['role'] === $value ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
      <div class="lg-dates">
        <input type="date" name="from" value="<?= htmlspecialchars($filters['from']) ?>" max="<?= date('Y-m-d') ?>" class="form-input" aria-label="From date" onchange="this.form.submit()">
        <span aria-hidden="true">to</span>
        <input type="date" name="to" value="<?= htmlspecialchars($filters['to']) ?>" max="<?= date('Y-m-d') ?>" class="form-input" aria-label="To date" onchange="this.form.submit()">
      </div>
      <label class="lg-toggle">
        <input type="checkbox" name="views" value="hide" <?= $filters['views'] === 'hide' ? 'checked' : '' ?> onchange="this.form.submit()">
        <span class="lg-toggle-track" aria-hidden="true"><span></span></span>
        Hide page views
      </label>
      <div class="lg-bar-end">
        <?php if ($filtersActive): ?>
        <a href="logs.php" class="lg-reset">Reset</a>
        <?php endif; ?>
        <a href="<?= htmlspecialchars(logsUrl(['sort' => $filters['sort'] === 'new' ? 'old' : 'new', 'page' => null])) ?>" class="lg-sort" title="Change date order">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"<?= $filters['sort'] === 'new' ? '' : ' style="transform:scaleY(-1)"' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
          <span class="sort-label"><span><?= $filters['sort'] === 'new' ? 'Newest first' : 'Oldest first' ?></span><span aria-hidden="true"><?= $filters['sort'] === 'new' ? 'Oldest first' : 'Newest first' ?></span></span>
        </a>
      </div>
    </form>

    <!-- Log -->
    <div class="lg-table">
      <table class="w-full">
        <thead>
          <tr>
            <th class="lg-col-time">Time</th>
            <th class="lg-col-user">User</th>
            <th class="lg-col-activity">Activity</th>
            <th>Details</th>
          </tr>
        </thead>
        <tbody>
          <?php $lastDay = null; foreach ($logs as $entry):
            $day = date('Y-m-d', strtotime($entry['created_at']));
            $category = $categories[logCategoryKey((string) $entry['type'])];
            $who = trim((string) $entry['user']) ?: 'Unknown user';
            $ago = logAgo($entry['created_at']);
          ?>
          <?php if ($day !== $lastDay): $lastDay = $day; ?>
          <tr class="lg-day"><td colspan="4"><?= htmlspecialchars(logDayLabel($entry['created_at'])) ?></td></tr>
          <?php endif; ?>
          <tr class="lg-row">
            <td>
              <span class="lg-time"><?= date('g:i A', strtotime($entry['created_at'])) ?></span>
              <?php if ($ago !== ''): ?><span class="lg-ago"><?= $ago ?></span><?php endif; ?>
            </td>
            <td>
              <div class="lg-user">
                <span class="lg-avatar role-<?= htmlspecialchars((string) $entry['role']) ?>" aria-hidden="true"><?= htmlspecialchars(logInitials($who)) ?></span>
                <span class="min-w-0">
                  <span class="lg-name" title="<?= htmlspecialchars($who) ?>"><?= htmlspecialchars($who) ?></span>
                  <span class="lg-role"><?= htmlspecialchars(logRoleLabel((string) $entry['role'])) ?></span>
                </span>
              </div>
            </td>
            <td>
              <span class="lg-action"><?= htmlspecialchars($entry['action']) ?></span>
              <span class="lg-tag" style="background:<?= $category['bg'] ?>;color:<?= $category['fg'] ?>"><?= htmlspecialchars($category['label']) ?></span>
            </td>
            <td>
              <?php if (trim((string) $entry['details']) !== ''): ?>
              <span class="lg-details" title="<?= htmlspecialchars($entry['details']) ?>"><?= htmlspecialchars($entry['details']) ?></span>
              <?php else: ?>
              <span class="lg-muted">&mdash;</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (!$logs): ?>
      <div class="lg-empty">
        <span class="lg-empty-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg></span>
        <p class="lg-empty-title"><?= $filtersActive ? 'No activity matches these filters' : 'No activity recorded yet' ?></p>
        <?php if ($filtersActive): ?><a href="logs.php" class="lg-reset">Reset filters</a><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="lg-foot">
      <span class="lg-foot-text">
        <?= $totalLogs ? 'Showing ' . number_format($offset + 1) . '&ndash;' . number_format($offset + count($logs)) . ' of ' . number_format($totalLogs) : 'No entries to show' ?>
      </span>
      <?php if ($totalPages > 1): ?>
      <nav class="lg-pages" aria-label="Pagination">
        <?php
        $pageLink = static function (int $target, string $text, bool $disabled = false, bool $current = false): void {
            if ($disabled) { echo '<span class="lg-page-btn is-disabled">' . $text . '</span>'; return; }
            echo '<a href="' . htmlspecialchars(logsUrl(['page' => $target])) . '" class="lg-page-btn' . ($current ? ' is-on' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . $text . '</a>';
        };
        $pageLink($page - 1, '&lsaquo;', $page <= 1);
        $startPage = max(1, $page - 1);
        $endPage = min($totalPages, $page + 1);
        if ($startPage > 1) { $pageLink(1, '1'); if ($startPage > 2) echo '<span class="lg-gap">&hellip;</span>'; }
        for ($i = $startPage; $i <= $endPage; $i++) $pageLink($i, (string) $i, false, $i === $page);
        if ($endPage < $totalPages) { if ($endPage < $totalPages - 1) echo '<span class="lg-gap">&hellip;</span>'; $pageLink($totalPages, number_format($totalPages)); }
        $pageLink($page + 1, '&rsaquo;', $page >= $totalPages);
        ?>
      </nav>
      <?php endif; ?>
    </div>
  </section>
</div>

<style>
  .lg-head { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:1rem; margin-bottom:.9rem; }
  .lg-title { font-size:1.35rem; font-weight:700; line-height:1.2; color:var(--ink); }
  .lg-sub { margin-top:.2rem; font-size:.85rem; color:#7A5C62; }

  /* Export menu */
  .lg-export { position:relative; }
  .lg-export-btn { display:inline-flex; align-items:center; gap:.5rem; }
  .lg-export-menu { position:absolute; right:0; top:calc(100% + .4rem); z-index:40; width:19rem; padding:.4rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; box-shadow:0 14px 34px rgba(61,0,16,.16); }
  .lg-export-menu[hidden] { display:none; }
  .lg-export-note { padding:.35rem .55rem .45rem; font-size:.7rem; color:#9B7A82; border-bottom:1px solid #F0E2CF; margin-bottom:.25rem; }
  .lg-export-item { display:flex; align-items:center; gap:.65rem; padding:.55rem; border-radius:.6rem; }
  .lg-export-item:hover, .lg-export-item:focus-visible { background:#FFF8F0; outline:none; }
  .lg-export-icon { width:2.2rem; height:2.2rem; border-radius:.6rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
  .lg-export-icon.is-pdf { background:#FEE2E2; color:#B91C1C; }
  .lg-export-icon.is-xlsx { background:#DCFCE7; color:#166534; }
  .lg-export-icon.is-csv { background:#E0E7FF; color:#3730A3; }
  .lg-export-label { display:block; font-size:.82rem; font-weight:600; color:var(--ink); }
  .lg-export-hint { display:block; font-size:.7rem; color:#7A5C62; }

  /* Export in progress: a small spinner replaces the icon until the download starts */
  .lg-spinner, .lg-export-check { display:none; }
  .lg-spinner { width:15px; height:15px; border-radius:999px; border:2px solid rgba(255,248,240,.35); border-top-color:#FFF8F0; animation:lg-spin .7s linear infinite; }
  .lg-export-btn.is-busy, .lg-export-btn.is-done { cursor:default; }
  .lg-export-btn.is-busy { opacity:.95; }
  .lg-export-btn.is-busy .lg-spinner { display:inline-block; }
  .lg-export-btn.is-done .lg-export-check { display:inline-block; }
  .lg-export-btn.is-busy .lg-export-idle, .lg-export-btn.is-busy .lg-export-caret,
  .lg-export-btn.is-done .lg-export-idle, .lg-export-btn.is-done .lg-export-caret { display:none; }
  @keyframes lg-spin { to { transform:rotate(360deg); } }
  @media (prefers-reduced-motion: reduce) { .lg-spinner { animation-duration:1.6s; } }

  /* Category chips */
  .lg-cats { display:flex; flex-wrap:wrap; gap:.45rem; margin-bottom:.9rem; }
  .lg-cat { display:inline-flex; align-items:center; gap:.45rem; padding:.42rem .5rem .42rem .75rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:999px; font-size:.78rem; color:#5A4044; transition:border-color .15s, background .15s; }
  .lg-cat:hover { border-color:#D4AF8F; }
  .lg-cat.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .lg-cat-label { font-weight:500; white-space:nowrap; }
  .lg-cat-count { min-width:1.5rem; padding:0 .4rem; border-radius:999px; background:#F5E6CC; color:var(--brand); font-size:.68rem; font-weight:600; line-height:1.25rem; text-align:center; font-variant-numeric:tabular-nums; }
  .lg-cat.is-on .lg-cat-count { background:rgba(255,248,240,.2); color:#FFF8F0; }
  .lg-dot { width:.45rem; height:.45rem; border-radius:999px; flex-shrink:0; }
  .lg-cat.is-on .lg-dot { box-shadow:0 0 0 2px rgba(255,248,240,.85); }

  /* Card */
  .lg-card { display:flex; flex-direction:column; min-width:0; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; }
  .lg-bar { display:flex; flex-wrap:wrap; align-items:center; gap:.55rem; padding:.6rem 1rem; border-bottom:1px solid #F0E2CF; flex-shrink:0; }
  .lg-search { position:relative; flex:1 1 14rem; max-width:20rem; min-width:11rem; }
  .lg-search svg { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .lg-search .form-input { width:100%; padding:.45rem .7rem .45rem 2rem; font-size:.8rem; border-radius:.65rem; }
  .lg-select { width:auto; padding:.45rem 2rem .45rem .7rem; font-size:.8rem; border-radius:.65rem; }
  .lg-dates { display:flex; align-items:center; gap:.35rem; font-size:.75rem; color:#9B7A82; }
  .lg-dates .form-input { width:auto; padding:.4rem .5rem; font-size:.78rem; border-radius:.65rem; }
  .lg-toggle { display:inline-flex; align-items:center; gap:.45rem; font-size:.78rem; color:#5A4044; cursor:pointer; user-select:none; white-space:nowrap; }
  .lg-toggle input { position:absolute; opacity:0; width:1px; height:1px; }
  .lg-toggle-track { position:relative; width:2rem; height:1.1rem; border-radius:999px; background:#E8D5B7; transition:background .15s; }
  .lg-toggle-track span { position:absolute; top:.15rem; left:.15rem; width:.8rem; height:.8rem; border-radius:999px; background:#FFFFFF; box-shadow:0 1px 2px rgba(61,0,16,.2); transition:transform .15s; }
  .lg-toggle input:checked + .lg-toggle-track { background:var(--brand); }
  .lg-toggle input:checked + .lg-toggle-track span { transform:translateX(.9rem); }
  .lg-toggle input:focus-visible + .lg-toggle-track { outline:2px solid var(--brand); outline-offset:2px; }
  .lg-bar-end { display:flex; align-items:center; gap:.6rem; margin-left:auto; }
  .lg-reset { font-size:.78rem; font-weight:600; color:var(--brand); }
  .lg-reset:hover { text-decoration:underline; }
  .lg-sort { display:inline-flex; align-items:center; gap:.4rem; padding:.42rem .75rem; border:1px solid #E8D5B7; border-radius:.65rem; font-size:.78rem; font-weight:500; color:var(--brand); white-space:nowrap; }
  .lg-sort:hover { background:#F5E6CC; }

  /* Table */
  .lg-table { position:relative; overflow:auto; min-height:calc(2.3rem + 10 * 3.1rem); }
  .lg-table thead th { position:sticky; top:0; z-index:2; background:#FFF8F0; text-align:left; padding:.55rem 1rem; font-size:.68rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; border-bottom:1px solid #E8D5B7; white-space:nowrap; }
  .lg-col-time { width:7.5rem; }
  .lg-col-user { width:15rem; }
  .lg-col-activity { width:18rem; }
  .lg-day td { padding:.4rem 1rem; background:#FFFAF5; border-bottom:1px solid #F0E2CF; font-size:.7rem; font-weight:600; letter-spacing:.03em; color:var(--brand); }
  .lg-row td { padding:.45rem 1rem; height:3.1rem; border-bottom:1px solid #F7EEE2; vertical-align:middle; }
  .lg-row:hover td { background:#FFFCF9; }
  .lg-time { display:block; font-size:.8rem; font-weight:600; color:var(--ink); white-space:nowrap; font-variant-numeric:tabular-nums; }
  .lg-ago { display:block; font-size:.68rem; color:#9B7A82; }
  .lg-user { display:flex; align-items:center; gap:.6rem; min-width:0; }
  .lg-avatar { width:1.9rem; height:1.9rem; border-radius:999px; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:.66rem; font-weight:700; background:#F3F4F6; color:#4B5563; }
  .lg-avatar.role-student { background:#DBEAFE; color:#1E40AF; }
  .lg-avatar.role-admin { background:#FFE4E6; color:#9F1239; }
  .lg-avatar.role-superadmin { background:#FEF3C7; color:#92400E; }
  .lg-name { display:block; max-width:11rem; font-size:.82rem; font-weight:600; line-height:1.3; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .lg-role { display:block; font-size:.7rem; line-height:1.3; color:#9B7A82; }
  .lg-action { display:block; font-size:.82rem; font-weight:600; line-height:1.3; color:var(--ink); }
  .lg-tag { display:inline-block; margin-top:.15rem; padding:0 .45rem; border-radius:.35rem; font-size:.64rem; font-weight:600; line-height:1.15rem; }
  .lg-details { display:-webkit-box; -webkit-line-clamp:2; line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; font-size:.78rem; line-height:1.4; color:#5A4044; overflow-wrap:anywhere; }
  .lg-muted { font-size:.78rem; color:#C9B3A0; }
  .lg-empty { position:absolute; inset:2.3rem 0 0; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.4rem; text-align:center; padding:1rem; }
  .lg-empty-icon { width:3rem; height:3rem; border-radius:999px; display:flex; align-items:center; justify-content:center; background:#F5E6CC; color:var(--brand); margin-bottom:.2rem; }
  .lg-empty-title { font-size:.9rem; font-weight:600; color:var(--ink); }

  .lg-foot { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem; padding:.6rem 1rem; border-top:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0; }
  .lg-foot-text { font-size:.76rem; color:#9B7A82; }
  .lg-pages { display:flex; align-items:center; gap:.3rem; }
  .lg-page-btn { min-width:1.9rem; height:1.9rem; padding:0 .55rem; display:inline-flex; align-items:center; justify-content:center; border-radius:.5rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.76rem; font-weight:500; }
  .lg-page-btn:hover { background:#F5E6CC; }
  .lg-page-btn.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .lg-page-btn.is-disabled { color:#C9B3A0; background:transparent; cursor:default; }
  .lg-gap { padding:0 .2rem; font-size:.74rem; color:#9B7A82; }

  /* Laptop and desktop: exactly one screen tall, only the log scrolls. */
  @media (min-width:1024px) and (min-height:640px) {
    .lg { height:100%; min-height:0; display:flex; flex-direction:column; }
    .lg-head, .lg-cats { flex-shrink:0; }
    .lg-card { flex:1 1 auto; min-height:0; }
    .lg-table { flex:1 1 auto; min-height:0; }
  }
  @media (max-width:760px) {
    .lg-search { max-width:none; flex-basis:100%; }
    .lg-bar-end { margin-left:0; }
    .lg-col-user, .lg-row td:nth-child(2) { display:none; }
    .lg-table thead th:nth-child(2) { display:none; }
    .lg-export-menu { width:min(19rem, calc(100vw - 2rem)); }
  }
</style>

<script>
function toggleExportMenu(event) {
  event.stopPropagation();
  const menu = document.getElementById('log-export-menu');
  const open = menu.hidden;
  menu.hidden = !open;
  document.getElementById('log-export-btn').setAttribute('aria-expanded', open ? 'true' : 'false');
  if (open) { const first = menu.querySelector('a'); if (first) first.focus(); }
}

function closeExportMenu() {
  const menu = document.getElementById('log-export-menu');
  if (!menu || menu.hidden) return;
  menu.hidden = true;
  document.getElementById('log-export-btn').setAttribute('aria-expanded', 'false');
}

// Exports download through a hidden frame so the page stays put. The server sets a
// logExportReady cookie with the file, which is how the page knows the download began.
let logExportTimer = null;
let logExportToken = '';

function setLogExportState(state, text) {
  const button = document.getElementById('log-export-btn');
  button.classList.toggle('is-busy', state === 'busy');
  button.classList.toggle('is-done', state === 'done');
  button.disabled = state !== 'idle';
  button.querySelector('.lg-export-text').textContent = text;
  document.getElementById('log-export-status').textContent = state === 'idle' ? '' : text;
}

function startLogExport(event, link) {
  event.preventDefault();
  if (logExportTimer) return;
  closeExportMenu();
  const labels = { pdf: 'Preparing PDF…', xlsx: 'Preparing Excel…', csv: 'Preparing CSV…' };
  setLogExportState('busy', labels[link.dataset.export] || 'Preparing…');

  logExportToken = Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
  let frame = document.getElementById('log-export-frame');
  if (!frame) {
    frame = document.createElement('iframe');
    frame.id = 'log-export-frame';
    frame.title = 'Export download';
    frame.style.display = 'none';
    document.body.appendChild(frame);
  }
  // A file download leaves the frame empty; a page appearing in it means the export failed.
  frame.onload = () => {
    let doc = null;
    try { doc = frame.contentDocument; } catch (e) {}
    if (logExportTimer && doc && doc.body && doc.body.textContent.trim() !== '') finishLogExport(false);
  };
  frame.src = link.href + (link.href.includes('?') ? '&' : '?') + 'dl=' + logExportToken;

  const started = Date.now();
  logExportTimer = setInterval(() => {
    if (document.cookie.split('; ').includes('logExportReady=' + logExportToken)) finishLogExport(true);
    else if (Date.now() - started > 180000) finishLogExport(false);
  }, 250);
}

function finishLogExport(ok) {
  clearInterval(logExportTimer);
  logExportTimer = null;
  document.cookie = 'logExportReady=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  if (ok) {
    setLogExportState('done', 'Downloaded');
    setTimeout(() => setLogExportState('idle', 'Export'), 1800);
  } else {
    setLogExportState('idle', 'Export');
    showToast('The export could not be created. Please try again.', 'error');
  }
}

document.addEventListener('click', event => { if (!event.target.closest('.lg-export')) closeExportMenu(); });
document.addEventListener('keydown', event => { if (event.key === 'Escape') closeExportMenu(); });
</script>

<?php include '../includes/layout_end.php'; ?>
