<?php
/**
 * Dashboard shared by the Registrar (admin) and the Accountant (superadmin).
 *
 * The including page authenticates, logs the visit and sets $dashRole. The
 * top of the page is the work each role has waiting; the rest is context.
 */

$dashRole = ($dashRole ?? 'admin') === 'superadmin' ? 'superadmin' : 'admin';
$db = $db ?? getDBConnection();
ensureHelpTables($db);
ensureCertificateTables($db);

/** Run one query; if an optional table is missing, fall back instead of failing the page. */
$safe = static function (callable $query, $fallback) {
    try {
        return $query();
    } catch (Throwable $e) {
        error_log('Dashboard query: ' . $e->getMessage());
        return $fallback;
    }
};

/** "5m ago", "3h ago", "2d ago", then a short date. */
function dashAgo(?string $datetime): string {
    $ts = $datetime ? strtotime($datetime) : false;
    if ($ts === false) return '';
    $diff = max(0, time() - $ts);
    if ($diff < 60)        return 'Just now';
    if ($diff < 3600)      return floor($diff / 60) . 'm ago';
    if ($diff < 86400)     return floor($diff / 3600) . 'h ago';
    if ($diff < 7 * 86400) return floor($diff / 86400) . 'd ago';
    return date('M j', $ts) . (date('Y', $ts) !== date('Y') ? ', ' . date('Y', $ts) : '');
}

// ── Figures ───────────────────────────────────────────────
$workflow = ['Pending', 'Sent to Accountant', 'Cleared to Registrar', 'Processing', 'Ready for Release', 'Claimed'];
$sideStatuses = ['On Hold', 'Invalid'];
$openSql = "'Pending','Sent to Accountant','Cleared to Registrar','Processing','On Hold'";
$typeJoin = "LEFT JOIN document_types dt ON CONVERT(dt.name USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.type USING utf8mb4) COLLATE utf8mb4_unicode_ci";
$dueExpr = "DATE_ADD(DATE(dr.date), INTERVAL COALESCE(dt.processing_days, 0) DAY)";
$balanceJoin = "CONVERT(sb.studentId USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.studentId USING utf8mb4) COLLATE utf8mb4_unicode_ci";

