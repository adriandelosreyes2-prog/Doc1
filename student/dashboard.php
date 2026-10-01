<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$pageTitle = 'Dashboard';
$today = date('F j, Y');

// Initialize variables
$announcements = [];
$user = $user ?? null;

try {
    $db = getDBConnection();
    if (isset($user)) {
        addLog($db, $user['name'], $user['role'], 'Viewed Dashboard', 'user', 'Student Dashboard Access');
    }

    // Live posts meant for students ("Student" is the audience name older
    // posts were saved with), pinned first.
    $announcements = $db->query(
        "SELECT id, title, body, pinned, author, created_at, expires_at
         FROM announcements
         WHERE deleted_at IS NULL
           AND (expires_at IS NULL OR expires_at > NOW())
           AND target IN ('All Students', 'Everyone', 'Student')
         ORDER BY pinned DESC, created_at DESC
         LIMIT 6"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $announcements = [];
}
include '../includes/layout.php';
?>

<div class="w-full">
  <!-- Welcome and primary actions -->
  <div class="rounded-3xl p-8 sm:p-12 mb-10 text-white overflow-hidden relative" data-onboarding="welcome"
       style="background:linear-gradient(135deg,var(--brand) 0%,var(--brand-dark) 100%)">
    <div class="relative z-10">
      <div class="max-w-2xl">
        <h1 class="text-4xl sm:text-5xl font-bold mb-4 leading-tight" data-onboarding="welcome">Welcome back, <?= htmlspecialchars(isset($user) && $user ? explode(' ', $user['name'])[0] : 'Student') ?>!</h1>
        <p class="text-lg opacity-90 mb-2">Your school documents, requests, and updates in one place.</p>
        <p class="text-sm opacity-75 mb-8"><?= htmlspecialchars($today) ?><?= isset($user) && $user && !empty($user['academic_year']) ? ' · ' . htmlspecialchars($user['academic_year']) : '' ?><?= isset($user) && $user && !empty($user['studentId']) ? ' · LRN: ' . htmlspecialchars($user['studentId']) : '' ?></p>
        <div class="flex flex-col sm:flex-row gap-3">
          <a href="request.php" class="inline-flex items-center justify-center gap-2 px-6 py-3 rounded-xl font-semibold transition-all hover:scale-105" data-onboarding="request"
             style="background:#FFF8F0;color:var(--brand)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
            Request Document Now
          </a>
          <a href="tracker.php" class="inline-flex items-center justify-center gap-2 px-6 py-3 rounded-xl font-semibold transition-all border" data-onboarding="tracker"
             style="border-color:rgba(255,248,240,.3);color:#FFF8F0;background:rgba(255,248,240,.1)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/></svg>
            Track Status
          </a>
        </div>
      </div>
    </div>
  </div>

  <!-- Stats Section -->
  <div class="mb-10">
    <h2 class="text-2xl font-bold mb-6" style="color:var(--ink)">Your Request Overview</h2>
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4" data-onboarding="overview">
      <?php
      $stats = [
        ['label'=>'Total Requests','value'=>'0','bg'=>'#FFE4E6','color'=>'var(--brand)','icon'=>'<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>'],
        ['label'=>'Processing',    'value'=>'0','bg'=>'#DBEAFE','color'=>'#1E40AF','icon'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'],
        ['label'=>'Ready for Release','value'=>'0','bg'=>'#D1FAE5','color'=>'#065F46','icon'=>'<path d="m5 12 4 4L19 6"/><circle cx="12" cy="12" r="9"/>'],
        ['label'=>'Pending',       'value'=>'0','bg'=>'#FEF3C7','color'=>'#92400E','icon'=>'<path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/>'],
      ];

      try {
        $db = getDBConnection();
        if (isset($user)) {
          $stmt = $db->prepare("SELECT status, COUNT(*) as count FROM document_requests WHERE studentId = ? AND deleted_at IS NULL GROUP BY status");
          $stmt->execute([$user['studentId'] ?? '']);
          $statusCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

          $stats[0]['value'] = array_sum($statusCounts);
          $stats[1]['value'] = $statusCounts['Processing'] ?? 0;
          $stats[2]['value'] = $statusCounts['Ready for Release'] ?? 0;
          $stats[3]['value'] = $statusCounts['Pending'] ?? 0;
        }
      } catch (Exception $e) {}

      foreach ($stats as $s):
      ?>
      <div class="rounded-2xl p-6 bg-white border transition-all hover:shadow-lg hover:-translate-y-1" style="border-color:#E8D5B7">
        <div class="w-10 h-10 rounded-xl flex items-center justify-center mb-4" style="background:<?= $s['bg'] ?>;color:<?= $s['color'] ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $s['icon'] ?></svg></div>
        <p class="text-3xl font-bold mb-2" style="color:var(--ink)"><?= $s['value'] ?></p>
        <p class="text-sm" style="color:#9B7A82"><?= $s['label'] ?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Quick Actions -->
  <div class="mb-10">
    <h2 class="text-2xl font-bold mb-6" style="color:var(--ink)">Quick Actions</h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4" data-onboarding="shortcuts">
      <?php
      $links = [
        ['label'=>'Request Document',  'desc'=>'Start a new request',    'href'=>'request.php','color'=>'#FFE4E6','icon'=>'<path d="M12 5v14M5 12h14"/>'],
        ['label'=>'Generate Form',     'desc'=>'Download forms',         'href'=>'generate.php','color'=>'#DBEAFE','icon'=>'<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>'],
        ['label'=>'Track Status',      'desc'=>'View your requests',     'href'=>'tracker.php','color'=>'#D1FAE5','icon'=>'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>'],
        ['label'=>'Confirmation Slip', 'desc'=>'Download slips',         'href'=>'confirmation.php','color'=>'#FEF3C7','icon'=>'<path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>'],
      ];
      foreach ($links as $l):
      ?>
      <a href="<?= $l['href'] ?>" class="group p-5 rounded-2xl bg-white border transition-all hover:shadow-md hover:-translate-y-0.5"
         style="border-color:#E8D5B7">
        <div class="w-10 h-10 rounded-lg flex items-center justify-center mb-3" style="background:<?= $l['color'] ?>;color:var(--brand)"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $l['icon'] ?></svg></div>
        <p class="font-semibold mb-1 group-hover:underline" style="color:var(--ink)"><?= htmlspecialchars($l['label']) ?></p>
        <p class="text-xs" style="color:#9B7A82"><?= htmlspecialchars($l['desc']) ?></p>
      </a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Recent Requests & Announcements -->
  <div class="grid lg:grid-cols-3 gap-6">
    <!-- Recent Requests -->
    <div class="lg:col-span-2" data-onboarding="recent-requests">
      <div class="rounded-2xl border overflow-hidden bg-white" style="border-color:#E8D5B7">
        <div class="flex items-center justify-between p-6 border-b" style="border-color:#E8D5B7;background:#FFF8F0">
          <h2 class="font-semibold text-lg" style="color:var(--ink)">Recent Requests</h2>
          <a href="tracker.php" class="text-sm font-medium hover:underline" style="color:var(--brand)">View all →</a>
        </div>
        <div>
          <?php
          $recent = [];
          try {
            $db = getDBConnection();
            if (isset($user)) {
              $stmt = $db->prepare("SELECT * FROM document_requests WHERE studentId = ? AND deleted_at IS NULL ORDER BY date DESC LIMIT 5");
              $stmt->execute([$user['studentId'] ?? '']);
              $recent = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
          } catch (Exception $e) {}

          if (empty($recent)):
          ?>
          <div class="text-center py-12 px-4">
            <div class="w-12 h-12 rounded-lg flex items-center justify-center mx-auto mb-3" style="background:#F5E6CC;color:var(--brand)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg></div>
            <p class="font-semibold mb-1" style="color:var(--ink)">No requests yet</p>
            <p class="text-sm mb-4" style="color:#9B7A82">Start by submitting your first document request</p>
            <a href="request.php" class="inline-block px-4 py-2 rounded-lg font-semibold transition-all hover:scale-105"
               style="background:var(--brand);color:#FFF8F0">Submit Request</a>
          </div>
          <?php else: foreach ($recent as $req): ?>
          <div class="px-6 py-4 border-b last:border-0 flex items-center justify-between hover:bg-gray-50 transition-colors" style="border-color:#F5E6CC">
            <div class="flex-1">
              <p class="font-semibold" style="color:var(--ink)"><?= htmlspecialchars($req['type']) ?></p>
              <p class="text-xs mt-1" style="color:#9B7A82"><?= htmlspecialchars($req['id']) ?> • <?= htmlspecialchars(date('M d', strtotime($req['date']))) ?></p>
            </div>
            <?= statusBadge($req['status']) ?>
          </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    </div>

    <!-- Announcements -->
    <section id="announcements" class="sd-ann-panel rounded-2xl border overflow-hidden bg-white flex flex-col" style="border-color:#E8D5B7" data-onboarding="announcements">
      <div class="flex items-center justify-between gap-3 p-6 border-b" style="border-color:#E8D5B7;background:#FFF8F0">
        <h2 class="font-semibold text-lg" style="color:var(--ink)">Announcements</h2>
        <?php if ($announcements): ?>
        <span class="sd-ann-count"><?= count($announcements) ?></span>
        <?php endif; ?>
      </div>
      <div class="sd-ann-list">
        <?php if (empty($announcements)): ?>
        <div class="text-center py-10 px-4">
          <div class="w-12 h-12 rounded-xl flex items-center justify-center mx-auto mb-3" style="background:#F5E6CC;color:var(--brand)">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
          </div>
          <p class="font-semibold mb-1" style="color:var(--ink)">No announcements right now</p>
          <p class="text-sm" style="color:#9B7A82">News from the Registrar's Office will show up here.</p>
        </div>
        <?php else: foreach ($announcements as $a):
          $postedTs  = strtotime($a['created_at']);
          $expiresTs = !empty($a['expires_at']) ? strtotime($a['expires_at']) : null;
          $isNew     = $postedTs >= strtotime('-3 days');
        ?>
        <article class="sd-ann<?= (int) $a['pinned'] === 1 ? ' is-pinned' : '' ?>" id="announcement-<?= (int) $a['id'] ?>">
          <div class="sd-ann-tags">
            <?php if ((int) $a['pinned'] === 1): ?><span class="sd-tag sd-tag-pin">Pinned</span><?php endif; ?>
            <?php if ($isNew): ?><span class="sd-tag sd-tag-new">New</span><?php endif; ?>
            <span class="sd-ann-date" title="<?= date('F j, Y g:i A', $postedTs) ?>"><?= date('M j, Y', $postedTs) ?></span>
          </div>
          <h3 class="sd-ann-title"><?= htmlspecialchars($a['title']) ?></h3>
          <p class="sd-ann-body"><?= nl2br(htmlspecialchars($a['body'])) ?></p>
          <button type="button" class="sd-ann-more" hidden>Read more</button>
          <p class="sd-ann-meta">
            <?= htmlspecialchars($a['author']) ?>
            <?php if ($expiresTs): ?> &middot; Until <?= date('M j, g:i A', $expiresTs) ?><?php endif; ?>
          </p>
        </article>
        <?php endforeach; endif; ?>
      </div>
    </section>
  </div>

</div>

<style>
  .sd-ann-panel { scroll-margin-top:1.5rem; transition:box-shadow .3s; }
  .sd-ann-panel.is-focus { box-shadow:0 0 0 3px rgba(128,0,32,.25); }
  .sd-ann-count { min-width:1.6rem; padding:.1rem .5rem; border-radius:999px; background:var(--brand); color:#FFF8F0; font-size:.75rem; font-weight:600; text-align:center; }
  .sd-ann-list { padding:1rem; display:flex; flex-direction:column; gap:.75rem; max-height:28rem; overflow-y:auto; }
  .sd-ann { padding:.85rem 1rem; border:1px solid #F0E2CF; border-radius:.9rem; background:#FFFFFF; }
  .sd-ann.is-pinned { background:#FFF8F0; border-color:#E8C9A9; box-shadow:inset 3px 0 0 var(--brand); }
  .sd-ann-tags { display:flex; align-items:center; gap:.35rem; margin-bottom:.35rem; }
  .sd-tag { padding:.05rem .45rem; border-radius:999px; font-size:.65rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; }
  .sd-tag-pin { background:var(--brand); color:#FFF8F0; }
  .sd-tag-new { background:#D1FAE5; color:#065F46; }
  .sd-ann-date { margin-left:auto; font-size:.72rem; color:#9B7A82; white-space:nowrap; }
  .sd-ann-title { font-size:.92rem; font-weight:700; line-height:1.35; color:var(--ink); word-break:break-word; }
  .sd-ann-body { margin-top:.25rem; font-size:.82rem; line-height:1.55; color:#5A4044; word-break:break-word; }
  .sd-ann-body.is-clamped { display:-webkit-box; -webkit-line-clamp:4; line-clamp:4; -webkit-box-orient:vertical; overflow:hidden; }
  .sd-ann-more { margin-top:.2rem; font-size:.75rem; font-weight:600; color:var(--brand); }
  .sd-ann-more:hover { text-decoration:underline; }
  .sd-ann-meta { margin-top:.5rem; font-size:.72rem; color:#9B7A82; }
</style>

<script>
(function () {
  // Long messages fold to four lines with a toggle.
  document.querySelectorAll('.sd-ann-body').forEach(body => {
    body.classList.add('is-clamped');
    const more = body.nextElementSibling;
    if (body.scrollHeight > body.clientHeight + 2) {
      more.hidden = false;
      more.addEventListener('click', () => {
        const clamped = body.classList.toggle('is-clamped');
        more.textContent = clamped ? 'Read more' : 'Show less';
      });
    } else {
      body.classList.remove('is-clamped');
    }
  });

  // Arriving from a notification: bring the panel into view and mark it.
  if (location.hash === '#announcements') {
    const panel = document.getElementById('announcements');
    if (panel) {
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      panel.classList.add('is-focus');
      setTimeout(() => panel.classList.remove('is-focus'), 2000);
    }
  }
})();
</script>

<?php include '../includes/layout_end.php'; ?>
