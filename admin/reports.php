<?php
require_once '../includes/config.php';
$requiredRoles = ['admin', 'superadmin'];
require_once '../includes/auth.php';
$pageTitle = 'Reports';

$db = getDBConnection();
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Reports', $user['role'], 'Accessed Advanced Reports & Analytics');
}

// ── Reporting period ───────────────────────────────────────
// A preset wins over typed dates; every figure on the page and on the
// printout is scoped to the resulting range.
$today = date('Y-m-d');
$presets = [
    '7d'        => ['Last 7 days',  date('Y-m-d', strtotime('-6 days')),              $today],
    '30d'       => ['Last 30 days', date('Y-m-d', strtotime('-29 days')),             $today],
    'month'     => ['This month',   date('Y-m-01'),                                    $today],
    'lastmonth' => ['Last month',   date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'year'      => ['This year',    date('Y-01-01'),                                   $today],
];

$preset = $_GET['preset'] ?? '';
if (isset($presets[$preset])) {
    [, $startDate, $endDate] = $presets[$preset];
} else {
    $startDate = $_GET['start_date'] ?? date('Y-m-01');
    $endDate   = $_GET['end_date']   ?? $today;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !strtotime($startDate)) $startDate = date('Y-m-01');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) || !strtotime($endDate))     $endDate   = $today;
    if ($startDate > $endDate) { [$startDate, $endDate] = [$endDate, $startDate]; }
    // Name the range after a preset when the dates happen to match one.
    $preset = '';
    foreach ($presets as $key => [, $s, $e]) {
        if ($s === $startDate && $e === $endDate) { $preset = $key; break; }
    }
}

$periodDays = (int) round((strtotime($endDate) - strtotime($startDate)) / 86400) + 1;
$prevEnd    = date('Y-m-d', strtotime($startDate . ' -1 day'));
$prevStart  = date('Y-m-d', strtotime($prevEnd . ' -' . ($periodDays - 1) . ' days'));

$range = ['start' => $startDate, 'end' => $endDate];
$inRange = 'dr.deleted_at IS NULL AND DATE(dr.date) BETWEEN :start AND :end';

// Workflow order, with the colours the status badges use elsewhere.
$statusOrder = [
    'Pending'              => '#F59E0B',
    'Sent to Accountant'   => '#F59E0B',
    'Cleared to Registrar' => '#10B981',
    'Processing'           => '#3B82F6',
    'On Hold'              => '#F43F5E',
    'Ready for Release'    => '#10B981',
    'Claimed'              => '#9CA3AF',
    'Invalid'              => '#EF4444',
];
$openStatuses = ['Pending', 'Sent to Accountant', 'Cleared to Registrar', 'Processing', 'On Hold'];
$doneStatuses = ['Ready for Release', 'Claimed'];
$sqlList = static fn(array $items): string => implode(',', array_map(fn($s) => "'" . str_replace("'", "''", $s) . "'", $items));
$openSql = $sqlList($openStatuses);

// A request is due processing_days after it was filed.
$typeJoin = "LEFT JOIN document_types dt ON CONVERT(dt.name USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.type USING utf8mb4) COLLATE utf8mb4_unicode_ci";
$dueExpr  = "DATE_ADD(DATE(dr.date), INTERVAL COALESCE(dt.processing_days, 0) DAY)";

$fetchOne = static function (string $sql, array $args = []) use ($db) {
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};
$fetchAll = static function (string $sql, array $args = []) use ($db) {
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};

