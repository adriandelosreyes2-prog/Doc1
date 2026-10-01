<?php
require_once 'includes/config.php';
require_once 'includes/auth.php';
requireLogin();
$pageTitle = 'Settings';

$db = getDBConnection();
$isStaff = in_array($user['role'] ?? '', ['admin', 'superadmin'], true);

if (isset($user)) {
  addLog($db, $user['name'], $user['role'], 'Viewed Settings', 'user', 'Opened settings page (system-only)');
}

include 'includes/layout.php';
?>

<div class="max-w-2xl mx-auto">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Settings</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">System settings only. Use the link below to manage system-wide configurations.</p>
  </div>


  <div class="max-w-xl">
    <div class="bg-white rounded-2xl border p-5" style="border-color:#E8D5B7">
      <div>
        <p class="text-sm font-medium" style="color:var(--ink)">Profile</p>
        <p class="text-xs mt-0.5" style="color:#9B7A82">Manage your profile and password.</p>
      </div>
      <div class="mt-4">
        <a href="/Doc1/profile.php" class="btn-primary">Go to Profile</a>
      </div>
    </div>
  </div>

</div>

<?php include 'includes/layout_end.php'; ?>