$counts = array_fill_keys(array_merge($workflow, $sideStatuses), 0);
foreach ($safe(fn() => $db->query("SELECT status, COUNT(*) FROM document_requests WHERE deleted_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR), []) as $status => $n) {
    if (isset($counts[$status])) $counts[$status] = (int) $n;
}
$openCount = $counts['Pending'] + $counts['Sent to Accountant'] + $counts['Cleared to Registrar'] + $counts['Processing'] + $counts['On Hold'];

$pulse = $safe(fn() => $db->query(
    "SELECT SUM(DATE(date) = CURDATE()) AS today,
            SUM(date >= CURDATE() - INTERVAL 6 DAY) AS week,
            SUM(date >= CURDATE() - INTERVAL 29 DAY) AS last30,
            SUM(date >= CURDATE() - INTERVAL 59 DAY AND date < CURDATE() - INTERVAL 29 DAY) AS prev30
     FROM document_requests WHERE deleted_at IS NULL"
)->fetch(PDO::FETCH_ASSOC), []) ?: [];

$due = $safe(fn() => $db->query(
    "SELECT SUM($dueExpr < CURDATE()) AS overdue,
            SUM($dueExpr BETWEEN CURDATE() AND CURDATE() + INTERVAL 3 DAY) AS soon
     FROM document_requests dr $typeJoin
     WHERE dr.deleted_at IS NULL AND dr.status IN ($openSql)"
)->fetch(PDO::FETCH_ASSOC), []) ?: [];

$help = $safe(fn() => $db->query("SELECT COUNT(*) AS waiting, MIN(created_at) AS oldest FROM help_requests WHERE status = 'pending'")->fetch(PDO::FETCH_ASSOC), []) ?: [];

$certs = $safe(fn() => $db->query(
    "SELECT
       (SELECT COUNT(*) FROM document_requests dr
          LEFT JOIN generated_certificates gc ON CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci
          WHERE dr.deleted_at IS NULL AND dr.status = 'Processing' AND gc.id IS NULL
            AND (LOWER(dr.type) LIKE '%good moral%' OR LOWER(dr.type) LIKE '%completion%' OR LOWER(dr.type) LIKE '%graduation%')) AS to_prepare,
       (SELECT COUNT(*) FROM generated_certificates gc
          JOIN document_requests dr ON CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci
          WHERE gc.completed_at IS NULL AND dr.deleted_at IS NULL) AS to_finish"
)->fetch(PDO::FETCH_ASSOC), []) ?: [];

$balances = $safe(fn() => $db->query(
    "SELECT COUNT(*) AS students, SUM(remaining_balance > 0) AS owing,
            COALESCE(SUM(CASE WHEN remaining_balance > 0 THEN remaining_balance END), 0) AS outstanding
     FROM student_balances"
)->fetch(PDO::FETCH_ASSOC), []) ?: [];
$lastImport = $safe(fn() => $db->query("SELECT MAX(uploaded_at) FROM balance_imports")->fetchColumn(), null);
$clearWithBalance = (int) $safe(fn() => $db->query(
    "SELECT COUNT(*) FROM document_requests dr JOIN student_balances sb ON $balanceJoin
     WHERE dr.deleted_at IS NULL AND dr.status = 'Sent to Accountant' AND sb.remaining_balance > 0"
)->fetchColumn(), 0);

// Requests per day for the last 30 days, with empty days filled in.
$trendRows = $safe(fn() => $db->query(
    "SELECT DATE(date) AS d, COUNT(*) AS c FROM document_requests
     WHERE deleted_at IS NULL AND date >= CURDATE() - INTERVAL 29 DAY GROUP BY DATE(date)"
)->fetchAll(PDO::FETCH_KEY_PAIR), []);
$trend = [];
for ($i = 29; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $trend[] = ['date' => $day, 'count' => (int) ($trendRows[$day] ?? 0)];
}
$trendPeak = max(array_column($trend, 'count'));
$trendTop = max(2, $trendPeak % 2 === 0 ? $trendPeak : $trendPeak + 1);
$busiest = $trendPeak > 0 ? $trend[array_search($trendPeak, array_column($trend, 'count'), true)] : null;

// Documents requested, largest first; beyond five the rest fold into "Other".
// Each row also carries how many of that document the students already claimed,
// so the card answers "how many of these did we finish?" at a glance.
$typeRows = $safe(fn() => $db->query(
    "SELECT type, COUNT(*) AS c, SUM(status = 'Claimed') AS done
     FROM document_requests WHERE deleted_at IS NULL GROUP BY type ORDER BY c DESC, type"
)->fetchAll(PDO::FETCH_ASSOC), []);
$typeTotal = array_sum(array_map(fn($r) => (int) $r['c'], $typeRows));
$typeDone = array_sum(array_map(fn($r) => (int) $r['done'], $typeRows));
$types = array_slice($typeRows, 0, 5);
if (count($typeRows) > 5) {
    $rest = array_slice($typeRows, 5);
    $types[] = [
        'type' => 'Other',
        'c'    => array_sum(array_map(fn($r) => (int) $r['c'], $rest)),
        'done' => array_sum(array_map(fn($r) => (int) $r['done'], $rest)),
    ];
}
$typePeak = max(1, ...array_map(fn($r) => (int) $r['c'], $types ?: [['c' => 1]]));

// The list each role works from.
if ($dashRole === 'admin') {
    $queue = $safe(fn() => $db->query(
        "SELECT dr.id, dr.student, dr.type, dr.date, dr.status, $dueExpr AS due_date,
                (dr.status IN ($openSql) AND $dueExpr < CURDATE()) AS is_overdue
         FROM document_requests dr $typeJoin
         WHERE dr.deleted_at IS NULL
         ORDER BY dr.date DESC, dr.id DESC LIMIT 6"
    )->fetchAll(PDO::FETCH_ASSOC), []);
} else {
    $queue = $safe(fn() => $db->query(
        "SELECT dr.id, dr.student, dr.type, dr.date, dr.status, sb.remaining_balance
         FROM document_requests dr
         LEFT JOIN student_balances sb ON $balanceJoin
         WHERE dr.deleted_at IS NULL AND dr.status IN ('Sent to Accountant', 'On Hold')
         ORDER BY CASE WHEN dr.status = 'Sent to Accountant' THEN 0 ELSE 1 END, dr.date ASC, dr.id ASC LIMIT 6"
    )->fetchAll(PDO::FETCH_ASSOC), []);
}

$activity = $safe(fn() => $db->query(
    "SELECT user, role, action, details, created_at FROM logs
     WHERE action NOT LIKE 'Viewed%' AND action NOT IN ('Login', 'Logout', 'Marked Notification as Read')
     ORDER BY id DESC LIMIT 5"
)->fetchAll(PDO::FETCH_ASSOC), []);

// ── Work waiting, per role ────────────────────────────────
$overdue = (int) ($due['overdue'] ?? 0);
$dueSoon = (int) ($due['soon'] ?? 0);
$helpWaiting = (int) ($help['waiting'] ?? 0);
$toPrepare = (int) ($certs['to_prepare'] ?? 0);
$toFinish = (int) ($certs['to_finish'] ?? 0);
$owing = (int) ($balances['owing'] ?? 0);
$studentsOnFile = (int) ($balances['students'] ?? 0);
$filedToday = (int) ($pulse['today'] ?? 0);

// Headline figures. None of them repeat the status breakdown further down.
$weekCount = (int) ($pulse['week'] ?? 0);
$helpNote = $helpWaiting > 0 ? 'Oldest sent ' . dashAgo($help['oldest'] ?? null) : 'All questions answered';
if ($dashRole === 'admin') {
    $kpis = [
        ['label' => 'Open requests', 'value' => number_format($openCount),
         'note' => $filedToday . ' filed today · ' . $weekCount . ' this week'],
        ['label' => 'Overdue', 'value' => number_format($overdue), 'alert' => $overdue > 0,
         'note' => $dueSoon > 0 ? $dueSoon . ' more due within 3 days' : 'None due within 3 days'],
        ['label' => 'Certificates to finish', 'value' => number_format($toPrepare + $toFinish),
         'note' => $toPrepare . ' to prepare · ' . $toFinish . ' to mark complete'],
        ['label' => 'Help questions waiting', 'value' => number_format($helpWaiting), 'note' => $helpNote],
    ];
} else {
    $kpis = [
        ['label' => 'Outstanding balances', 'value' => 'PHP ' . number_format((float) ($balances['outstanding'] ?? 0)),
         'note' => $owing . ' of ' . $studentsOnFile . ' students on file owe'],
        ['label' => 'Clearances with unpaid balance', 'value' => number_format($clearWithBalance), 'alert' => $clearWithBalance > 0,
         'note' => 'Of ' . $counts['Sent to Accountant'] . ' waiting for clearance'],
        ['label' => 'Last balance upload', 'value' => $lastImport ? date('M j, Y', strtotime($lastImport)) : '—',
         'note' => $lastImport ? 'Uploaded ' . dashAgo($lastImport) : 'No balance file uploaded yet'],
        ['label' => 'Help questions waiting', 'value' => number_format($helpWaiting), 'note' => $helpNote],
    ];
}
$totalOnFile = array_sum($counts);

$roleNames = ['student' => 'Student', 'admin' => 'Registrar', 'superadmin' => 'Accountant'];
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = trim((string) ($user['first_name'] ?? '')) ?: (explode(' ', trim((string) ($user['name'] ?? '')))[0] ?? '');

$last30 = (int) ($pulse['last30'] ?? 0);
$prev30 = (int) ($pulse['prev30'] ?? 0);
if ($prev30 > 0) {
    $change = (int) round(($last30 - $prev30) / $prev30 * 100);
    $changeText = ($change > 0 ? '+' : '') . $change . '% vs the 30 days before';
} else {
    $changeText = $last30 > 0 ? 'None in the 30 days before' : 'No requests yet';
}

include __DIR__ . '/layout.php';
?>

<div class="db w-full px-6 pb-8">
  <!-- Header -->
  <div class="db-head" data-onboarding="welcome">
    <p class="db-eyebrow"><?= $roleNames[$dashRole] ?> &middot; <?= date('l, F j, Y') ?></p>
    <h1 class="db-title"><?= $greeting ?><?= $firstName !== '' ? ', ' . htmlspecialchars($firstName) : '' ?></h1>
    <p class="db-sub">An overview of document requests and the work waiting for you.</p>
  </div>

  <!-- Headline figures -->
  <section class="db-kpis" aria-label="Summary" data-onboarding="overview">
    <?php foreach ($kpis as $kpi): ?>
    <div class="db-kpi">
      <span class="db-kpi-label"><?= htmlspecialchars($kpi['label']) ?></span>
      <span class="db-kpi-value"><?= htmlspecialchars($kpi['value']) ?></span>
      <?php if (!empty($kpi['alert'])): ?>
      <span class="db-kpi-note is-alert">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?= htmlspecialchars($kpi['note']) ?>
      </span>
      <?php else: ?>
      <span class="db-kpi-note"><?= htmlspecialchars($kpi['note']) ?></span>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </section>

  <div class="db-grid">
    <!-- Requests by status -->
    <section class="db-card db-span-3" data-onboarding="workflow">
      <header class="db-card-head">
        <div>
          <h2>Requests by status</h2>
          <p><?= number_format($openCount) ?> open &middot; <?= number_format($totalOnFile) ?> on file in total</p>
        </div>
      </header>
      <div class="db-status">
        <?php if ($totalOnFile > 0): ?>
        <div class="db-status-bar" role="img" aria-label="Share of requests in each status. The counts are listed below.">
          <?php foreach (array_merge($workflow, $sideStatuses) as $status): $n = $counts[$status]; if ($n === 0) continue; ?>
          <span class="db-tip" style="flex:<?= $n ?> 1 0;background:<?= statusPalette($status)['dot'] ?>" data-tip="<?= htmlspecialchars($status . ': ' . $n . ' (' . round($n / $totalOnFile * 100) . '%)') ?>"></span>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <ul class="db-legend">
          <?php foreach (array_merge($workflow, $sideStatuses) as $status): $n = $counts[$status]; ?>
          <li class="<?= $n === 0 ? 'is-zero' : '' ?>">
            <i style="background:<?= statusPalette($status)['dot'] ?>" aria-hidden="true"></i>
            <span class="db-legend-name"><?= htmlspecialchars($status) ?></span>
            <span class="db-legend-count"><?= number_format($n) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </section>

    <!-- Requests per day -->
    <section class="db-card db-span-2 db-card-chart">
      <header class="db-card-head">
        <div>
          <h2>Requests filed per day</h2>
          <p>Last 30 days &middot; <?= $last30 ?> in total &middot; <?= htmlspecialchars($changeText) ?></p>
        </div>
        <?php if ($busiest): ?>
        <div class="db-head-stat">
          <span>Busiest day</span>
          <strong><?= date('M j', strtotime($busiest['date'])) ?> &middot; <?= $busiest['count'] ?></strong>
        </div>
        <?php endif; ?>
      </header>
      <div class="db-chart" role="img" aria-label="Bar chart of requests filed per day over the last 30 days: <?= $last30 ?> in total<?= $busiest ? ', busiest day ' . date('F j', strtotime($busiest['date'])) . ' with ' . $busiest['count'] : '' ?>. A table of the same figures follows.">
        <div class="db-chart-plot">
          <div class="db-chart-grid" aria-hidden="true">
            <span style="bottom:100%"><em><?= $trendTop ?></em></span>
            <span style="bottom:50%"><em><?= $trendTop / 2 ?></em></span>
            <span style="bottom:0"><em>0</em></span>
          </div>
          <div class="db-bars">
            <?php foreach ($trend as $point):
              $pct = $point['count'] > 0 ? max(4, round($point['count'] / $trendTop * 100, 2)) : 0;
              $tip = date('D, M j', strtotime($point['date'])) . ': ' . $point['count'] . ' request' . ($point['count'] === 1 ? '' : 's');
            ?>
            <span class="db-bar-col db-tip" data-tip="<?= htmlspecialchars($tip) ?>" aria-hidden="true">
              <span class="db-bar" style="height:<?= $pct ?>%"></span>
            </span>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="db-chart-x" aria-hidden="true">
          <?php foreach ([0, 7, 14, 21, 29] as $i): ?>
          <span style="left:<?= round(($i + .5) / 30 * 100, 3) ?>%"><?= $i === 29 ? 'Today' : date('M j', strtotime($trend[$i]['date'])) ?></span>
          <?php endforeach; ?>
        </div>
      </div>
      <table class="sr-only">
        <caption>Requests filed per day, last 30 days</caption>
        <thead><tr><th scope="col">Date</th><th scope="col">Requests</th></tr></thead>
        <tbody>
          <?php foreach ($trend as $point): ?><tr><td><?= date('F j, Y', strtotime($point['date'])) ?></td><td><?= $point['count'] ?></td></tr><?php endforeach; ?>
        </tbody>
      </table>
    </section>

    <!-- Documents requested -->
    <section class="db-card">
      <header class="db-card-head">
        <div>
          <h2>Documents requested</h2>
          <p><?= number_format($typeTotal) ?> request<?= $typeTotal === 1 ? '' : 's' ?> on file &middot; <?= number_format($typeDone) ?> claimed</p>
        </div>
      </header>
      <?php if ($types): ?>
      <ul class="db-types">
        <?php foreach ($types as $row): $n = (int) $row['c']; $done = (int) $row['done']; ?>
        <li>
          <span class="db-type-top">
            <span class="db-type-name"><?= htmlspecialchars($row['type']) ?></span>
            <span class="db-type-count"><?= $n ?> <small><?= $done ?> claimed</small></span>
          </span>
          <!-- The pale bar is everything requested; the solid part is what the students already claimed. -->
          <span class="db-type-track" title="<?= $done ?> of <?= $n ?> claimed">
            <span style="width:<?= round($n / $typePeak * 100, 2) ?>%"><i style="width:<?= $n ? round($done / $n * 100, 2) : 0 ?>%"></i></span>
          </span>
        </li>
        <?php endforeach; ?>
      </ul>
      <p class="db-type-legend">
        <span class="db-key db-key-solid"></span>Claimed
        <span class="db-key db-key-pale"></span>Not claimed yet
      </p>
      <?php else: ?>
      <p class="db-empty">No requests have been filed yet.</p>
      <?php endif; ?>
    </section>

    <!-- Work list -->
    <section class="db-card db-span-2" data-onboarding="queue">
      <header class="db-card-head">
        <div>
          <?php if ($dashRole === 'admin'): ?>
          <h2>Latest requests</h2>
          <p>The newest requests filed by students</p>
          <?php else: ?>
          <h2>Waiting for clearance</h2>
          <p>Oldest first, with each student's balance</p>
          <?php endif; ?>
        </div>
      </header>
      <?php if ($queue): ?>
      <div class="db-table-wrap">
        <table class="db-table">
          <thead>
            <tr>
              <th scope="col">Document</th>
              <th scope="col">Student</th>
              <th scope="col">Filed</th>
              <th scope="col"><?= $dashRole === 'admin' ? 'Due' : 'Balance' ?></th>
              <th scope="col">Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($queue as $req): ?>
            <tr>
              <td>
                <span class="db-cell-title"><?= htmlspecialchars($req['type']) ?></span>
                <span class="db-cell-sub"><?= htmlspecialchars($req['id']) ?></span>
              </td>
              <td class="db-cell-text"><?= htmlspecialchars($req['student']) ?></td>
              <td class="db-cell-text db-nowrap"><?= date('M j', strtotime($req['date'])) ?></td>
              <td class="db-nowrap">
                <?php if ($dashRole === 'admin'): ?>
                  <?php if (in_array($req['status'], ['Pending', 'Sent to Accountant', 'Cleared to Registrar', 'Processing', 'On Hold'], true)): ?>
                    <?php if ($req['is_overdue']): ?>
                    <span class="db-late"><?= date('M j', strtotime($req['due_date'])) ?> &middot; overdue</span>
                    <?php else: ?>
                    <span class="db-cell-text"><?= $req['due_date'] === date('Y-m-d') ? 'Today' : date('M j', strtotime($req['due_date'])) ?></span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="db-muted">&mdash;</span>
                  <?php endif; ?>
                <?php else: ?>
                  <?php if ($req['remaining_balance'] === null): ?>
                  <span class="db-muted">Not on file</span>
                  <?php elseif ((float) $req['remaining_balance'] > 0): ?>
                  <span class="db-late">PHP <?= number_format((float) $req['remaining_balance']) ?></span>
                  <?php else: ?>
                  <span class="db-ok">Paid</span>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
              <td class="db-nowrap"><?= statusBadge($req['status']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <p class="db-empty"><?= $dashRole === 'admin' ? 'No requests have been filed yet.' : 'No requests are waiting for clearance.' ?></p>
      <?php endif; ?>
    </section>

    <!-- Recent activity -->
    <section class="db-card">
      <header class="db-card-head">
        <div>
          <h2>Recent activity</h2>
          <p>Latest actions by students and staff</p>
        </div>
      </header>
      <?php if ($activity): ?>
      <ol class="db-feed">
        <?php foreach ($activity as $entry):
          $who = trim((string) $entry['user']) ?: 'Someone';
          $roleLabel = $roleNames[$entry['role']] ?? ucfirst((string) $entry['role']);
        ?>
        <li>
          <span class="db-feed-dot role-<?= htmlspecialchars((string) $entry['role']) ?>" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($who, 0, 1))) ?></span>
          <span class="db-feed-body">
            <span class="db-feed-line"><strong><?= htmlspecialchars($who) ?></strong> <?= htmlspecialchars(mb_strtolower($entry['action'])) ?></span>
            <?php if (trim((string) $entry['details']) !== ''): ?><span class="db-feed-detail"><?= htmlspecialchars($entry['details']) ?></span><?php endif; ?>
            <span class="db-feed-meta"><?= htmlspecialchars($roleLabel) ?> &middot; <?= htmlspecialchars(dashAgo($entry['created_at'])) ?></span>
          </span>
        </li>
        <?php endforeach; ?>
      </ol>
      <?php else: ?>
      <p class="db-empty">No activity recorded yet.</p>
      <?php endif; ?>
    </section>
  </div>
</div>

<style>
  /* Keeps absolutely positioned children (the screen-reader table) inside the scrolling main area. */
  .db { position:relative; }

  /* Header */
  .db-head { margin-bottom:1.1rem; }
  .db-eyebrow { font-size:.7rem; font-weight:600; letter-spacing:.06em; text-transform:uppercase; color:#9B7A82; }
  .db-title { margin-top:.2rem; font-size:1.45rem; font-weight:700; line-height:1.2; color:var(--ink); }
  .db-sub { margin-top:.15rem; font-size:.875rem; color:#7A5C62; }

  /* Headline figures: one band, divided cells */
  .db-kpis { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); margin-bottom:1rem; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; }
  .db-kpi { display:flex; flex-direction:column; min-width:0; padding:1rem 1.25rem 1.05rem; }
  .db-kpi + .db-kpi { border-left:1px solid #F0E2CF; }
  .db-kpi-label { font-size:.7rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; }
  .db-kpi-value { margin-top:.4rem; font-size:1.65rem; font-weight:700; line-height:1.1; color:var(--ink); font-variant-numeric:tabular-nums; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .db-kpi-note { margin-top:.3rem; font-size:.75rem; color:#7A5C62; }
  .db-kpi-note.is-alert { display:flex; align-items:center; gap:.3rem; color:#B91C1C; font-weight:500; }
  .db-kpi-note.is-alert svg { flex-shrink:0; }

  /* Cards */
  .db-grid { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:1rem; }
  .db-span-2 { grid-column:span 2; }
  .db-span-3 { grid-column:1 / -1; }
  .db-card { display:flex; flex-direction:column; min-width:0; background:#FFFFFF; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; }
  .db-card-chart, .db-span-3 { overflow:visible; }
  .db-card-head { display:flex; align-items:flex-start; justify-content:space-between; gap:1rem; padding:.95rem 1.25rem .8rem; border-bottom:1px solid #F0E2CF; }
  .db-card-head h2 { font-size:.92rem; font-weight:700; color:var(--ink); }
  .db-card-head p { margin-top:.12rem; font-size:.74rem; color:#9B7A82; }
  .db-head-stat { display:flex; flex-direction:column; align-items:flex-end; flex-shrink:0; }
  .db-head-stat span { font-size:.66rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; }
  .db-head-stat strong { font-size:.85rem; color:var(--ink); font-variant-numeric:tabular-nums; }
  .db-empty { padding:2.5rem 1rem; text-align:center; font-size:.85rem; color:#9B7A82; }

  /* Hover tooltip shared by the status bar and the daily chart */
  .db-tip { position:relative; }
  .db-tip:hover::after {
    content:attr(data-tip); position:absolute; left:50%; bottom:calc(100% + .4rem); transform:translateX(-50%);
    padding:.3rem .55rem; border-radius:.45rem; background:var(--ink); color:#FFF8F0; font-size:.72rem; font-weight:600; white-space:nowrap; z-index:5; pointer-events:none;
  }

  /* Requests by status */
  .db-status { padding:1rem 1.25rem 1.1rem; }
  .db-status-bar { display:flex; gap:2px; height:.7rem; }
  .db-status-bar span { min-width:6px; border-radius:3px; }
  .db-status-bar span:hover { filter:brightness(.88); }
  .db-legend { list-style:none; margin:.9rem 0 0; padding:0; display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:.35rem 2.5rem; }
  .db-legend li { display:flex; align-items:center; gap:.45rem; min-width:0; padding:.2rem 0; }
  .db-legend i { width:.5rem; height:.5rem; border-radius:2px; flex-shrink:0; }
  .db-legend-name { min-width:0; font-size:.76rem; color:#7A5C62; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .db-legend-count { margin-left:auto; font-size:.85rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }
  .db-legend li.is-zero .db-legend-name, .db-legend li.is-zero .db-legend-count { color:#BFA8A0; }

  /* Requests per day: thin bars on a recessive grid, one hue, hover for the value */
  .db-chart { padding:1rem 1.25rem 1.1rem 2.6rem; }
  .db-chart-plot { position:relative; height:11rem; }
  .db-chart-grid span { position:absolute; left:0; right:0; border-top:1px solid #F3EADF; }
  .db-chart-grid span:last-child { border-top-color:#E3D2BD; }
  .db-chart-grid em { position:absolute; right:calc(100% + .5rem); top:0; transform:translateY(-50%); font-style:normal; font-size:.68rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .db-bars { position:absolute; inset:0; display:flex; align-items:flex-end; }
  .db-bar-col { flex:1 1 0; height:100%; display:flex; align-items:flex-end; padding:0 1px; cursor:default; }
  .db-bar { width:100%; background:var(--brand); border-radius:4px 4px 0 0; }
  .db-bar-col:hover .db-bar { background:var(--brand-dark); }
  .db-bar-col:hover { background:rgba(128,0,32,.05); }
  .db-chart-x { position:relative; height:1.2rem; margin-top:.4rem; }
  .db-chart-x span { position:absolute; top:0; transform:translateX(-50%); font-size:.68rem; color:#9B7A82; white-space:nowrap; }
  .db-chart-x span:last-child { transform:translateX(-80%); font-weight:600; color:#7A5C62; }

  /* Documents requested */
  .db-types { list-style:none; margin:0; padding:.7rem 1.25rem .85rem; display:flex; flex-direction:column; gap:.85rem; }
  .db-type-top { display:flex; align-items:baseline; justify-content:space-between; gap:.75rem; }
  .db-type-name { min-width:0; font-size:.82rem; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .db-type-count { flex-shrink:0; font-size:.85rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }
  .db-type-count small { font-size:.7rem; font-weight:500; color:#9B7A82; }
  .db-type-track { display:block; height:.35rem; margin-top:.35rem; border-radius:999px; background:#F5EADB; overflow:hidden; }
  .db-type-track span { display:block; height:100%; border-radius:999px; background:var(--brand-soft); }
  .db-type-track span i { display:block; height:100%; border-radius:999px; background:var(--brand); }
  .db-type-legend { display:flex; align-items:center; gap:.35rem; margin:0; padding:0 1.25rem 1.1rem; font-size:.7rem; color:#7A5C62; }
  .db-key { width:.6rem; height:.6rem; border-radius:999px; display:inline-block; }
  .db-key-solid { background:var(--brand); }
  .db-key-pale { background:var(--brand-soft); margin-left:.6rem; }

  /* Work list */
  .db-table-wrap { overflow-x:auto; }
  .db-table { width:100%; border-collapse:collapse; }
  .db-table th { padding:.6rem 1.25rem; text-align:left; font-size:.66rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; background:#FFFCF8; border-bottom:1px solid #F0E2CF; white-space:nowrap; }
  .db-table td { padding:.7rem 1.25rem; vertical-align:middle; border-bottom:1px solid #F7EEE2; }
  .db-table tbody tr:last-child td { border-bottom:0; }
  .db-cell-title { display:block; font-size:.85rem; font-weight:600; color:var(--ink); white-space:nowrap; }
  .db-cell-sub { display:block; font-size:.72rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .db-cell-text { font-size:.8rem; color:#5A4044; }
  .db-nowrap { white-space:nowrap; }
  .db-muted { font-size:.8rem; color:#BFA8A0; }
  .db-late { font-size:.8rem; font-weight:600; color:#B91C1C; }
  .db-ok { font-size:.8rem; font-weight:600; color:#065F46; }

  /* Recent activity */
  .db-feed { list-style:none; margin:0; padding:.4rem 0; }
  .db-feed li { display:flex; gap:.7rem; padding:.6rem 1.25rem; }
  .db-feed li + li { border-top:1px solid #F7EEE2; }
  .db-feed-dot { width:1.9rem; height:1.9rem; border-radius:999px; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:.68rem; font-weight:700; background:#F5E6CC; color:var(--brand); }
  .db-feed-dot.role-student { background:#DBEAFE; color:#1E40AF; }
  .db-feed-dot.role-superadmin { background:#D1FAE5; color:#065F46; }
  .db-feed-body { flex:1; min-width:0; display:flex; flex-direction:column; }
  .db-feed-line { font-size:.8rem; color:#5A4044; }
  .db-feed-line strong { color:var(--ink); font-weight:600; }
  .db-feed-detail { font-size:.74rem; color:#7A5C62; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .db-feed-meta { font-size:.68rem; color:#9B7A82; }

  @media (max-width:1100px) {
    .db-grid { grid-template-columns:1fr; }
    .db-span-2 { grid-column:auto; }
    .db-kpis { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .db-kpi:nth-child(3) { border-left:0; }
    .db-kpi:nth-child(n+3) { border-top:1px solid #F0E2CF; }
  }
  @media (max-width:640px) {
    .db-legend { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .db-kpi { padding:.85rem 1rem; }
    .db-kpi-value { font-size:1.35rem; }
  }
</style>

<?php include __DIR__ . '/layout_end.php'; ?>