try {
    // ── Headline figures ───────────────────────────────────
    $summary = $fetchOne(
        "SELECT COUNT(*) AS total,
                COUNT(DISTINCT dr.studentId) AS students,
                SUM(dr.status IN ($openSql)) AS open_count,
                SUM(dr.status IN ('Ready for Release','Claimed')) AS done_count,
                SUM(dr.status = 'Claimed') AS claimed,
                SUM(dr.status = 'Invalid') AS invalid,
                SUM(dr.status = 'On Hold') AS on_hold,
                SUM(dr.status IN ($openSql) AND $dueExpr < CURDATE()) AS overdue,
                AVG(CASE WHEN dr.status IN ($openSql) THEN DATEDIFF(CURDATE(), DATE(dr.date)) END) AS open_age
         FROM document_requests dr $typeJoin WHERE $inRange",
        $range
    );
    $previous = $fetchOne(
        "SELECT COUNT(*) AS total FROM document_requests dr WHERE $inRange",
        ['start' => $prevStart, 'end' => $prevEnd]
    );

    // ── Status pipeline ────────────────────────────────────
    $statusCounts = array_fill_keys(array_keys($statusOrder), 0);
    foreach ($fetchAll("SELECT dr.status, COUNT(*) AS c FROM document_requests dr WHERE $inRange GROUP BY dr.status", $range) as $row) {
        $statusCounts[$row['status']] = (int) $row['c'];
    }

    // ── Document types ─────────────────────────────────────
    $typeRows = $fetchAll(
        "SELECT dr.type,
                COUNT(*) AS total,
                SUM(dr.status IN ('Ready for Release','Claimed')) AS done,
                SUM(dr.status = 'Claimed') AS claimed,
                SUM(dr.status = 'Ready for Release') AS ready,
                SUM(dr.status IN ($openSql)) AS open_count,
                SUM(dr.status IN ($openSql) AND $dueExpr < CURDATE()) AS overdue
         FROM document_requests dr $typeJoin WHERE $inRange
         GROUP BY dr.type ORDER BY total DESC, dr.type",
        $range
    );

    // ── Accountant clearance & certificates ────────────────
    $clearance = $fetchOne(
        "SELECT SUM(dr.status = 'Sent to Accountant') AS waiting,
                SUM(dr.accountantCleared = 1) AS cleared,
                SUM(dr.status = 'On Hold') AS on_hold
         FROM document_requests dr WHERE $inRange",
        $range
    );
    $balances = $fetchOne("SELECT COUNT(*) AS students, SUM(remaining_balance > 0) AS owing, COALESCE(SUM(CASE WHEN remaining_balance > 0 THEN remaining_balance END), 0) AS outstanding FROM student_balances");

    // The same payment plans the Accountant's Excel uses, so the report can be
    // read against the school's own ledger.
    $planRows = [];
    foreach ($fetchAll(
        "SELECT plan, COUNT(*) AS students,
                COALESCE(SUM(tuition_gross), 0) AS tuition,
                COALESCE(SUM(CASE WHEN remaining_balance > 0 THEN remaining_balance END), 0) AS due
         FROM student_balances GROUP BY plan"
    ) as $row) {
        $planRows[$row['plan'] ?: '?'] = $row;
    }
    $certificates = $fetchOne(
        "SELECT COUNT(*) AS generated_count, SUM(completed_at IS NOT NULL AND DATE(completed_at) BETWEEN :start2 AND :end2) AS completed
         FROM generated_certificates WHERE DATE(generated_at) BETWEEN :start AND :end",
        $range + ['start2' => $startDate, 'end2' => $endDate]
    );

    // ── Requests in the period ─────────────────────────────
    $recentRequests = $fetchAll(
        "SELECT dr.id, dr.student, dr.type, dr.date, dr.status, $dueExpr AS due_date,
                (dr.status IN ($openSql) AND $dueExpr < CURDATE()) AS is_overdue
         FROM document_requests dr $typeJoin WHERE $inRange
         ORDER BY dr.date DESC, dr.id DESC LIMIT 10",
        $range
    );
    $reportError = '';
} catch (PDOException $e) {
    error_log('Reports error: ' . $e->getMessage());
    $reportError = 'Some figures could not be loaded. Please try again.';
    $summary = $previous = $clearance = $balances = $certificates = [];
    $statusCounts = array_fill_keys(array_keys($statusOrder), 0);
    $typeRows = $recentRequests = $planRows = [];
}

// One line per payment plan, in the order the accounting file lists them.
require_once __DIR__ . '/../includes/balance_import.php';
$planTotals = [];
foreach (balancePlanLabels() as $letter => $label) {
    $row = $planRows[$letter] ?? null;
    if (!$row) continue;                       // a plan nobody is on is left out
    $planTotals[] = [
        'letter'   => $letter,
        'label'    => $label,
        'students' => (int) $row['students'],
        'tuition'  => (float) $row['tuition'],
        'due'      => (float) $row['due'],
    ];
}
if (!empty($planRows['?']['students'])) {
    $planTotals[] = [
        'letter'   => '—',
        'label'    => 'No plan on file',
        'students' => (int) $planRows['?']['students'],
        'tuition'  => (float) $planRows['?']['tuition'],
        'due'      => (float) $planRows['?']['due'],
    ];
}

$totalRequests  = (int) ($summary['total'] ?? 0);
$prevTotal      = (int) ($previous['total'] ?? 0);
$openCount      = (int) ($summary['open_count'] ?? 0);
$doneCount      = (int) ($summary['done_count'] ?? 0);
$claimedCount   = (int) ($summary['claimed'] ?? 0);
$overdueCount   = (int) ($summary['overdue'] ?? 0);
$onHoldCount    = (int) ($summary['on_hold'] ?? 0);
$invalidCount   = (int) ($summary['invalid'] ?? 0);
$studentCount   = (int) ($summary['students'] ?? 0);
$openAge        = isset($summary['open_age']) ? round((float) $summary['open_age'], 1) : null;
$completionRate = $totalRequests > 0 ? (int) round($doneCount / $totalRequests * 100) : 0;
$pct            = static fn(int $part, int $whole): string => $whole > 0 ? rtrim(rtrim(number_format($part / $whole * 100, 1), '0'), '.') . '%' : '0%';

