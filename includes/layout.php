<?php
// ============================================================
//  Documate — Shared Dashboard Layout (header + sidebar)
//  Usage:
//    $pageTitle = 'Dashboard';
//    include '../includes/layout.php';    // renders <html>…<main>
//    ... page content ...
//    include '../includes/layout_end.php'; // closes </main>…</html>
// ============================================================
$role      = $user['role'] ?? 'student';
$userName  = $user['name'] ?? 'User';
$userEmail = $user['email'] ?? '';
$initials  = strtoupper(implode('', array_map(fn($w) => !empty($w) ? $w[0] : '', array_slice(explode(' ', $userName), 0, 2))));

// ── Navigation definitions (ordered by frequency of use) ────
$navMap = [
    'student' => [
        ['href' => '/Doc1/student/dashboard.php',     'label' => 'Dashboard',           'icon' => 'layout-dashboard', 'group' => ''],
        ['href' => '/Doc1/student/tracker.php',        'label' => 'Tracker',             'icon' => 'map-pin',          'group' => 'My Requests'],
        ['href' => '/Doc1/student/request.php',        'label' => 'Request Document',    'icon' => 'file-plus',        'group' => 'My Requests'],
        ['href' => '/Doc1/student/confirmation.php',   'label' => 'Confirmation Slip',   'icon' => 'receipt',          'group' => 'My Requests'],
        ['href' => '/Doc1/student/generate.php',       'label' => 'Generate Form',       'icon' => 'file-check',       'group' => 'Forms'],
    ],
    'admin' => [
        // Daily request work first, then student support, occasional tasks, and setup last.
        ['href' => '/Doc1/admin/dashboard.php',        'label' => 'Dashboard',           'icon' => 'layout-dashboard', 'group' => ''],
        ['href' => '/Doc1/admin/requests.php',         'label' => 'Document Requests',   'icon' => 'folder-open',      'group' => 'Requests'],
        ['href' => '/Doc1/admin/certificates.php',     'label' => 'Certificate Generator','icon' => 'file-check',      'group' => 'Requests'],
        ['href' => '/Doc1/admin/help.php',             'label' => 'Help Center',         'icon' => 'help-circle',      'group' => 'Students'],
        ['href' => '/Doc1/admin/announcements.php',    'label' => 'Announcements',       'icon' => 'megaphone',        'group' => 'Students'],
        ['href' => '/Doc1/admin/reports.php',          'label' => 'Reports',             'icon' => 'file-text',        'group' => 'Management'],
        ['href' => '/Doc1/admin/users.php',            'label' => 'Manage Users',        'icon' => 'users',            'group' => 'Management'],
        ['href' => '/Doc1/admin/archive.php',          'label' => 'Archive',             'icon' => 'archive',          'group' => 'System'],
        ['href' => '/Doc1/admin/settings.php',         'label' => 'System Settings',     'icon' => 'settings',         'group' => 'System'],
    ],
    'superadmin' => [
        // Clearance work first, then balances and support, occasional tasks, and setup last.
        ['href' => '/Doc1/superadmin/dashboard.php',   'label' => 'Dashboard',           'icon' => 'layout-dashboard', 'group' => ''],
        ['href' => '/Doc1/superadmin/requests.php',    'label' => 'Document Requests',   'icon' => 'clipboard-list',   'group' => 'Requests'],
        ['href' => '/Doc1/superadmin/balances.php',    'label' => 'Student Balances',    'icon' => 'file-text',        'group' => 'Requests'],
        ['href' => '/Doc1/superadmin/help.php',        'label' => 'Help Center',         'icon' => 'help-circle',      'group' => 'Students'],
        ['href' => '/Doc1/superadmin/announcements.php','label'=> 'Announcements',       'icon' => 'megaphone',        'group' => 'Students'],
        ['href' => '/Doc1/superadmin/reports.php',     'label' => 'Reports',             'icon' => 'file-text',        'group' => 'Management'],
        ['href' => '/Doc1/superadmin/users.php',       'label' => 'Manage Users',        'icon' => 'users',            'group' => 'Management'],
        ['href' => '/Doc1/superadmin/logs.php',        'label' => 'Activity Logs',       'icon' => 'activity',         'group' => 'Management'],
        ['href' => '/Doc1/superadmin/archive.php',     'label' => 'Archive',             'icon' => 'archive',          'group' => 'System'],
        ['href' => '/Doc1/superadmin/settings.php',    'label' => 'System Settings',     'icon' => 'settings',         'group' => 'System'],
    ],
];

