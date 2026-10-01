<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
require_once '../includes/balance_import.php';
$pageTitle = 'Student Balances';
$db = getDBConnection();
ensureBalanceStorage($db);

// Uploads and the "already uploaded" decision are handled here and return to this page.
handleBalanceUploadRequest($db, $user ?? [], 'balances.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_import_id'])) {
    try {
        $removedName = deleteBalanceImport($db, (int) $_POST['delete_import_id']);
        if ($removedName !== null) {
            addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Removed Balance File', 'accountant', $removedName);
            $_SESSION['message'] = $removedName . ' was deleted.';
            $_SESSION['message_type'] = 'success';
        }
    } catch (Throwable $e) {
        error_log('Balance file delete: ' . $e->getMessage());
        $_SESSION['message'] = 'The file could not be deleted. Please try again.';
        $_SESSION['message_type'] = 'error';
    }
    header('Location: balances.php');
    exit;
}

// ── View state ─────────────────────────────────────────────
$search  = trim((string) ($_GET['search'] ?? ''));
$view    = (string) ($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'outstanding', 'clear'], true)) $view = 'all';
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

$imports = $db->query('SELECT * FROM balance_imports ORDER BY uploaded_at DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
$latestImport = $imports[0] ?? null;
$fileId = max(0, (int) ($_GET['file'] ?? 0));
$activeFile = null;
foreach ($imports as $import) {
    if ((int) $import['id'] === $fileId) $activeFile = $import;
}
if (!$activeFile) $fileId = 0;

// "All files" reads each student's current balance; a chosen file reads only its own rows.
if ($activeFile) {
    $fromSql     = 'balance_import_rows sb JOIN balance_imports bi ON bi.id = sb.import_id';
    $sourceWhere = ['sb.import_id = :file'];
    $sourceArgs  = [':file' => $fileId];
    $updatedCol  = 'bi.uploaded_at';
} else {
    $fromSql     = 'student_balances sb LEFT JOIN balance_imports bi ON bi.id = sb.import_id';
    $sourceWhere = [];
    $sourceArgs  = [];
    $updatedCol  = 'sb.updated_at';
}

// Whitelisted so the sort key can never reach the query as raw input.
$sortColumns = ['balance' => 'sb.remaining_balance', 'name' => 'sb.student_name', 'updated' => $updatedCol];
$sortKey = array_key_exists($_GET['sort'] ?? '', $sortColumns) ? $_GET['sort'] : 'balance';
if ($activeFile && $sortKey === 'updated') $sortKey = 'balance';
$sortDir = ($_GET['dir'] ?? ($sortKey === 'name' ? 'asc' : 'desc')) === 'asc' ? 'ASC' : 'DESC';

$baseWhere = $sourceWhere;
$args = $sourceArgs;
if ($search !== '') {
    $baseWhere[] = '(sb.studentId LIKE :qid OR sb.student_name LIKE :qname)';
    $args[':qid'] = '%' . $search . '%';
    $args[':qname'] = '%' . $search . '%';
}
$baseSql = $baseWhere ? 'WHERE ' . implode(' AND ', $baseWhere) : '';

$tabStmt = $db->prepare("SELECT COUNT(*) AS total, SUM(sb.remaining_balance > 0) AS owing FROM $fromSql $baseSql");
$tabStmt->execute($args);
$tabRow = $tabStmt->fetch(PDO::FETCH_ASSOC);
$tabCounts = ['all' => (int) ($tabRow['total'] ?? 0), 'outstanding' => (int) ($tabRow['owing'] ?? 0)];
$tabCounts['clear'] = $tabCounts['all'] - $tabCounts['outstanding'];

$where = $baseWhere;
if ($view === 'outstanding') $where[] = 'sb.remaining_balance > 0';
if ($view === 'clear')       $where[] = 'sb.remaining_balance <= 0';
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$totalMatching = $tabCounts[$view];
$totalPages = max(1, (int) ceil($totalMatching / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare(
    "SELECT sb.studentId, sb.student_name, sb.remaining_balance, sb.plan, sb.tuition_gross, sb.section,
            $updatedCol AS updated_at, bi.original_filename
     FROM $fromSql
     $whereSql
     ORDER BY {$sortColumns[$sortKey]} $sortDir, sb.student_name ASC
     LIMIT $perPage OFFSET $offset"
);
$stmt->execute($args);
$balances = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Which LRNs on this page belong to a registered student account.
$linkedIds = [];
if ($balances) {
    $ids = array_column($balances, 'studentId');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $linkStmt = $db->prepare("SELECT studentId FROM users WHERE role = 'student' AND studentId IN ($in)");
    $linkStmt->execute($ids);
    $linkedIds = array_flip(array_map('strval', $linkStmt->fetchAll(PDO::FETCH_COLUMN)));
}

// Headline figures describe the chosen source as a whole, not the current search.
$sourceSql = $sourceWhere ? 'WHERE ' . implode(' AND ', $sourceWhere) : '';
$summaryStmt = $db->prepare(
    "SELECT SUM(CASE WHEN sb.remaining_balance > 0 THEN sb.remaining_balance ELSE 0 END) AS outstanding,
            SUM(sb.remaining_balance > 0) AS owing,
            AVG(CASE WHEN sb.remaining_balance > 0 THEN sb.remaining_balance END) AS average_owed,
            COUNT(*) AS total
     FROM $fromSql $sourceSql"
);
$summaryStmt->execute($sourceArgs);
$summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);
$largestStmt = $db->prepare("SELECT sb.student_name, sb.remaining_balance FROM $fromSql " . ($sourceSql ? "$sourceSql AND" : 'WHERE') . " sb.remaining_balance > 0 ORDER BY sb.remaining_balance DESC LIMIT 1");
$largestStmt->execute($sourceArgs);
$largest = $largestStmt->fetch(PDO::FETCH_ASSOC);
// One line per payment plan: how many students are on it, what their tuition
// adds up to and how much of it is still due. Plans come from the Excel file.
$planStmt = $db->prepare(
    "SELECT sb.plan, COUNT(*) AS students,
            COALESCE(SUM(sb.tuition_gross), 0) AS tuition,
            COALESCE(SUM(CASE WHEN sb.remaining_balance > 0 THEN sb.remaining_balance ELSE 0 END), 0) AS due,
            SUM(sb.remaining_balance > 0) AS owing
     FROM $fromSql $sourceSql
     GROUP BY sb.plan"
);
$planStmt->execute($sourceArgs);
$planRows = [];
foreach ($planStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $planRows[$row['plan'] ?: '?'] = $row;
}
$planTotals = [];
foreach (balancePlanLabels() as $letter => $label) {
    $row = $planRows[$letter] ?? null;
    $planTotals[] = [
        'letter' => $letter,
        'label' => $label,
        'students' => (int) ($row['students'] ?? 0),
        'tuition' => (float) ($row['tuition'] ?? 0),
        'due' => (float) ($row['due'] ?? 0),
        'owing' => (int) ($row['owing'] ?? 0),
    ];
}
// Students whose row had no plan letter are shown only when there are any.
if (!empty($planRows['?']['students'])) {
    // Reading every file: a plan-less student is usually left over from a
    // balance file that was deleted, so say so instead of leaving it a mystery.
    $orphans = 0;
    if (!$activeFile) {
        $orphanStmt = $db->query('SELECT COUNT(*) FROM student_balances WHERE (plan IS NULL OR plan = "") AND import_id IS NULL');
        $orphans = (int) $orphanStmt->fetchColumn();
    }
    $planTotals[] = [
        'letter' => '—',
        'label' => 'No plan on file',
        'students' => (int) $planRows['?']['students'],
        'tuition' => (float) $planRows['?']['tuition'],
        'due' => (float) $planRows['?']['due'],
        'owing' => (int) $planRows['?']['owing'],
        'orphan' => $orphans >= (int) $planRows['?']['students'],
    ];
}
$planHasData = array_sum(array_column($planTotals, 'students')) > 0;

$totalOutstanding = (float) ($summary['outstanding'] ?? 0);
$studentsOwing    = (int) ($summary['owing'] ?? 0);
$averageOwed      = (float) ($summary['average_owed'] ?? 0);

// Files panel: newest first, narrowed by its own search and paged.
$fileSearch = trim((string) ($_GET['fq'] ?? ''));
$filesPerPage = 5;
$matchingImports = $fileSearch === '' ? $imports : array_values(array_filter($imports, static function (array $import) use ($fileSearch): bool {
    return mb_stripos($import['original_filename'] . ' ' . ($import['school_year'] ?? ''), $fileSearch) !== false;
}));
$fileTotal = count($matchingImports);
$fileTotalPages = max(1, (int) ceil($fileTotal / $filesPerPage));
$filePage = min(max(1, (int) ($_GET['fpage'] ?? 1)), $fileTotalPages);
$fileOffset = ($filePage - 1) * $filesPerPage;
$pageImports = array_slice($matchingImports, $fileOffset, $filesPerPage);

/** Rebuild the current URL with some parameters changed. */
function balancesUrl(array $overrides = []): string {
    $params = array_intersect_key($_GET, array_flip(['search', 'view', 'file', 'sort', 'dir', 'page', 'fq', 'fpage']));
    $params = array_merge($params, $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    if (($params['view'] ?? 'all') === 'all')   unset($params['view']);
    if ((int) ($params['fpage'] ?? 1) === 1)     unset($params['fpage']);
    if ((int) ($params['page'] ?? 1) === 1)      unset($params['page']);
    return 'balances.php' . ($params ? '?' . http_build_query($params) : '');
}

/** Column heading that sorts by its column; the chevron flips with the direction. */
function balanceSortHeader(string $key, string $label, string $sortKey, string $sortDir): string {
    $active = $key === $sortKey;
    $next = $active ? ($sortDir === 'ASC' ? 'desc' : 'asc') : ($key === 'name' ? 'asc' : 'desc');
    $icon = '<svg class="sb-sort-icon' . ($active && $sortDir === 'ASC' ? ' is-asc' : '') . '" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>';
    return '<a href="' . htmlspecialchars(balancesUrl(['sort' => $key, 'dir' => $next, 'page' => 1])) . '" class="sb-sort' . ($active ? ' is-on' : '') . '">'
        . htmlspecialchars($label) . $icon . '</a>';
}

/** Peso amounts are whole numbers here; the cents are noise on a ledger. */
function balancePeso(float $amount): string {
    return 'PHP ' . number_format($amount, 0);
}

/** Spreadsheets arrive in capitals; show names the way people write them. */
function balanceName(?string $name): string {
    $name = trim((string) $name);
    if ($name === '') return 'Unknown student';
    return mb_strtoupper($name) === $name ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
}

function balanceInitials(string $name): string {
    $words = preg_split('/[\s,]+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
    return mb_strtoupper(implode('', array_map(static fn($w) => mb_substr($w, 0, 1), array_slice($words, 0, 2)))) ?: '?';
}

function balanceAgo(string $datetime): string {
    $diff = max(0, time() - strtotime($datetime));
    if ($diff < 3600)       return max(1, (int) floor($diff / 60)) . 'm ago';
    if ($diff < 86400)      return floor($diff / 3600) . 'h ago';
    if ($diff < 30 * 86400) return floor($diff / 86400) . 'd ago';
    return date('M j, Y', strtotime($datetime));
}

function balanceShortDate(string $datetime): string {
    $ts = strtotime($datetime);
    return date(date('Y', $ts) === date('Y') ? 'M j, g:i A' : 'M j, Y, g:i A', $ts);
}

$filtersActive = $search !== '' || $view !== 'all';
$showUpdated = !$activeFile;

include '../includes/layout.php';
?>

<div class="sb w-full px-4 sm:px-6 lg:px-8">
  <!-- Header -->
  <div class="sb-head">
    <div class="min-w-0">
      <h1 class="sb-title">Student Balances</h1>
      <p class="sb-sub">Balances from the school's accounting files, used when clearing document requests.</p>
    </div>
    <button type="button" class="btn-primary sb-upload-btn" onclick="openModal('upload-modal')">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
      Upload Balance File
    </button>
  </div>

  <!-- Headline figures for the chosen source -->
  <section class="sb-kpis" aria-label="Balance summary">
    <div class="sb-kpi">
      <span class="sb-kpi-label">Total outstanding</span>
      <span class="sb-kpi-value is-owed"><?= balancePeso($totalOutstanding) ?></span>
      <span class="sb-kpi-note">Owed by <?= number_format($studentsOwing) ?> student<?= $studentsOwing === 1 ? '' : 's' ?></span>
    </div>
    <div class="sb-kpi">
      <span class="sb-kpi-label">Largest balance</span>
      <span class="sb-kpi-value"><?= $largest ? balancePeso((float) $largest['remaining_balance']) : '&mdash;' ?></span>
      <span class="sb-kpi-note sb-ellipsis"><?= $largest ? htmlspecialchars(balanceName($largest['student_name'])) : 'No one has a balance' ?></span>
    </div>
    <div class="sb-kpi">
      <span class="sb-kpi-label">Average balance</span>
      <span class="sb-kpi-value"><?= $studentsOwing ? balancePeso($averageOwed) : '&mdash;' ?></span>
      <span class="sb-kpi-note">Among students with a balance</span>
    </div>
    <div class="sb-kpi">
      <?php if ($activeFile): ?>
      <span class="sb-kpi-label">File uploaded</span>
      <span class="sb-kpi-value"><?= date('M j, Y', strtotime($activeFile['uploaded_at'])) ?></span>
      <span class="sb-kpi-note"><?= number_format((int) ($summary['total'] ?? 0)) ?> records<?= (int) $activeFile['unmatched_rows'] > 0 ? ' &middot; ' . (int) $activeFile['unmatched_rows'] . ' unmatched' : '' ?></span>
      <?php else: ?>
      <span class="sb-kpi-label">Last upload</span>
      <span class="sb-kpi-value"><?= $latestImport ? date('M j, Y', strtotime($latestImport['uploaded_at'])) : '&mdash;' ?></span>
      <span class="sb-kpi-note"><?= $latestImport ? number_format((int) $latestImport['rows_updated']) . ' records &middot; ' . balanceAgo($latestImport['uploaded_at']) : 'No file uploaded yet' ?></span>
      <?php endif; ?>
    </div>
  </section>

  <?php if ($planHasData): ?>
  <!-- Totals per payment plan, straight from the uploaded file -->
  <section class="sb-plans" aria-label="Totals per payment plan">
    <?php foreach ($planTotals as $plan): $isEmpty = $plan['students'] === 0; ?>
    <div class="sb-plan<?= $isEmpty ? ' is-empty' : '' ?>">
      <div class="sb-plan-head">
        <span class="sb-plan-letter"><?= htmlspecialchars($plan['letter']) ?></span>
        <span class="sb-plan-name"><?= htmlspecialchars($plan['label']) ?></span>
        <span class="sb-plan-count"><?= number_format($plan['students']) ?> student<?= $plan['students'] === 1 ? '' : 's' ?></span>
      </div>
      <dl class="sb-plan-figures">
        <div>
          <dt>Tuition</dt>
          <dd><?= balancePeso($plan['tuition']) ?></dd>
        </div>
        <div>
          <dt>Still due</dt>
          <dd class="<?= $plan['due'] > 0 ? 'is-owed' : '' ?>"><?= balancePeso($plan['due']) ?></dd>
        </div>
      </dl>
      <p class="sb-plan-note">
        <?php if (!empty($plan['orphan'])): ?>
        From a file that is no longer on record
        <?php else: ?>
        <?= $plan['owing'] > 0 ? number_format($plan['owing']) . ' still owing' : ($isEmpty ? 'No one on this plan' : 'Fully paid') ?>
        <?php endif; ?>
      </p>
    </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <div class="sb-layout">
    <!-- Ledger -->
    <section class="sb-card sb-ledger">
      <div class="sb-bar">
        <form method="GET" class="sb-search" role="search">
          <?php foreach (['view' => $view !== 'all' ? $view : '', 'file' => $fileId ?: '', 'fq' => $fileSearch, 'fpage' => $filePage > 1 ? $filePage : ''] as $field => $value): if ($value === '') continue; ?>
          <input type="hidden" name="<?= $field ?>" value="<?= htmlspecialchars((string) $value) ?>">
          <?php endforeach; ?>
          <input type="hidden" name="sort" value="<?= htmlspecialchars($sortKey) ?>">
          <input type="hidden" name="dir" value="<?= $sortDir === 'ASC' ? 'asc' : 'desc' ?>">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="search" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search name or LRN" class="form-input" aria-label="Search name or LRN">
          <?php if ($search !== ''): ?>
          <a href="<?= htmlspecialchars(balancesUrl(['search' => null, 'page' => 1])) ?>" class="sb-search-clear" aria-label="Clear search">&times;</a>
          <?php endif; ?>
        </form>

        <?php if ($activeFile): ?>
        <div class="sb-source" title="<?= htmlspecialchars($activeFile['original_filename']) ?>">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg>
          <span class="sb-ellipsis">Reading <strong><?= htmlspecialchars($activeFile['original_filename']) ?></strong>
            &middot; uploaded <?= date('M j, Y', strtotime($activeFile['uploaded_at'])) ?><?= !empty($activeFile['school_year']) ? ' &middot; S.Y. ' . htmlspecialchars(str_replace('-', '–', $activeFile['school_year'])) : '' ?></span>
          <a href="<?= htmlspecialchars(balancesUrl(['file' => null, 'page' => 1, 'sort' => null, 'dir' => null])) ?>" class="sb-source-clear">All files</a>
        </div>
        <?php endif; ?>

        <div class="sb-seg" role="group" aria-label="Filter by balance">
          <?php foreach (['all' => 'All', 'outstanding' => 'With balance', 'clear' => 'No balance'] as $key => $label): $isOn = $view === $key; ?>
          <a href="<?= htmlspecialchars(balancesUrl(['view' => $key, 'page' => 1])) ?>" class="sb-seg-item<?= $isOn ? ' is-on' : '' ?>" <?= $isOn ? 'aria-current="true"' : '' ?>
             title="<?= $key === 'outstanding' ? 'Students who still have an unpaid amount' : ($key === 'clear' ? 'Students whose balance is PHP 0' : 'Every student') ?>">
            <?php if ($key !== 'all'): ?><i class="sb-dot" style="background:<?= $key === 'outstanding' ? '#DC2626' : '#10B981' ?>"></i><?php endif; ?>
            <?= $label ?>
            <span class="sb-seg-count"><?= number_format($tabCounts[$key]) ?></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="sb-table">
        <table class="w-full">
          <thead>
            <tr>
              <th><?= balanceSortHeader('name', 'Student', $sortKey, $sortDir) ?></th>
              <th>Plan</th>
              <th>Account</th>
              <th>Status</th>
              <th class="is-right"><?= balanceSortHeader('balance', 'Balance', $sortKey, $sortDir) ?></th>
              <?php if ($showUpdated): ?><th><?= balanceSortHeader('updated', 'Updated', $sortKey, $sortDir) ?></th><?php endif; ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($balances as $balance):
            $hasBalance = (float) $balance['remaining_balance'] > 0;
            $name = balanceName($balance['student_name']);
            $isLinked = isset($linkedIds[(string) $balance['studentId']]);
          ?>
            <tr class="sb-row">
              <td>
                <div class="sb-student">
                  <span class="sb-avatar" aria-hidden="true"><?= htmlspecialchars(balanceInitials($name)) ?></span>
                  <span class="min-w-0">
                    <span class="sb-name" title="<?= htmlspecialchars($name) ?>"><?= htmlspecialchars($name) ?></span>
                    <span class="sb-lrn">LRN <?= htmlspecialchars($balance['studentId']) ?><?= !empty($balance['section']) ? ' &middot; ' . htmlspecialchars($balance['section']) : '' ?></span>
                  </span>
                </div>
              </td>
              <td>
                <?php $planLetter = balanceCleanPlan($balance['plan'] ?? ''); ?>
                <?php if ($planLetter !== ''): ?>
                <span class="sb-plan-chip" title="Tuition <?= balancePeso((float) ($balance['tuition_gross'] ?? 0)) ?>">
                  <b><?= $planLetter ?></b><?= htmlspecialchars(balancePlanLabels()[$planLetter]) ?>
                </span>
                <?php else: ?>
                <span class="sb-meta">&mdash;</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($isLinked): ?>
                <span class="sb-account is-linked" title="This LRN matches a registered student account">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                  Registered
                </span>
                <?php else: ?>
                <span class="sb-account" title="No student account uses this LRN yet">Not registered</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($hasBalance): ?>
                <span class="sb-status is-owing"><i class="sb-dot"></i>With balance</span>
                <?php else: ?>
                <span class="sb-status is-clear"><i class="sb-dot"></i>No balance</span>
                <?php endif; ?>
              </td>
              <td class="is-right">
                <span class="sb-amount<?= $hasBalance ? ' is-owing' : '' ?>"><?= balancePeso((float) $balance['remaining_balance']) ?></span>
              </td>
              <?php if ($showUpdated): ?>
              <td>
                <span class="sb-meta"><?= date('M j, Y', strtotime($balance['updated_at'])) ?></span>
                <?php if (!empty($balance['original_filename'])): ?>
                <span class="sb-lrn sb-ellipsis" title="From <?= htmlspecialchars($balance['original_filename']) ?>"><?= htmlspecialchars($balance['original_filename']) ?></span>
                <?php endif; ?>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (!$balances): ?>
        <div class="sb-empty">
          <span class="sb-empty-icon" aria-hidden="true">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
          </span>
          <?php if ($filtersActive): ?>
          <p class="sb-empty-title">No balances match this view</p>
          <p class="sb-empty-text">Try another search or tab.</p>
          <?php elseif ($activeFile): ?>
          <p class="sb-empty-title">No student rows stored for this file</p>
          <p class="sb-empty-text">Upload the file again to read its balances.</p>
          <?php else: ?>
          <p class="sb-empty-title">No balances imported yet</p>
          <p class="sb-empty-text">Upload the accounting file to load student balances.</p>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="sb-foot">
        <span class="sb-foot-text">
          <?php if ($totalMatching > 0): ?>
          Showing <?= $offset + 1 ?>&ndash;<?= $offset + count($balances) ?> of <?= number_format($totalMatching) ?>
          <?php else: ?>
          No records to show
          <?php endif; ?>
        </span>
        <?php if ($totalPages > 1): ?>
        <nav class="sb-pages" aria-label="Pagination">
          <?php
          $pageLink = static function (int $target, string $text, bool $disabled = false, bool $current = false): void {
              if ($disabled) { echo '<span class="sb-page-btn is-disabled">' . $text . '</span>'; return; }
              echo '<a href="' . htmlspecialchars(balancesUrl(['page' => $target])) . '" class="sb-page-btn' . ($current ? ' is-on' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . $text . '</a>';
          };
          $pageLink($page - 1, '&lsaquo;', $page <= 1);
          $startPage = max(1, $page - 1);
          $endPage = min($totalPages, $page + 1);
          if ($startPage > 1) { $pageLink(1, '1'); if ($startPage > 2) echo '<span class="sb-gap">&hellip;</span>'; }
          for ($i = $startPage; $i <= $endPage; $i++) $pageLink($i, (string) $i, false, $i === $page);
          if ($endPage < $totalPages) { if ($endPage < $totalPages - 1) echo '<span class="sb-gap">&hellip;</span>'; $pageLink($totalPages, (string) $totalPages); }
          $pageLink($page + 1, '&rsaquo;', $page >= $totalPages);
          ?>
        </nav>
        <?php endif; ?>
      </div>
    </section>

    <!-- Balance files -->
    <aside class="sb-card sb-panel" aria-label="Balance files">
      <div class="sb-panel-head">
        <div class="min-w-0">
          <h2>Balance files</h2>
          <p><?= count($imports) ?> uploaded file<?= count($imports) === 1 ? '' : 's' ?></p>
        </div>
      </div>

      <form method="GET" class="sb-panel-search" role="search">
        <?php foreach (['search' => $search, 'view' => $view !== 'all' ? $view : '', 'file' => $fileId ?: '', 'sort' => (string) ($_GET['sort'] ?? ''), 'dir' => (string) ($_GET['dir'] ?? '')] as $field => $value): if ((string) $value === '') continue; ?>
        <input type="hidden" name="<?= $field ?>" value="<?= htmlspecialchars((string) $value) ?>">
        <?php endforeach; ?>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="search" name="fq" value="<?= htmlspecialchars($fileSearch) ?>" class="form-input" placeholder="Find a file" aria-label="Find a file">
        <?php if ($fileSearch !== ''): ?>
        <a href="<?= htmlspecialchars(balancesUrl(['fq' => null, 'fpage' => null])) ?>" class="sb-panel-search-clear" aria-label="Clear file search">&times;</a>
        <?php endif; ?>
      </form>

      <div class="sb-panel-list">
        <a href="<?= htmlspecialchars(balancesUrl(['file' => null, 'page' => 1, 'sort' => null, 'dir' => null])) ?>" class="sb-file-all<?= $activeFile ? '' : ' is-on' ?>" <?= $activeFile ? '' : 'aria-current="true"' ?>>
          <span class="sb-file-icon is-all" aria-hidden="true">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
          </span>
          <span class="sb-file-body">
            <span class="sb-file-name">All files</span>
            <span class="sb-file-meta">Current balance of every student</span>
          </span>
        </a>

        <?php foreach ($pageImports as $import):
          $isOn = (int) $import['id'] === $fileId;
        ?>
        <div class="sb-file<?= $isOn ? ' is-on' : '' ?>">
          <a href="<?= htmlspecialchars(balancesUrl(['file' => $isOn ? null : (int) $import['id'], 'page' => 1, 'sort' => null, 'dir' => null])) ?>" class="sb-file-link" <?= $isOn ? 'aria-current="true"' : '' ?>>
            <span class="sb-file-icon" aria-hidden="true">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h2"/><path d="M14 13h2"/><path d="M8 17h2"/><path d="M14 17h2"/></svg>
            </span>
            <span class="sb-file-body">
              <span class="sb-file-name" title="<?= htmlspecialchars($import['original_filename']) ?>"><?= htmlspecialchars($import['original_filename']) ?></span>
              <span class="sb-file-meta">
                <?php if (!empty($import['school_year'])): ?>S.Y. <?= htmlspecialchars(str_replace('-', '–', $import['school_year'])) ?> &middot;<?php endif; ?>
                <?= number_format((int) $import['rows_updated']) ?> records &middot; <?= balanceShortDate($import['uploaded_at']) ?>
              </span>
            </span>
          </a>
          <div class="sb-file-actions">
            <a href="uploads/balances/<?= rawurlencode($import['stored_filename']) ?>" download="<?= htmlspecialchars($import['original_filename']) ?>" class="sb-icon-btn" title="Download file" aria-label="Download <?= htmlspecialchars($import['original_filename']) ?>">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            </a>
            <button type="button" class="sb-icon-btn is-danger" title="Delete file" aria-label="Delete <?= htmlspecialchars($import['original_filename']) ?>"
                    data-value="<?= (int) $import['id'] ?>" data-name="<?= htmlspecialchars($import['original_filename']) ?>"
                    data-uploaded="<?= htmlspecialchars(date('M j, Y \a\t g:i A', strtotime($import['uploaded_at']))) ?>"
                    onclick="confirmFileDelete(this)">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
            </button>
          </div>
        </div>
        <?php endforeach; ?>

        <?php if (!$imports): ?>
        <div class="sb-panel-empty">
          <p>No files uploaded yet.</p>
          <button type="button" class="btn-outline text-sm" onclick="openModal('upload-modal')">Upload a file</button>
        </div>
        <?php elseif (!$pageImports): ?>
        <p class="sb-panel-empty">No file matches &ldquo;<?= htmlspecialchars($fileSearch) ?>&rdquo;.</p>
        <?php endif; ?>
      </div>

      <div class="sb-panel-foot">
        <span class="sb-foot-text"><?= $fileTotal ? ($fileOffset + 1) . '&ndash;' . ($fileOffset + count($pageImports)) . ' of ' . $fileTotal . ' file' . ($fileTotal === 1 ? '' : 's') : 'No files' ?></span>
        <nav class="sb-pages" aria-label="File pages">
          <?php if ($filePage > 1): ?>
          <a href="<?= htmlspecialchars(balancesUrl(['fpage' => $filePage - 1])) ?>" class="sb-page-btn" aria-label="Previous files">&lsaquo;</a>
          <?php else: ?>
          <span class="sb-page-btn is-disabled" aria-hidden="true">&lsaquo;</span>
          <?php endif; ?>
          <span class="sb-page-status"><?= $filePage ?> / <?= $fileTotalPages ?></span>
          <?php if ($filePage < $fileTotalPages): ?>
          <a href="<?= htmlspecialchars(balancesUrl(['fpage' => $filePage + 1])) ?>" class="sb-page-btn" aria-label="Next files">&rsaquo;</a>
          <?php else: ?>
          <span class="sb-page-btn is-disabled" aria-hidden="true">&rsaquo;</span>
          <?php endif; ?>
        </nav>
      </div>
    </aside>
  </div>
</div>

<!-- Delete file confirmation -->
<div id="file-delete-modal" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FEE2E2">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#B91C1C" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
    </div>
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Delete this file?</h3>
    <p class="text-sm" style="color:#7A5C62;overflow-wrap:anywhere">
      Are you sure you want to delete <strong id="file-delete-name" style="color:var(--ink)"></strong>, uploaded <span id="file-delete-date"></span>?
    </p>
    <p class="text-xs mt-3 mb-5 rounded-lg p-2.5" style="color:#7A5C62;background:#FFF8F0;border:1px solid #F0E2CF">
      Students whose current balance came from this file will use the newest other file that lists them.
      Students found only in this file will no longer have a balance on file.
    </p>
    <form method="POST" class="flex gap-3">
      <input type="hidden" id="file-delete-id" name="delete_import_id" value="">
      <button type="button" onclick="closeModal('file-delete-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
      <button type="submit" class="btn-primary flex-1 justify-center" style="background:#B91C1C;border-color:#B91C1C">Delete file</button>
    </form>
  </div>
</div>

<?php renderBalanceUploadModals('balances.php'); ?>

<style>
  .sb-head { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:1rem; margin-bottom:.9rem; }
  .sb-title { font-size:1.35rem; font-weight:700; color:var(--ink); line-height:1.2; }
  .sb-sub { margin-top:.2rem; font-size:.85rem; color:#7A5C62; }
  .sb-upload-btn { display:inline-flex; align-items:center; gap:.5rem; }
  .sb-ellipsis { display:block; min-width:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

  /* Headline figures */
  .sb-kpis { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); margin-bottom:.9rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; }
  .sb-kpi { display:flex; flex-direction:column; min-width:0; padding:.8rem 1.2rem .85rem; }
  .sb-kpi + .sb-kpi { border-left:1px solid #F0E2CF; }
  .sb-kpi-label { font-size:.68rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; }
  .sb-kpi-value { margin-top:.35rem; font-size:1.5rem; font-weight:700; line-height:1.15; color:var(--ink); font-variant-numeric:tabular-nums; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .sb-kpi-value.is-owed { color:#B91C1C; }
  .sb-kpi-note { margin-top:.25rem; font-size:.74rem; color:#7A5C62; }

  /* Payment plans, one card each */
  .sb-plans { display:grid; grid-template-columns:repeat(auto-fit, minmax(10.5rem, 1fr)); gap:.6rem; margin-bottom:.9rem; }
  .sb-plan { background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; padding:.7rem .9rem .75rem; min-width:0; }
  .sb-plan.is-empty { background:#FDF9F4; }
  .sb-plan.is-empty .sb-plan-letter { background:#F0E2CF; color:#9B7A82; }
  .sb-plan-head { display:flex; align-items:center; gap:.45rem; min-width:0; }
  .sb-plan-letter {
    display:inline-flex; align-items:center; justify-content:center; flex-shrink:0;
    width:1.4rem; height:1.4rem; border-radius:.45rem; background:var(--brand); color:#FFF8F0;
    font-size:.75rem; font-weight:700;
  }
  .sb-plan-name { font-size:.82rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .sb-plan-count { margin-left:auto; flex-shrink:0; font-size:.68rem; color:#9B7A82; white-space:nowrap; }
  /* Tuition over still-due, one per line, so narrow cards stay even. */
  .sb-plan-figures { display:flex; flex-direction:column; gap:.2rem; margin:.5rem 0 0; }
  .sb-plan-figures > div { display:flex; align-items:baseline; justify-content:space-between; gap:.6rem; }
  .sb-plan-figures dt { font-size:.65rem; font-weight:600; letter-spacing:.04em; text-transform:uppercase; color:#9B7A82; white-space:nowrap; }
  .sb-plan-figures dd { margin:0; font-size:.9rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; white-space:nowrap; }
  .sb-plan-figures dd.is-owed { color:#B91C1C; }
  .sb-plan-note { margin:.4rem 0 0; font-size:.7rem; color:#7A5C62; }

  /* The plan a student pays on, beside their name */
  .sb-plan-chip {
    display:inline-flex; align-items:center; gap:.35rem; padding:.15rem .5rem .15rem .3rem;
    border-radius:999px; background:#F7ECDF; color:#5A4044; font-size:.72rem; white-space:nowrap;
  }
  .sb-plan-chip b {
    display:inline-flex; align-items:center; justify-content:center;
    width:1.05rem; height:1.05rem; border-radius:999px; background:var(--brand); color:#FFF8F0; font-size:.63rem;
  }

  /* Ledger on the left, files on the right */
  .sb-layout { display:grid; grid-template-columns:minmax(0, 1fr) 19rem; gap:1rem; align-items:start; }
  .sb-card { display:flex; flex-direction:column; min-width:0; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; }

  .sb-bar { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem; padding:.6rem 1rem; border-bottom:1px solid #F0E2CF; flex-shrink:0; }
  .sb-search { position:relative; flex:0 1 17rem; min-width:11rem; }
  .sb-search svg { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .sb-search .form-input { width:100%; padding:.45rem 1.9rem .45rem 2rem; font-size:.8rem; border-radius:.65rem; }
  .sb-search-clear { position:absolute; right:.6rem; top:50%; transform:translateY(-50%); color:#9B7A82; font-size:1.05rem; line-height:1; }
  .sb-search-clear:hover { color:var(--brand); }

  .sb-seg { display:inline-flex; gap:.2rem; padding:.2rem; background:#FFF8F0; border:1px solid #E8D5B7; border-radius:.75rem; }
  .sb-seg-item { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; padding:.35rem .7rem; border-radius:.55rem; font-size:.76rem; font-weight:500; color:#7A5C62; white-space:nowrap; }
  .sb-seg-item:hover { color:var(--brand); }
  .sb-seg-item.is-on { background:#FFFFFF; color:var(--brand); font-weight:600; box-shadow:0 1px 3px rgba(61,0,16,.12); }
  .sb-seg-count { min-width:1.3rem; padding:0 .35rem; border-radius:999px; background:#F5E6CC; color:var(--brand); font-size:.66rem; font-weight:600; text-align:center; line-height:1.15rem; }
  .sb-seg-item.is-on .sb-seg-count { background:var(--brand); color:#FFF8F0; }
  .sb-dot { width:.4rem; height:.4rem; border-radius:999px; display:inline-block; flex-shrink:0; }

  /* Which file the table is reading, shown in the toolbar so it costs no height */
  .sb-source { display:flex; align-items:center; gap:.45rem; flex:1 1 16rem; min-width:0; padding:.36rem .4rem .36rem .7rem; font-size:.74rem; color:#7A5C62; background:#FFF6EC; border:1px solid #F0D9BF; border-radius:.65rem; }
  .sb-source svg { flex-shrink:0; color:var(--brand); }
  .sb-source strong { color:var(--ink); }
  .sb-source-clear { flex-shrink:0; margin-left:auto; padding:.1rem .5rem; border-radius:.4rem; font-weight:600; color:var(--brand); white-space:nowrap; }
  .sb-source-clear:hover { background:#F5E6CC; }

  /* Table: tall enough for a full page, so the footer never jumps */
  .sb-table { position:relative; overflow-x:auto; min-height:calc(2.3rem + 10 * 2.9rem); }
  .sb-table thead th { background:#FFF8F0; text-align:left; padding:.55rem .85rem; font-size:.68rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; border-bottom:1px solid #E8D5B7; white-space:nowrap; }
  .sb-table .is-right { text-align:right; }
  .sb-row td { padding:.3rem .85rem; height:2.9rem; border-bottom:1px solid #F5EADB; vertical-align:middle; }
  .sb-row:hover td { background:#FFFAF5; }
  .sb-sort { display:inline-flex; align-items:center; gap:.3rem; color:#9B7A82; }
  .sb-sort:hover, .sb-sort.is-on { color:var(--brand); }
  .sb-sort-icon { opacity:0; transition:transform .15s; }
  .sb-sort:hover .sb-sort-icon { opacity:.5; }
  .sb-sort.is-on .sb-sort-icon { opacity:1; }
  .sb-sort-icon.is-asc { transform:rotate(180deg); }

  .sb-student { display:flex; align-items:center; gap:.65rem; min-width:0; }
  .sb-avatar { width:1.9rem; height:1.9rem; border-radius:999px; display:flex; align-items:center; justify-content:center; flex-shrink:0; background:#F5E6CC; color:var(--brand); font-size:.68rem; font-weight:700; }
  .sb-name { display:block; max-width:15rem; font-size:.84rem; line-height:1.3; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .sb-lrn { display:block; max-width:13rem; font-size:.72rem; line-height:1.3; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .sb-meta { display:block; font-size:.78rem; line-height:1.3; color:#7A5C62; white-space:nowrap; }
  .sb-account { display:inline-flex; align-items:center; gap:.3rem; font-size:.74rem; color:#A8918A; white-space:nowrap; }
  .sb-account.is-linked { color:#1E40AF; font-weight:500; }
  .sb-status { display:inline-flex; align-items:center; gap:.4rem; font-size:.76rem; font-weight:500; white-space:nowrap; }
  .sb-status.is-owing { color:#B91C1C; }
  .sb-status.is-owing .sb-dot { background:#DC2626; box-shadow:0 0 0 3px #FEE2E2; }
  .sb-status.is-clear { color:#065F46; }
  .sb-status.is-clear .sb-dot { background:#10B981; box-shadow:0 0 0 3px #D1FAE5; }
  .sb-amount { font-size:.86rem; font-weight:600; color:#B9A08A; font-variant-numeric:tabular-nums; white-space:nowrap; }
  .sb-amount.is-owing { color:var(--ink); }

  .sb-icon-btn { display:inline-flex; align-items:center; justify-content:center; width:1.75rem; height:1.75rem; border-radius:.5rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); transition:background .12s, border-color .12s; }
  .sb-icon-btn:hover { background:#F5E6CC; border-color:#D4AF8F; }
  .sb-icon-btn.is-danger { color:#9F1239; }
  .sb-icon-btn.is-danger:hover { background:#FEE2E2; border-color:#FCA5A5; }

  .sb-empty { position:absolute; inset:2.3rem 0 0; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:1rem; }
  .sb-empty-icon { width:3rem; height:3rem; border-radius:999px; display:flex; align-items:center; justify-content:center; background:#F5E6CC; color:var(--brand); margin-bottom:.6rem; }
  .sb-empty-title { font-size:.9rem; font-weight:600; color:var(--ink); }
  .sb-empty-text { margin-top:.2rem; font-size:.8rem; color:#9B7A82; }

  .sb-foot { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem; padding:.6rem 1rem; border-top:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0; }
  .sb-foot-text { font-size:.76rem; color:#9B7A82; }
  .sb-pages { display:flex; align-items:center; gap:.3rem; }
  .sb-page-btn { min-width:1.9rem; height:1.9rem; padding:0 .55rem; display:inline-flex; align-items:center; justify-content:center; border-radius:.5rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.76rem; font-weight:500; }
  .sb-page-btn:hover { background:#F5E6CC; }
  .sb-page-btn.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .sb-page-btn.is-disabled { color:#C9B3A0; background:transparent; cursor:default; }
  .sb-gap { padding:0 .2rem; font-size:.74rem; color:#9B7A82; }

  /* Balance files panel */
  .sb-panel-head { padding:.75rem 1rem .6rem; flex-shrink:0; }
  .sb-panel-head h2 { font-size:.9rem; font-weight:700; color:var(--ink); }
  .sb-panel-head p { margin-top:.05rem; font-size:.72rem; color:#9B7A82; }
  .sb-panel-search { position:relative; margin:0 1rem .7rem; flex-shrink:0; }
  .sb-panel-search-clear { position:absolute; right:.55rem; top:50%; transform:translateY(-50%); color:#9B7A82; font-size:1rem; line-height:1; }
  .sb-panel-search-clear:hover { color:var(--brand); }
  .sb-panel-foot { display:flex; align-items:center; justify-content:space-between; gap:.5rem; padding:.55rem 1rem; border-top:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0; }
  .sb-panel-foot .sb-page-btn { min-width:1.75rem; height:1.75rem; padding:0 .4rem; }
  .sb-page-status { min-width:2.6rem; text-align:center; font-size:.74rem; font-weight:500; color:#7A5C62; font-variant-numeric:tabular-nums; }
  .sb-panel-search svg { position:absolute; left:.65rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .sb-panel-search .form-input { width:100%; padding:.38rem .7rem .38rem 1.9rem; font-size:.76rem; border-radius:.6rem; }
  .sb-panel-list { padding:.4rem .5rem .6rem; overflow-y:auto; border-top:1px solid #F0E2CF; }

  .sb-file-all, .sb-file { display:flex; align-items:center; gap:.4rem; border-radius:.65rem; }
  .sb-file-all { padding:.5rem; }
  .sb-file-all:hover, .sb-file:hover { background:#FFFAF5; }
  .sb-file-all.is-on, .sb-file.is-on { background:#FFF3E6; box-shadow:inset 0 0 0 1px #E8C9A8; }
  .sb-file-link { display:flex; align-items:center; gap:.6rem; flex:1; min-width:0; padding:.5rem 0 .5rem .5rem; }
  .sb-file-icon { width:2rem; height:2rem; border-radius:.55rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; background:#E7F5EC; color:#166534; }
  .sb-file-icon.is-all { background:#F5E6CC; color:var(--brand); }
  .sb-file-body { display:flex; flex-direction:column; flex:1; min-width:0; }
  .sb-file-name { font-size:.78rem; font-weight:600; line-height:1.3; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .sb-file.is-on .sb-file-name, .sb-file-all.is-on .sb-file-name { color:var(--brand); }
  .sb-file-meta { display:flex; flex-wrap:wrap; align-items:center; gap:.3rem; font-size:.68rem; line-height:1.35; color:#9B7A82; }
  .sb-file-actions { display:flex; gap:.25rem; flex-shrink:0; padding-right:.45rem; opacity:.55; transition:opacity .12s; }
  .sb-file:hover .sb-file-actions, .sb-file.is-on .sb-file-actions, .sb-file-actions:focus-within { opacity:1; }
  .sb-panel-empty { padding:1.5rem .75rem; text-align:center; font-size:.8rem; color:#9B7A82; display:flex; flex-direction:column; align-items:center; gap:.6rem; }

  /* Wide screens: exactly one screen tall; the table and the file list scroll inside their cards. */
  @media (min-width:1400px) and (min-height:640px) {
    .sb { height:100%; min-height:0; display:flex; flex-direction:column; }
    .sb-head, .sb-kpis { flex-shrink:0; }
    .sb-layout { flex:1 1 auto; min-height:0; align-items:stretch; }
    .sb-layout > .sb-card { min-height:0; }
    .sb-table { flex:1 1 auto; min-height:0; overflow:auto; }
    .sb-table thead th { position:sticky; top:0; z-index:2; }
    .sb-panel-list { flex:1 1 auto; min-height:0; }
  }
  @media (max-width:1399px) {
    .sb-layout { grid-template-columns:minmax(0, 1fr); }
  }
  @media (max-width:900px) {
    .sb-kpis { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .sb-plans { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .sb-kpi:nth-child(3) { border-left:0; }
    .sb-kpi:nth-child(n+3) { border-top:1px solid #F0E2CF; }
  }
  @media (max-width:640px) {
    .sb-search { flex:1 1 100%; }
    .sb-kpi { padding:.8rem .95rem; }
    .sb-kpi-value { font-size:1.2rem; }
    .sb-upload-btn { width:100%; justify-content:center; }
    /* On a phone keep who, which plan and how much; account, status and date drop out. */
    .sb-table th:nth-child(3), .sb-table td:nth-child(3),
    .sb-table th:nth-child(4), .sb-table td:nth-child(4),
    .sb-table th:nth-child(6), .sb-table td:nth-child(6) { display:none; }
    .sb-row td { padding:.3rem .75rem; }
    .sb-name { max-width:12rem; }
    .sb-file-actions { opacity:1; }
  }
</style>

<script>
function confirmFileDelete(button) {
  document.getElementById('file-delete-id').value = button.dataset.value;
  document.getElementById('file-delete-name').textContent = button.dataset.name;
  document.getElementById('file-delete-date').textContent = button.dataset.uploaded;
  openModal('file-delete-modal');
}

</script>

<?php include '../includes/layout_end.php'; ?>