// Change against the period of the same length just before this one.
if ($prevTotal > 0) {
    $change = (int) round(($totalRequests - $prevTotal) / $prevTotal * 100);
    $changeText = ($change > 0 ? '+' : '') . $change . '% vs previous ' . $periodDays . ' days';
} else {
    $change = null;
    $changeText = $totalRequests > 0 ? 'None in the previous ' . $periodDays . ' days' : 'No requests in either period';
}

$periodLabel = date('M j, Y', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate));
$maxType = max(array_merge([1], array_map(fn($t) => (int) $t['total'], $typeRows)));

include '../includes/layout.php';
?>

<div class="rp w-full px-6 pb-8 report-screen">
  <!-- Header -->
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Reports</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Document request performance for <strong style="color:var(--ink)"><?= htmlspecialchars($periodLabel) ?></strong> &middot; <?= $periodDays ?> day<?= $periodDays === 1 ? '' : 's' ?></p>
    </div>
    <button type="button" onclick="window.print()" class="btn-outline">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
      Print Report
    </button>
  </div>

  <?php if ($reportError !== ''): ?>
  <div class="mb-4 px-4 py-3 rounded-xl text-sm" style="background:#FEE2E2;color:#991B1B"><?= htmlspecialchars($reportError) ?></div>
  <?php endif; ?>

  <!-- Period -->
  <div class="rp-period">
    <nav class="rp-presets" aria-label="Reporting period">
      <?php foreach ($presets as $key => [$label]): ?>
      <a href="?preset=<?= $key ?>" class="rp-preset<?= $preset === $key ? ' is-on' : '' ?>" <?= $preset === $key ? 'aria-current="true"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
    <form method="GET" class="rp-custom">
      <label class="rp-date">
        <span>From</span>
        <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" max="<?= $today ?>">
      </label>
      <span class="rp-dash" aria-hidden="true">&ndash;</span>
      <label class="rp-date">
        <span>To</span>
        <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" max="<?= $today ?>">
      </label>
      <button type="submit" class="btn-primary rp-apply">Apply</button>
    </form>
  </div>

  <!-- Headline figures -->
  <div class="rp-kpis">
    <div class="rp-kpi">
      <p class="rp-kpi-label">Requests received</p>
      <p class="rp-kpi-value"><?= number_format($totalRequests) ?></p>
      <p class="rp-kpi-note">
        <?php if ($change !== null): ?>
        <span class="rp-change <?= $change > 0 ? 'is-up' : ($change < 0 ? 'is-down' : '') ?>"><?= $change > 0 ? '&#9650;' : ($change < 0 ? '&#9660;' : '&#9679;') ?></span>
        <?php endif; ?>
        <?= htmlspecialchars($changeText) ?>
      </p>
    </div>
    <div class="rp-kpi">
      <p class="rp-kpi-label">Completed</p>
      <p class="rp-kpi-value"><?= number_format($doneCount) ?> <span class="rp-kpi-unit"><?= $completionRate ?>%</span></p>
      <div class="rp-meter" aria-hidden="true"><span style="width:<?= $completionRate ?>%"></span></div>
      <p class="rp-kpi-note"><?= $claimedCount ?> claimed &middot; <?= $doneCount - $claimedCount ?> ready for release</p>
    </div>
    <div class="rp-kpi">
      <p class="rp-kpi-label">Still open</p>
      <p class="rp-kpi-value"><?= number_format($openCount) ?></p>
      <p class="rp-kpi-note">
        <?php if ($overdueCount > 0): ?><span class="rp-flag"><?= $overdueCount ?> overdue</span><?php else: ?>None overdue<?php endif; ?>
        <?php if ($openAge !== null): ?> &middot; avg. <?= $openAge ?> days old<?php endif; ?>
      </p>
    </div>
    <div class="rp-kpi">
      <p class="rp-kpi-label">Students served</p>
      <p class="rp-kpi-value"><?= number_format($studentCount) ?></p>
      <p class="rp-kpi-note"><?= $studentCount > 0 ? number_format($totalRequests / $studentCount, 1) . ' requests per student' : 'No requests in this period' ?></p>
    </div>
  </div>

  <div class="rp-grid">
    <!-- Status pipeline -->
    <section class="rp-card rp-span-2">
      <header class="rp-card-head">
        <div>
          <h2>Status breakdown</h2>
          <p>Where this period's requests are now, in workflow order</p>
        </div>
      </header>
      <table class="rp-table">
        <thead><tr><th>Status</th><th class="rp-num">Requests</th><th class="rp-share-col">Share</th></tr></thead>
        <tbody>
          <?php foreach ($statusOrder as $status => $color): $n = $statusCounts[$status] ?? 0; ?>
          <tr class="<?= $n === 0 ? 'is-empty' : '' ?>">
            <td><span class="rp-status"><i style="background:<?= $color ?>"></i><?= htmlspecialchars($status) ?></span></td>
            <td class="rp-num"><?= $n ?></td>
            <td class="rp-share-col">
              <div class="rp-share"><div class="rp-bar"><span style="width:<?= $totalRequests ? round($n / $totalRequests * 100, 1) : 0 ?>%;background:<?= $color ?>"></span></div><em><?= $pct($n, $totalRequests) ?></em></div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td>Total</td><td class="rp-num"><?= $totalRequests ?></td><td class="rp-share-col"><div class="rp-share"><div class="rp-bar is-blank"></div><em>100%</em></div></td></tr></tfoot>
      </table>
    </section>

    <!-- Needs attention -->
    <section class="rp-card">
      <header class="rp-card-head">
        <div>
          <h2>Needs attention</h2>
          <p>Requests that are late or stuck</p>
        </div>
      </header>
      <ul class="rp-list">
        <li>
          <span class="rp-list-icon" style="background:#FEE2E2;color:#B91C1C"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
          <span class="rp-list-text"><strong>Overdue</strong><small>Past their processing days</small></span>
          <span class="rp-list-value<?= $overdueCount ? ' is-alert' : '' ?>"><?= $overdueCount ?></span>
        </li>
        <li>
          <span class="rp-list-icon" style="background:#FFE4E6;color:#9F1239"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg></span>
          <span class="rp-list-text"><strong>On hold</strong><small>Waiting on the student</small></span>
          <span class="rp-list-value"><?= $onHoldCount ?></span>
        </li>
        <li>
          <span class="rp-list-icon" style="background:#FEF3C7;color:#92400E"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg></span>
          <span class="rp-list-text"><strong>Invalid</strong><small>Rejected submissions</small></span>
          <span class="rp-list-value"><?= $invalidCount ?></span>
        </li>
        <li>
          <span class="rp-list-icon" style="background:#F5E6CC;color:var(--brand)"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span>
          <span class="rp-list-text"><strong>Average age</strong><small>Of requests still open</small></span>
          <span class="rp-list-value"><?= $openAge !== null ? $openAge . 'd' : '—' ?></span>
        </li>
      </ul>
    </section>

    <!-- Document types -->
    <section class="rp-card rp-span-2">
      <header class="rp-card-head">
        <div>
          <h2>Document types</h2>
          <p>How many of each document were requested and how many the students already have</p>
        </div>
      </header>
      <?php if ($typeRows): ?>
      <table class="rp-table">
        <thead><tr><th>Document</th><th class="rp-share-col is-narrow">Requests</th><th class="rp-num">Claimed</th><th class="rp-num">Ready</th><th class="rp-num">Open</th><th class="rp-num">Overdue</th></tr></thead>
        <tbody>
          <?php foreach ($typeRows as $t): $n = (int) $t['total']; $claimed = (int) $t['claimed']; ?>
          <tr>
            <td class="rp-strong whitespace-nowrap"><?= htmlspecialchars($t['type']) ?></td>
            <td class="rp-share-col is-narrow">
              <div class="rp-share"><div class="rp-bar"><span style="width:<?= round($n / $maxType * 100, 1) ?>%"></span></div><em><?= $n ?></em></div>
            </td>
            <td class="rp-num"><?= $claimed ?><?= $claimed > 0 ? ' <small style="color:#9B7A82">' . round($claimed / $n * 100) . '%</small>' : '' ?></td>
            <td class="rp-num"><?= (int) $t['ready'] ?></td>
            <td class="rp-num"><?= (int) $t['open_count'] ?></td>
            <td class="rp-num"><?= (int) $t['overdue'] > 0 ? '<span class="rp-flag">' . (int) $t['overdue'] . '</span>' : '0' ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?>
      <p class="rp-empty">No requests were filed in this period.</p>
      <?php endif; ?>
    </section>

    <!-- Clearance & certificates -->
    <section class="rp-card">
      <header class="rp-card-head">
        <div>
          <h2>Clearance &amp; certificates</h2>
          <p>Accounting checks and certificate work</p>
        </div>
      </header>
      <dl class="rp-facts">
        <div><dt>Waiting for Accountant</dt><dd><?= (int) ($clearance['waiting'] ?? 0) ?></dd></div>
        <div><dt>Cleared by Accountant</dt><dd><?= (int) ($clearance['cleared'] ?? 0) ?></dd></div>
        <div><dt>Certificates generated</dt><dd><?= (int) ($certificates['generated_count'] ?? 0) ?></dd></div>
        <div><dt>Certificates completed</dt><dd><?= (int) ($certificates['completed'] ?? 0) ?></dd></div>
      </dl>
      <div class="rp-balance">
        <p class="rp-balance-label">Outstanding balances <span>as of today</span></p>
        <p class="rp-balance-value">PHP <?= number_format((float) ($balances['outstanding'] ?? 0), 2) ?></p>
        <p class="rp-balance-note"><?= (int) ($balances['owing'] ?? 0) ?> of <?= (int) ($balances['students'] ?? 0) ?> students on file still owe a balance</p>
      </div>
      <?php if ($planTotals): ?>
      <table class="rp-table rp-plans">
        <thead><tr><th>Payment plan</th><th class="rp-num">Tuition</th><th class="rp-num">Still due</th></tr></thead>
        <tbody>
          <?php foreach ($planTotals as $plan): ?>
          <tr>
            <td class="whitespace-nowrap">
              <span class="rp-strong"><?= htmlspecialchars($plan['letter'] === '—' ? $plan['label'] : $plan['letter'] . ' · ' . $plan['label'], ENT_QUOTES) ?></span>
              <small><?= number_format($plan['students']) ?> student<?= $plan['students'] === 1 ? '' : 's' ?></small>
            </td>
            <td class="rp-num"><?= number_format($plan['tuition']) ?></td>
            <td class="rp-num<?= $plan['due'] > 0 ? ' rp-owed' : '' ?>"><?= number_format($plan['due']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </section>

    <!-- Requests in the period -->
    <section class="rp-card rp-span-3">
      <header class="rp-card-head">
        <div>
          <h2>Latest requests</h2>
          <p>The 10 most recent requests filed in this period</p>
        </div>
        <a href="requests.php" class="rp-link">Open Document Requests &rarr;</a>
      </header>
      <?php if ($recentRequests): ?>
      <div class="overflow-x-auto">
        <table class="rp-table">
          <thead><tr><th>Reference</th><th>Student</th><th>Document</th><th>Filed</th><th>Due</th><th>Status</th></tr></thead>
          <tbody>
            <?php foreach ($recentRequests as $r): ?>
            <tr>
              <td class="rp-ref"><?= htmlspecialchars($r['id']) ?></td>
              <td class="rp-strong"><?= htmlspecialchars($r['student']) ?></td>
              <td><?= htmlspecialchars($r['type']) ?></td>
              <td class="whitespace-nowrap"><?= date('M j, Y', strtotime($r['date'])) ?></td>
              <td class="whitespace-nowrap">
                <?php if (in_array($r['status'], $openStatuses, true)): ?>
                  <?= date('M j, Y', strtotime($r['due_date'])) ?><?php if ($r['is_overdue']): ?> <span class="rp-flag">Overdue</span><?php endif; ?>
                <?php else: ?>&mdash;<?php endif; ?>
              </td>
              <td><?= statusBadge($r['status']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <p class="rp-empty">No requests were filed in this period.</p>
      <?php endif; ?>
    </section>
  </div>
</div>

<!-- Printed version -->
<div class="print-report">
  <div class="pr-head">
    <div>
      <p class="pr-school">South City Homes Academy</p>
      <h1>Document Request Report</h1>
      <p class="pr-sub">Reporting period: <strong><?= htmlspecialchars(date('F j, Y', strtotime($startDate))) ?> &ndash; <?= htmlspecialchars(date('F j, Y', strtotime($endDate))) ?></strong> (<?= $periodDays ?> day<?= $periodDays === 1 ? '' : 's' ?>)</p>
    </div>
    <div class="pr-meta">
      <p>Generated <?= date('F j, Y g:i A') ?></p>
      <?php if (!empty($user['name'])): ?><p>By <?= htmlspecialchars($user['name']) ?></p><?php endif; ?>
      <p>Documate</p>
    </div>
  </div>

  <section>
    <h2>Summary</h2>
    <table class="pr-kpis"><tr>
      <td><span>Requests received</span><strong><?= $totalRequests ?></strong><small><?= htmlspecialchars($changeText) ?></small></td>
      <td><span>Completed</span><strong><?= $doneCount ?> (<?= $completionRate ?>%)</strong><small><?= $claimedCount ?> claimed</small></td>
      <td><span>Still open</span><strong><?= $openCount ?></strong><small><?= $overdueCount ?> overdue</small></td>
      <td><span>Students served</span><strong><?= $studentCount ?></strong><small>Unique students</small></td>
    </tr></table>
  </section>

  <section>
    <h2>Status breakdown</h2>
    <table>
      <thead><tr><th>Status</th><th class="pr-num">Requests</th><th class="pr-num">Share</th></tr></thead>
      <tbody>
        <?php foreach ($statusOrder as $status => $color): $n = $statusCounts[$status] ?? 0; ?>
        <tr><td><?= htmlspecialchars($status) ?></td><td class="pr-num"><?= $n ?></td><td class="pr-num"><?= $pct($n, $totalRequests) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><td>Total</td><td class="pr-num"><?= $totalRequests ?></td><td class="pr-num">100%</td></tr></tfoot>
    </table>
  </section>

  <section>
    <h2>Document types</h2>
    <table>
      <thead><tr><th>Document</th><th class="pr-num">Requests</th><th class="pr-num">Share</th><th class="pr-num">Claimed</th><th class="pr-num">Ready</th><th class="pr-num">Open</th><th class="pr-num">Overdue</th></tr></thead>
      <tbody>
        <?php foreach ($typeRows as $t): ?>
        <tr><td><?= htmlspecialchars($t['type']) ?></td><td class="pr-num"><?= (int) $t['total'] ?></td><td class="pr-num"><?= $pct((int) $t['total'], $totalRequests) ?></td><td class="pr-num"><?= (int) $t['claimed'] ?></td><td class="pr-num"><?= (int) $t['ready'] ?></td><td class="pr-num"><?= (int) $t['open_count'] ?></td><td class="pr-num"><?= (int) $t['overdue'] ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$typeRows): ?><tr><td colspan="7">No requests were filed in this period.</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr><td>Total</td><td class="pr-num"><?= $totalRequests ?></td><td class="pr-num">100%</td><td class="pr-num"><?= $claimedCount ?></td><td class="pr-num"><?= $doneCount - $claimedCount ?></td><td class="pr-num"><?= $openCount ?></td><td class="pr-num"><?= $overdueCount ?></td></tr></tfoot>
    </table>
  </section>

  <section class="pr-two">
    <table>
      <thead><tr><th colspan="2">Needs attention</th></tr></thead>
      <tbody>
        <tr><td>Overdue</td><td class="pr-num"><?= $overdueCount ?></td></tr>
        <tr><td>On hold</td><td class="pr-num"><?= $onHoldCount ?></td></tr>
        <tr><td>Invalid</td><td class="pr-num"><?= $invalidCount ?></td></tr>
        <tr><td>Average age of open requests</td><td class="pr-num"><?= $openAge !== null ? $openAge . ' days' : '—' ?></td></tr>
      </tbody>
    </table>
    <table>
      <thead><tr><th colspan="2">Clearance &amp; certificates</th></tr></thead>
      <tbody>
        <tr><td>Waiting for Accountant</td><td class="pr-num"><?= (int) ($clearance['waiting'] ?? 0) ?></td></tr>
        <tr><td>Cleared by Accountant</td><td class="pr-num"><?= (int) ($clearance['cleared'] ?? 0) ?></td></tr>
        <tr><td>Certificates generated / completed</td><td class="pr-num"><?= (int) ($certificates['generated_count'] ?? 0) ?> / <?= (int) ($certificates['completed'] ?? 0) ?></td></tr>
        <tr><td>Outstanding balances (today)</td><td class="pr-num">PHP <?= number_format((float) ($balances['outstanding'] ?? 0), 2) ?></td></tr>
      </tbody>
    </table>
  </section>

  <?php if ($planTotals): ?>
  <section>
    <h2>Payment plans</h2>
    <table>
      <thead><tr><th>Plan</th><th class="pr-num">Students</th><th class="pr-num">Tuition</th><th class="pr-num">Still due</th></tr></thead>
      <tbody>
        <?php foreach ($planTotals as $plan): ?>
        <tr>
          <td><?= htmlspecialchars($plan['letter'] === '—' ? $plan['label'] : $plan['letter'] . ' — ' . $plan['label'], ENT_QUOTES) ?></td>
          <td class="pr-num"><?= number_format($plan['students']) ?></td>
          <td class="pr-num">PHP <?= number_format($plan['tuition'], 2) ?></td>
          <td class="pr-num">PHP <?= number_format($plan['due'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <td>Total</td>
          <td class="pr-num"><?= number_format(array_sum(array_column($planTotals, 'students'))) ?></td>
          <td class="pr-num">PHP <?= number_format(array_sum(array_column($planTotals, 'tuition')), 2) ?></td>
          <td class="pr-num">PHP <?= number_format(array_sum(array_column($planTotals, 'due')), 2) ?></td>
        </tr>
      </tfoot>
    </table>
  </section>
  <?php endif; ?>

  <div class="pr-foot">
    <span>South City Homes Academy &middot; Registrar's Office</span>
    <span>For internal use only</span>
  </div>
</div>

<style>
  /* ---- Screen ---- */
  .rp-period {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem;
    padding:.6rem .75rem; margin-bottom:1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem;
  }
  .rp-presets { display:flex; flex-wrap:wrap; gap:.25rem; }
  .rp-preset { padding:.4rem .8rem; border-radius:.6rem; font-size:.78rem; font-weight:500; color:#7A5C62; }
  .rp-preset:hover { background:#FFF8F0; color:var(--brand); }
  .rp-preset.is-on { background:var(--brand); color:#FFF8F0; font-weight:600; }
  .rp-custom { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; }
  .rp-date {
    display:flex; align-items:center; gap:.45rem; padding:.2rem .3rem .2rem .65rem;
    border:1px solid #E8D5B7; border-radius:.6rem; background:#FFF8F0;
  }
  .rp-date span { font-size:.68rem; font-weight:600; text-transform:uppercase; letter-spacing:.04em; color:#9B7A82; }
  .rp-date input { border:0; background:transparent; font-size:.8rem; color:var(--ink); padding:.25rem .2rem; outline:none; }
  .rp-date:focus-within { border-color:var(--brand); }
  .rp-dash { color:#9B7A82; }
  .rp-apply { padding:.45rem 1rem; font-size:.8rem; }

  .rp-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.75rem; margin-bottom:1rem; }
  .rp-kpi { padding:1rem 1.1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; }
  .rp-kpi-label { font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em; color:#9B7A82; }
  .rp-kpi-value { margin-top:.35rem; font-size:1.75rem; line-height:1.1; font-weight:700; color:var(--ink); }
  .rp-kpi-unit { font-size:.85rem; font-weight:600; color:#065F46; margin-left:.2rem; }
  .rp-kpi-note { margin-top:.45rem; font-size:.74rem; color:#7A5C62; }
  .rp-meter { margin-top:.5rem; height:.3rem; border-radius:999px; background:#F5EADB; overflow:hidden; }
  .rp-meter span { display:block; height:100%; background:#10B981; border-radius:999px; }
  .rp-change { font-size:.62rem; margin-right:.15rem; color:#9B7A82; }
  .rp-change.is-up { color:#065F46; }
  .rp-change.is-down { color:#B91C1C; }
  .rp-flag { display:inline-block; padding:.05rem .45rem; border-radius:999px; background:#FEE2E2; color:#B91C1C; font-size:.7rem; font-weight:600; }

  .rp-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:1rem; }
  .rp-span-2 { grid-column:span 2; }
  .rp-span-3 { grid-column:1 / -1; }
  .rp-card { background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; overflow:hidden; display:flex; flex-direction:column; }
  .rp-card-head { display:flex; align-items:flex-start; justify-content:space-between; gap:1rem; padding:1rem 1.25rem .85rem; border-bottom:1px solid #F0E2CF; }
  .rp-card-head h2 { font-size:.92rem; font-weight:700; color:var(--ink); }
  .rp-card-head p { font-size:.74rem; color:#9B7A82; margin-top:.15rem; }
  .rp-link { font-size:.76rem; font-weight:600; color:var(--brand); white-space:nowrap; }
  .rp-link:hover { text-decoration:underline; }
  .rp-empty { padding:2.5rem 1rem; text-align:center; font-size:.85rem; color:#9B7A82; }

  .rp-table { width:100%; border-collapse:collapse; }
  .rp-table th {
    padding:.55rem 1.25rem; text-align:left; font-size:.66rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em;
    color:#9B7A82; background:#FFF8F0; border-bottom:1px solid #F0E2CF; white-space:nowrap;
  }
  .rp-table td { padding:.6rem 1.25rem; font-size:.82rem; color:#7A5C62; border-bottom:1px solid #F7EEE2; }
  .rp-table tbody tr:last-child td { border-bottom:0; }
  .rp-table tbody tr:hover td { background:#FFFCF8; }
  .rp-table tfoot td { font-weight:700; color:var(--ink); background:#FFF8F0; border-top:1px solid #E8D5B7; border-bottom:0; }
  .rp-table tr.is-empty td { color:#C4AFA3; }
  .rp-num { text-align:right !important; font-variant-numeric:tabular-nums; width:6rem; }
  .rp-strong { color:var(--ink) !important; font-weight:500; }
  .rp-ref { font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:.76rem !important; color:var(--brand) !important; white-space:nowrap; }
  .rp-status { display:inline-flex; align-items:center; gap:.5rem; color:var(--ink); }
  .rp-status i { width:.5rem; height:.5rem; border-radius:999px; flex-shrink:0; }
  .rp-share-col { width:40%; }
  .rp-share-col.is-narrow { width:24%; }
  .rp-share { display:flex; align-items:center; gap:.65rem; }
  .rp-share em { font-style:normal; font-size:.76rem; font-weight:600; color:var(--ink); min-width:2.6rem; text-align:right; font-variant-numeric:tabular-nums; }
  .rp-bar { flex:1; height:.4rem; border-radius:999px; background:#F5EADB; overflow:hidden; }
  .rp-bar.is-blank { background:transparent; }
  .rp-bar span { display:block; height:100%; border-radius:999px; background:var(--brand); }

  .rp-list { list-style:none; margin:0; padding:.35rem 0; flex:1; }
  .rp-list li { display:flex; align-items:center; gap:.75rem; padding:.7rem 1.25rem; }
  .rp-list li + li { border-top:1px solid #F7EEE2; }
  .rp-list-icon { width:2rem; height:2rem; border-radius:.6rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
  .rp-list-text { flex:1; min-width:0; display:flex; flex-direction:column; }
  .rp-list-text strong { font-size:.82rem; font-weight:600; color:var(--ink); }
  .rp-list-text small { font-size:.7rem; color:#9B7A82; }
  .rp-list-value { font-size:1.15rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }
  .rp-list-value.is-alert { color:#B91C1C; }

  .rp-facts { margin:0; padding:.35rem 0; }
  .rp-facts div { display:flex; justify-content:space-between; align-items:center; padding:.55rem 1.25rem; }
  .rp-facts div + div { border-top:1px solid #F7EEE2; }
  .rp-facts dt { font-size:.8rem; color:#7A5C62; }
  .rp-facts dd { margin:0; font-size:.95rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }
  .rp-balance { margin:.25rem 1.25rem 1.1rem; padding:.85rem 1rem; border-radius:.8rem; background:#FFF8F0; border:1px solid #F0E2CF; }
  .rp-balance-label { font-size:.7rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em; color:#9B7A82; }
  .rp-balance-label span { text-transform:none; letter-spacing:0; font-weight:400; }
  .rp-balance-value { margin-top:.2rem; font-size:1.25rem; font-weight:700; color:var(--brand); }
  .rp-balance-note { margin-top:.15rem; font-size:.72rem; color:#7A5C62; }
  /* Plan totals sit under the balance callout, in the file's own A–D order. */
  .rp-plans { margin-bottom:.35rem; }
  .rp-plans th, .rp-plans td { padding-top:.32rem; padding-bottom:.32rem; }
  .rp-plans td small { display:block; font-size:.66rem; font-weight:500; color:#9B7A82; }
  .rp-owed { color:#B91C1C; font-weight:700; }

  @media (max-width:1100px) {
    .rp-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .rp-grid { grid-template-columns:1fr; }
    .rp-span-2, .rp-span-3 { grid-column:auto; }
  }

  /* ---- Print ---- */
  .print-report { display:none; }
  @media print {
    @page { size:A4 portrait; margin:14mm 12mm; }
    aside, header, .report-screen, #toast-container { display:none !important; }
    body, main { background:#FFFFFF !important; padding:0 !important; margin:0 !important; overflow:visible !important; height:auto !important; }
    .print-report { display:block; color:#1F1A1C; font-family:Arial, Helvetica, sans-serif; font-size:10px; line-height:1.4; }
    .pr-head { display:flex; justify-content:space-between; align-items:flex-end; gap:16px; padding-bottom:10px; margin-bottom:14px; border-bottom:2px solid var(--brand); }
    .pr-school { margin:0; font-size:9px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
    .pr-head h1 { margin:2px 0 3px; font-size:18px; color:var(--ink); }
    .pr-sub { margin:0; font-size:10px; color:#555; }
    .pr-meta { text-align:right; font-size:8.5px; color:#666; }
    .pr-meta p { margin:0; }
    .print-report section { margin-bottom:14px; page-break-inside:avoid; }
    .print-report h2 { margin:0 0 6px; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--brand); }
    .print-report table { width:100%; border-collapse:collapse; }
    .print-report th { padding:5px 7px; text-align:left; font-size:8.5px; text-transform:uppercase; letter-spacing:.04em; color:var(--ink); background:#F5EADB; border-bottom:1px solid #C9B39A; }
    .print-report td { padding:5px 7px; border-bottom:1px solid #E6DCD0; }
    .print-report tfoot td { font-weight:700; border-top:1.5px solid var(--ink); border-bottom:0; }
    .pr-num { text-align:right !important; }
    .pr-kpis td { width:25%; padding:8px 10px; border:1px solid #E6DCD0; vertical-align:top; }
    .pr-kpis span { display:block; font-size:8px; text-transform:uppercase; letter-spacing:.05em; color:#777; }
    .pr-kpis strong { display:block; margin:2px 0; font-size:15px; color:var(--ink); }
    .pr-kpis small { font-size:8px; color:#666; }
    .pr-two { display:flex; gap:14px; }
    .pr-two table { flex:1; }
    .pr-foot { display:flex; justify-content:space-between; margin-top:18px; padding-top:6px; border-top:1px solid #C9B39A; font-size:8px; color:#777; }
  }
</style>

<?php include '../includes/layout_end.php'; ?>