$roleLabel = ['student' => 'Student Portal', 'admin' => 'Registrar Portal', 'superadmin' => 'Accountant Portal'];
$navItems  = $navMap[$role] ?? $navMap['student'];
$currentFile = basename($_SERVER['PHP_SELF']);

// ── Icon SVG helper ───────────────────────────────────────
function navIcon(string $icon): string {
    $icons = [
        'layout-dashboard' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/></svg>',
        'file-plus'        => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><line x1="9" y1="15" x2="15" y2="15"/></svg>',
        'file-check'       => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><polyline points="9 15 11 17 15 13"/></svg>',
        'map-pin'          => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>',
        'receipt'          => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 2 3 6 3 20 6 18 9 20 12 18 15 20 18 18 21 20 21 6 18 2"/><line x1="9" y1="10" x2="15" y2="10"/><line x1="9" y1="14" x2="15" y2="14"/></svg>',
        'bell'             => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
        'help-circle'      => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 1 1 5.83 1c0 2-3 2-3 4"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        'folder-open'      => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 14 1.45-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.55 6a2 2 0 0 1-1.94 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/></svg>',
        'users'            => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'megaphone'        => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>',
        'clipboard-list'   => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><line x1="12" y1="11" x2="16" y2="11"/><line x1="12" y1="16" x2="16" y2="16"/><line x1="8" y1="11" x2="8.01" y2="11"/><line x1="8" y1="16" x2="8.01" y2="16"/></svg>',
        'activity'         => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
        'archive'          => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="5" rx="1" ry="1"/><path d="M4 8v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"/><line x1="8" y1="8" x2="8" y2="18"/><line x1="16" y1="8" x2="16" y2="18"/></svg>',
        'user-circle'      => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 20a6 6 0 0 0-12 0"/><circle cx="12" cy="10" r="4"/><circle cx="12" cy="12" r="10"/></svg>',
        'log-out'          => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>',
        'file-text'        => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',
        'menu'             => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>',
        'settings'         => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>',
        'x'                => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
    ];
    return $icons[$icon] ?? '';
}

$notifHref = '/Doc1/' . $role . '/notifications.php';
$profileHref = '/Doc1/profile.php';
$userSettingsHref = '/Doc1/settings.php';

$dbLayout = null;
try {
    $dbLayout = getDBConnection();
  ensureHelpTables($dbLayout);
    $layoutUserSettings = getUserSettings($dbLayout, (int) ($user['id'] ?? 0));
} catch (Exception $e) {
    $layoutUserSettings = defaultUserSettings();
}
$compactLayout = !empty($layoutUserSettings['compact_layout']);
$avatarPalette = ['#800020', '#9B1C36', '#1E40AF', '#065F46', '#B45309', '#6D28D9'];
$avatarColor = in_array($layoutUserSettings['avatar_color'] ?? '', $avatarPalette, true) ? $layoutUserSettings['avatar_color'] : '#800020';

// School logo and theme colour, chosen in System Settings.
try {
    $brand = getBrandSettings($dbLayout ?? getDBConnection());
} catch (Throwable $e) {
    $brand = ['theme' => 'maroon', 'color' => BRAND_DEFAULT_COLOR, 'logo' => '', 'palette' => brandPalette(BRAND_DEFAULT_COLOR)];
}
$brandLogo = brandLogoUrl($brand);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle ?? 'Documate') ?> — Documate</title>
<link rel="icon" type="image/png" href="<?= htmlspecialchars($brandLogo) ?>">
<meta name="csrf-token" content="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
<script>window.CSRF_TOKEN = <?= json_encode(generateCsrfToken()) ?>;</script>
<script src="https://cdn.tailwindcss.com"></script>
<style>html.tw-wait { background:#FFF8F0; } html.tw-wait body { visibility:hidden; }</style>
<script>
// The Tailwind CDN builds its styles in the browser after the page starts to render, so every
// page load briefly showed unstyled markup. Keep the page hidden until the styles have applied
// (the sidebar only becomes display:flex once they have), or 1.5s passes if the CDN is unreachable.
(function () {
  var root = document.documentElement;
  var started = Date.now();
  root.classList.add('tw-wait');
  function reveal() { root.classList.remove('tw-wait'); }
  function check() {
    var sidebar = document.getElementById('sidebar');
    if ((sidebar && getComputedStyle(sidebar).display === 'flex') || Date.now() - started > 1500) { reveal(); return; }
    requestAnimationFrame(check);
  }
  document.addEventListener('DOMContentLoaded', check);
  // A page restored from the back/forward cache must never come back hidden.
  window.addEventListener('pageshow', function (event) { if (event.persisted) reveal(); });
})();
</script>
<link rel="stylesheet" href="/Doc1/assets/css/style.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<link rel="stylesheet" href="/Doc1/assets/css/onboarding-tour.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/onboarding-tour.css') ?>">
<?= brandStyleTag($brand) ?>
<style>
  .sidebar-nav-link {
    transition:background-color .16s ease,color .16s ease,transform .16s ease;
  }
  .sidebar-nav-link:hover {
    background:rgba(255,248,240,.12) !important;
    color:#FFF8F0 !important;
    transform:translateX(2px);
  }
  .sidebar-nav-link:focus-visible {
    outline:2px solid #F5C6A0;
    outline-offset:2px;
  }
  .sidebar-nav-link.is-active:hover {
    background:rgba(255,248,240,.22) !important;
  }
  /* Notification panel scrollbar styling */
  /* Sidebar section headings with a divider above each group */
  .nav-group-label {
    margin: .45rem .75rem .15rem !important;
    padding-top: .5rem;
    border-top: 1px solid rgba(255,248,240,.12);
    font-size: .65rem;
    font-weight: 600;
    letter-spacing: .08em;
    text-transform: uppercase;
    color: rgba(255,248,240,.42);
  }
  #notif-list::-webkit-scrollbar {
    width: 6px;
  }
  #notif-list::-webkit-scrollbar-track {
    background: #FFF8F0;
  }
  #notif-list::-webkit-scrollbar-thumb {
    background: #D4AF8F;
    border-radius: 3px;
  }
  #notif-list::-webkit-scrollbar-thumb:hover {
    background: #B8956A;
  }
</style>
</head>
<body style="background:#FFF8F0;min-height:100vh;"<?= $compactLayout ? ' class="documate-compact"' : '' ?>>

<!-- Mobile overlay -->
<div id="sidebar-overlay" class="fixed inset-0 z-20 bg-black/50 hidden lg:hidden" onclick="toggleSidebar()"></div>

<div class="flex h-screen overflow-hidden" style="background:#FFF8F0;">

  <!-- ── Sidebar ─────────────────────────────────────────── -->
  <aside id="sidebar" class="fixed lg:static inset-y-0 left-0 z-30 flex flex-col w-64 -translate-x-full lg:translate-x-0 transition-transform duration-300"
         style="background:linear-gradient(180deg,var(--brand-dark) 0%,var(--brand-mid) 50%,var(--brand) 100%);">
    <!-- Logo -->
    <div class="flex items-center gap-3 p-5 border-b" style="border-color:rgba(255,248,240,.15)">
      <span class="brand-logo brand-logo-fit">
        <img src="<?= htmlspecialchars($brandLogo) ?>" alt="South City Homes Academy Inc.">
      </span>
      <div>
        <span class="text-xl font-bold" style="color:#FFF8F0">Docu<span style="color:#F5C6A0">mate</span></span>
        <p class="text-xs opacity-60" style="color:#FFF8F0"><?= htmlspecialchars($roleLabel[$role] ?? 'Portal') ?></p>
      </div>
      <button class="ml-auto lg:hidden" onclick="toggleSidebar()" style="color:#FFF8F0"><?= navIcon('x') ?></button>
    </div>

    <!-- Nav -->
    <nav class="flex-1 overflow-y-auto p-3 space-y-1" data-onboarding="navigation">
      <?php // Nav-prefixed names: this file is included into every page and must not overwrite page variables.
      $navLastGroup = null; foreach ($navItems as $item):
        $active = (basename($item['href']) === $currentFile);
        $navItemGroup = $item['group'] ?? '';
      ?>
      <?php if ($navItemGroup !== $navLastGroup): $navLastGroup = $navItemGroup; if ($navItemGroup !== ''): ?>
      <p class="nav-group-label"><?= htmlspecialchars($navItemGroup) ?></p>
      <?php endif; endif; ?>
      <a href="<?= htmlspecialchars($item['href']) ?>"
        class="sidebar-nav-link flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium transition-all group<?= $active ? ' is-active' : '' ?>"
         style="background:<?= $active ? 'rgba(255,248,240,.15)' : 'transparent' ?>;color:<?= $active ? '#FFF8F0' : 'rgba(255,248,240,.65)' ?>">
        <?= navIcon($item['icon']) ?>
        <span><?= htmlspecialchars($item['label']) ?></span>
        <?php if ($active): ?>
        <svg class="ml-auto opacity-60" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        <?php endif; ?>
      </a>
      <?php endforeach; ?>
    </nav>

    <!-- Profile + Logout -->
    <div class="p-3 border-t space-y-1" style="border-color:rgba(255,248,240,.15)">
      <a href="<?= htmlspecialchars($profileHref) ?>"
        class="sidebar-nav-link flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium transition-all" data-onboarding="profile"
         style="color:rgba(255,248,240,.65)">
        <?= navIcon('user-circle') ?><span>Profile</span>
      </a>
      <a href="#" onclick="openModal('global-logout-modal'); return false;"
        class="sidebar-nav-link flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium transition-all"
         style="color:rgba(255,200,200,.8)">
        <?= navIcon('log-out') ?><span>Logout</span>
      </a>
    </div>

    <!-- User info -->
    <div class="p-4 border-t" style="border-color:rgba(255,248,240,.15)">
      <div class="flex items-center gap-3">
        <div class="w-9 h-9 rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0" style="background:<?= htmlspecialchars($avatarColor) ?>;color:#FFF8F0"><?= htmlspecialchars($initials) ?></div>
        <div class="min-w-0">
          <p class="text-sm font-medium truncate" style="color:#FFF8F0"><?= htmlspecialchars($userName) ?></p>
          <p class="text-xs opacity-60 truncate" style="color:#FFF8F0"><?= htmlspecialchars($userEmail) ?></p>
        </div>
      </div>
    </div>
  </aside>

  <!-- ── Main Content ──────────────────────────────────────── -->
  <div class="flex-1 flex flex-col min-w-0 overflow-hidden">
    <!-- Top bar -->
    <header class="flex items-center gap-4 px-5 py-3 border-b" style="background:#FFF8F0;border-color:#E8D5B7">
      <button class="lg:hidden p-2 rounded-lg" style="background:#F5E6CC;color:var(--brand)" onclick="toggleSidebar()" data-onboarding="mobile-navigation" aria-label="Open navigation menu">
        <?= navIcon('menu') ?>
      </button>
      <a href="/Doc1/<?= $role ?>/dashboard.php" class="lg:hidden flex items-center gap-2" aria-label="DocuMate dashboard">
        <span class="brand-logo brand-logo-sm">
          <img src="<?= htmlspecialchars($brandLogo) ?>" alt="">
        </span>
        <span class="text-lg font-bold" style="color:var(--brand)">Docu<span style="color:#B45309">mate</span></span>
      </a>
      <div class="flex-1"></div>
      <div class="flex items-center gap-3">
        <button type="button" onclick="openModal('global-help-modal'); fetchNotifications();" class="relative p-2 rounded-lg hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand)" aria-label="Open help" title="Help" data-onboarding="help">
          <?= navIcon('help-circle') ?>
          <span class="help-badge absolute -top-0.5 -right-0.5 w-2.5 h-2.5 rounded-full" style="background:var(--brand);display:none"></span>
        </button>
        <div class="relative">
          <button onclick="toggleNotificationPanel()" class="relative p-2 rounded-lg hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand)">
            <?= navIcon('bell') ?>
            <span class="notif-badge absolute -top-0.5 -right-0.5 w-2.5 h-2.5 rounded-full" style="background:var(--brand);display:none"></span>
          </button>
          <!-- Notification Panel -->
          <div id="notif-panel" class="hidden fixed right-5 top-16 w-96 bg-white rounded-2xl shadow-2xl border z-50 overflow-hidden flex flex-col" style="border-color:#E8D5B7; max-height: 400px;">
            <!-- Header -->
            <div class="flex items-center justify-between px-6 py-4 border-b flex-shrink-0" style="border-color:#E8D5B7">
              <h3 class="text-lg font-semibold" style="color:var(--ink)">Notifications</h3>
              <button onclick="toggleNotificationPanel()" class="p-1 rounded-lg hover:bg-gray-100">
                <?= navIcon('x') ?>
              </button>
            </div>
            <!-- Notifications List -->
            <div id="notif-list" class="flex-1 overflow-y-auto divide-y" style="border-color:#E8D5B7; height: 320px; scrollbar-width: thin; scrollbar-color: #D4AF8F #FFF8F0;">
              <div class="p-6 text-center text-gray-500">
                <p>No notifications yet</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </header>

    <!-- Page content -->
    <main class="flex-1 overflow-y-auto p-5 lg:p-6">
