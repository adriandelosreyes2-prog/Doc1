<?php
require_once 'includes/config.php';
require_once 'includes/auth.php';
requireLogin();
$pageTitle = 'My Profile';

// Log profile view
$db = getDBConnection();
ensureUsersAcademicYearColumn($db);
ensureUsersSecurityVersionColumn($db);
$profileSettings = getUserSettings($db, (int) ($_SESSION['user']['id'] ?? 0));
// Stored values, not styling: these are saved per user and must stay literal.
$avatarColors = ['#800020', '#9B1C36', '#1E40AF', '#065F46', '#B45309', '#6D28D9'];
$avatarColor = in_array($profileSettings['avatar_color'] ?? '', $avatarColors, true) ? $profileSettings['avatar_color'] : '#800020';
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Profile', 'user', 'Accessed profile page');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type'])) {
  if ($_POST['form_type'] === 'profile') {
        $firstName  = trim($_POST['firstName'] ?? $_SESSION['user']['first_name']);
        $lastName   = trim($_POST['lastName'] ?? $_SESSION['user']['last_name']);
        $middleName = trim($_POST['middleName'] ?? $_SESSION['user']['middle_name'] ?? '');
        $email      = trim($_POST['email'] ?? $_SESSION['user']['email']);
        $academicYear = trim($_POST['academic_year'] ?? $_SESSION['user']['academic_year'] ?? '');
        $studentId  = trim($_POST['studentId'] ?? $_SESSION['user']['studentId'] ?? '');
        $submittedAvatarColor = $_POST['avatar_color'] ?? $avatarColor;
        $profilePassword = $_POST['profile_password'] ?? '';

        // A new avatar color on its own is not sensitive, so it saves without the password;
        // any change to name, email, academic year or LRN still needs it.
        $detailsChanged = $firstName !== trim((string) ($_SESSION['user']['first_name'] ?? ''))
            || $lastName !== trim((string) ($_SESSION['user']['last_name'] ?? ''))
            || $middleName !== trim((string) ($_SESSION['user']['middle_name'] ?? ''))
            || $email !== trim((string) ($_SESSION['user']['email'] ?? ''))
            || $academicYear !== trim((string) ($_SESSION['user']['academic_year'] ?? ''))
            || ($_SESSION['user']['role'] === 'student' && $studentId !== trim((string) ($_SESSION['user']['studentId'] ?? '')));
        
        $passwordStmt = $db->prepare('SELECT password FROM users WHERE id = ? OR email = ? LIMIT 1');
        $passwordStmt->execute([
          (int) $_SESSION['user']['id'],
          (string) ($_SESSION['user']['email'] ?? ''),
        ]);
        $storedPassword = (string) $passwordStmt->fetchColumn();

        if (!$detailsChanged) {
          if (!in_array($submittedAvatarColor, $avatarColors, true)) {
            $_SESSION['message'] = 'Please choose a valid avatar color.';
            $_SESSION['message_type'] = 'error';
          } elseif ($submittedAvatarColor === $avatarColor) {
            $_SESSION['message'] = 'There are no changes to save.';
            $_SESSION['message_type'] = 'info';
          } elseif (saveUserSettings($db, (int) $_SESSION['user']['id'], ['avatar_color' => $submittedAvatarColor])) {
            $avatarColor = $submittedAvatarColor;
            $profileSettings['avatar_color'] = $avatarColor;
            if (isset($user)) {
                addLog($db, $user['name'], $user['role'], 'Updated Avatar Color', 'user', 'Changed avatar color to ' . $avatarColor);
            }
            $_SESSION['message'] = 'Avatar color updated.';
            $_SESSION['message_type'] = 'success';
          } else {
            $_SESSION['message'] = 'The avatar color could not be saved. Please try again.';
            $_SESSION['message_type'] = 'error';
          }
        } elseif (!verifyStoredPassword($profilePassword, $storedPassword)) {
          $_SESSION['message'] = 'The password is incorrect. Profile changes were not saved.';
          $_SESSION['message_type'] = 'error';
        } elseif (!in_array($submittedAvatarColor, $avatarColors, true)) {
          $_SESSION['message'] = 'Please choose a valid avatar color.';
          $_SESSION['message_type'] = 'error';
        } elseif ($_SESSION['user']['role'] === 'student' && !validateStudentIdFormat($studentId)) {
          $_SESSION['message'] = 'Please enter a valid LRN.';
          $_SESSION['message_type'] = 'error';
        } else try {
            $db = getDBConnection();
          $stmt = $db->prepare("UPDATE users SET first_name = ?, last_name = ?, middle_name = ?, email = ?, academic_year = ?, studentId = ? WHERE id = ?");
            $stmt->execute([
                $firstName,
                $lastName,
                $middleName !== '' ? $middleName : null,
                $email,
                $academicYear,
            $studentId !== '' ? $studentId : null,
                $_SESSION['user']['id']
            ]);
              $avatarColor = $submittedAvatarColor;
              $profileSettings['avatar_color'] = $avatarColor;
              saveUserSettings($db, (int) $_SESSION['user']['id'], ['avatar_color' => $avatarColor]);
            // Log profile update
            if (isset($user)) {
                addLog($db, $user['name'], $user['role'], 'Updated Profile', 'user', 'Changed profile information');
            }
            
            $_SESSION['user']['first_name']  = $firstName;
            $_SESSION['user']['last_name']   = $lastName;
            $_SESSION['user']['middle_name'] = $middleName;
            $_SESSION['user']['email']       = $email;
            $_SESSION['user']['academic_year'] = $academicYear;
            $_SESSION['user']['studentId']    = $studentId;
            $_SESSION['user']['name']        = trim($firstName . ' ' . ($middleName ? $middleName . ' ' : '') . $lastName);
            
            $_SESSION['message'] = 'Profile updated successfully!';
            $_SESSION['message_type'] = 'success';
        } catch (PDOException $e) {
            $_SESSION['message'] = 'Failed to update profile. Please try again.';
            $_SESSION['message_type'] = 'error';
        }
    } elseif ($_POST['form_type'] === 'password') {
        $current   = $_POST['current'] ?? '';
        $newPass   = $_POST['new'] ?? '';
        $confirm   = $_POST['confirm'] ?? '';
        
        if ($newPass !== $confirm) {
            $_SESSION['message'] = 'New passwords do not match.';
            $_SESSION['message_type'] = 'error';
        } elseif (!validatePasswordStrength($newPass)) {
            $_SESSION['message'] = 'Password must contain at least one capital letter and one number (minimum 6 characters).';
            $_SESSION['message_type'] = 'error';
        } else {
            try {
                $db = getDBConnection();
                
                // Verify current password
                $stmt = $db->prepare("SELECT password FROM users WHERE id = ?");
                $stmt->execute([$_SESSION['user']['id']]);
                $user = $stmt->fetch();
                
                if ($user && password_verify($current, $user['password'])) {
                    // Update password
                    $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $stmt->execute([
                        password_hash($newPass, PASSWORD_DEFAULT),
                        $_SESSION['user']['id']
                    ]);
                    
                    $_SESSION['message'] = 'Password updated successfully!';
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = 'Current password is incorrect.';
                    $_SESSION['message_type'] = 'error';
                }
            } catch (PDOException $e) {
                $_SESSION['message'] = 'Failed to update password. Please try again.';
                $_SESSION['message_type'] = 'error';
            }
        }
      } elseif ($_POST['form_type'] === 'preferences') {
        $preferenceKey = $_POST['preference'] ?? '';
        $allowedPreferences = ['notify_request_updates', 'notify_announcements', 'notify_staff_requests'];
        if (in_array($preferenceKey, $allowedPreferences, true)) {
          $profileSettings[$preferenceKey] = !empty($_POST['value']) ? 1 : 0;
          if (saveUserSettings($db, (int) $_SESSION['user']['id'], $profileSettings)) {
            $_SESSION['message'] = 'Notification preference updated.';
            $_SESSION['message_type'] = 'success';
          }
        }
      } elseif ($_POST['form_type'] === 'logout_all') {
        $currentPassword = $_POST['security_password'] ?? '';
        $stmt = $db->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user']['id']]);
        $storedPassword = (string) $stmt->fetchColumn();
        if (verifyStoredPassword($currentPassword, $storedPassword)) {
          ensureActiveSessionsTable($db);
          $stmt = $db->prepare('DELETE FROM active_sessions WHERE user_id = ? AND session_id <> ?');
          $stmt->execute([$_SESSION['user']['id'], currentSessionToken()]);
          $stmt = $db->prepare('UPDATE users SET security_version = security_version + 1 WHERE id = ?');
          $stmt->execute([$_SESSION['user']['id']]);
          $stmt = $db->prepare('SELECT security_version FROM users WHERE id = ?');
          $stmt->execute([$_SESSION['user']['id']]);
          $_SESSION['security_version'] = (int) $stmt->fetchColumn();
          $_SESSION['message'] = 'All other devices have been signed out.';
          $_SESSION['message_type'] = 'success';
        } else {
          $_SESSION['message'] = 'The password is incorrect. No other sessions were signed out.';
          $_SESSION['message_type'] = 'error';
        }
    }
}

$user = $_SESSION['user'];
$activeSessionCount = countActiveUserSessions($db, (int) $user['id']);
$words = array_filter(explode(' ', $user['name']));
$initials = strtoupper(implode('', array_map(fn($w) => $w[0] ?? '', array_slice($words, 0, 2))));
// Named distinctly: layout.php also defines $roleLabel (with "… Portal" suffixes)
// and, being included below, would otherwise overwrite this one.
$profileRoleLabel = ['student'=>'Student','admin'=>'Registrar','superadmin'=>'Accountant'];
$roleCfg   = ['student'=>['#DBEAFE','#1E40AF'],'admin'=>['#FFE4E6','var(--brand)'],'superadmin'=>['#D1FAE5','#065F46']];
[$rbg,$rcol] = $roleCfg[$user['role']] ?? $roleCfg['student'];

include 'includes/layout.php';
?>

<style>
  .profile-page { width:100%; max-width:none; margin:0 auto; }
  .profile-layout { display:grid; grid-template-columns:360px minmax(0,1fr); gap:1.5rem; align-items:start; }
  .profile-identity { position:relative; overflow:hidden; height:auto; background:#fff; border:1px solid #eee6e1; border-radius:.6rem; box-shadow:0 4px 16px rgba(61,0,16,.05); }
  .profile-identity > .bg-white { border:0 !important; box-shadow:none; background:transparent; }
  .profile-identity::before { content:none; }
  .profile-identity-body { position:relative; margin-top:0; padding:.75rem 1rem 1.1rem; }
  .profile-avatar { width:4.5rem; height:4.5rem; flex-shrink:0; border:3px solid #fff; box-shadow:0 4px 12px rgba(61,0,16,.16); font-size:1.25rem; }
  .profile-identity .profile-avatar { margin-left:.25rem; }
  .profile-identity-head { min-width:0; padding-top:0; }
  .profile-identity-head > div:last-child { min-width:0; }
  .profile-identity-head h2 { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  .profile-identity-body > .grid { grid-template-columns:1fr; }
  .profile-color-options { display:flex; align-items:center; gap:.45rem; margin-top:.75rem; }
  .profile-color-swatch { width:1.35rem; height:1.35rem; border:2px solid #fff; border-radius:50%; box-shadow:0 0 0 1px #E8D5B7; }
  .profile-color-swatch.is-selected { box-shadow:0 0 0 2px var(--ink); }
  .profile-info-list { border-top:1px solid #eee6e1; margin-top:1rem; padding-top:.55rem; }
  .profile-info-list > div { display:flex; align-items:center; gap:.65rem; padding:.55rem 0; }
  .profile-info-list > div > div:first-child { width:2rem; height:2rem; border-radius:50%; flex-shrink:0; }
  .profile-content { display:flex; flex-direction:column; gap:.9rem; }
  .profile-content > .bg-white { margin-bottom:0; border-color:#eee6e1 !important; border-radius:.6rem; box-shadow:0 4px 16px rgba(61,0,16,.04); }
  .profile-content .p-5 { padding:1rem 1.1rem; }
  .profile-content > .bg-white > .flex { min-height:58px; }
  .profile-summary { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); }
  .profile-summary > div { padding:.1rem .8rem; border-right:1px solid #eee6e1; min-width:0; }
  .profile-summary > div:first-child { padding-left:0; }
  .profile-summary > div:last-child { border-right:0; }
  .profile-summary-label { color:#8B7A80; font-size:.65rem; }
  .profile-summary-value { color:var(--ink); font-size:.72rem; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .profile-setting-row { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); border-top:1px solid #eee6e1; padding-top:.8rem; }
  .profile-setting-row > div { padding:0 .8rem; border-right:1px solid #eee6e1; }
  .profile-setting-row > div:first-child { padding-left:0; }
  .profile-setting-row > div:last-child { border-right:0; }
  .profile-status-on { color:#059669; }
  .profile-status-off { color:#98A2B3; }
  .profile-preference-option { border-color:#E8D5B7; color:#7A5C62; background:#fff; }
  .profile-preference-selected { border-color:#B4234D; color:#B4234D; background:#FFF0F2; }
  .profile-toggle-form { display:flex; align-items:center; gap:.5rem; }
  .profile-toggle { position:relative; width:2.25rem; height:1.25rem; padding:0; border:0; border-radius:999px; background:#D0C4C0; cursor:pointer; transition:background .2s; }
  .profile-toggle.is-on { background:#B4234D; }
  .profile-toggle-knob { position:absolute; top:.2rem; left:.2rem; width:.85rem; height:.85rem; border-radius:50%; background:#fff; box-shadow:0 1px 3px rgba(61,0,16,.2); transition:transform .2s; }
  .profile-toggle.is-on .profile-toggle-knob { transform:translateX(1rem); }
  .profile-toggle-status { min-width:1.5rem; color:#7A5C62; font-size:.7rem; font-weight:600; }
  .profile-content form { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); column-gap:1rem; align-items:end; }
  .profile-content form > input[type="hidden"],
  .profile-content form > p,
  .profile-content form > div:last-child { grid-column:1 / -1; }
  .profile-content form > div:last-child { margin-top:.25rem; }
  .profile-content .profile-toggle-form { display:flex; grid-template-columns:none; align-items:center; }
  .profile-content .text-sm { color:#667085; }
  @media (max-width:900px) {
    .profile-layout { grid-template-columns:320px minmax(0,1fr); gap:1rem; }
    .profile-summary { grid-template-columns:repeat(2,minmax(0,1fr)); row-gap:.8rem; }
    .profile-summary > div:nth-child(2) { border-right:0; }
  }
  @media (max-width:700px) {
    .profile-layout { grid-template-columns:1fr; }
    .profile-identity { max-width:none; }
    .profile-identity-body { padding-left:1rem; padding-right:1rem; }
    .profile-identity-body > .flex { gap:.6rem; }
    .profile-identity-body h2 { font-size:1.05rem; }
    .profile-content form { grid-template-columns:1fr; }
    .profile-content form > div:last-child { grid-column:auto; }
    .profile-summary, .profile-setting-row { grid-template-columns:1fr; gap:.65rem; }
    .profile-summary > div, .profile-setting-row > div { border-right:0; padding:0; }
  }
</style>

<div class="profile-page">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">My Profile</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Manage your account information and credentials</p>
  </div>

  <div class="profile-layout">
  <!-- Profile card -->
  <div class="profile-identity">
  <div class="bg-white rounded-2xl border overflow-hidden mb-5" style="border-color:#E8D5B7">
    <!-- <div class="h-24 relative" style="background:linear-gradient(135deg,var(--brand),var(--brand-dark))">
      <div class="absolute inset-0 opacity-10" style="background-image:url('data:image/svg+xml,%3Csvg width=\'40\' height=\'40\' viewBox=\'0 0 40 40\' xmlns=\'http://www.w3.org/2000/svg\'%3E%3Cg fill=\'%23fff\' fill-opacity=\'1\'%3E%3Cpath d=\'M0 40L40 0H20L0 20M40 40V20L20 40\'/%3E%3C/g%3E%3C/svg%3E')"></div>
    </div> -->
    <div class="px-6 pb-6 profile-identity-body">
      <div class="profile-identity-head flex items-center gap-4 mb-4">
        <div>
          <div id="profile-avatar-preview" class="profile-avatar rounded-full flex items-center justify-center text-2xl font-bold" style="background:<?= htmlspecialchars($avatarColor) ?>;color:#FFF8F0"><?= htmlspecialchars($initials) ?></div>
        </div>
        <div>
          <h2 class="text-lg font-bold" style="color:var(--ink)"><?= htmlspecialchars($user['name']) ?></h2>
          <div class="flex items-center gap-2 mt-0.5">
            <span class="px-2 py-0.5 rounded-full text-xs font-semibold" style="background:<?= $rbg ?>;color:<?= $rcol ?>"><?= $profileRoleLabel[$user['role']] ?? ucfirst($user['role']) ?></span>
            <?php if (!empty($user['studentId'])): ?>
            <span class="text-xs" style="color:#9B7A82">LRN: <?= htmlspecialchars($user['studentId']) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="grid sm:grid-cols-2 gap-3">
        <?php
        $fields = [['Email Address',$user['email']],['Full Name',$user['name']]];
        if ($user['role'] === 'student' && !empty($user['academic_year'])) $fields[] = ['Academic Year', $user['academic_year']];
        if (!empty($user['studentId'])) $fields[] = ['LRN', $user['studentId']];
        if (!empty($user['department'])) $fields[] = ['Department', $user['department']];
        if (!empty($user['joined'])) $fields[] = ['Member Since', date('M j, Y', strtotime($user['joined']))];
        foreach ($fields as [$label,$val]):
        ?>
        <div class="flex items-start gap-3 p-3 rounded-xl" style="background:#FFF8F0">
          <div class="w-7 h-7 rounded-lg flex items-center justify-center flex-shrink-0" style="background:#F5E6CC;color:var(--brand)">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          </div>
          <div>
            <p class="text-xs" style="color:#9B7A82"><?= htmlspecialchars($label) ?></p>
            <p class="text-sm font-medium" style="color:var(--ink)"><?= htmlspecialchars($val ?? '—') ?></p>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  </div>

  <div class="profile-content">
  <!-- Edit Profile -->
  <div class="bg-white rounded-2xl border mb-5" style="border-color:#E8D5B7">
    <div class="flex items-center justify-between px-5 py-4 border-b" style="border-color:#E8D5B7">
      <div class="flex items-center gap-2">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <h3 class="font-semibold text-sm" style="color:var(--ink)">Edit Profile</h3>
      </div>
      <button type="button" onclick="toggleSection('edit-profile')" class="btn-outline text-xs">Edit</button>
    </div>
    <div class="p-5">
      <div id="edit-profile-placeholder" class="profile-summary">
        <div><p class="profile-summary-label">Full Name</p><p class="profile-summary-value"><?= htmlspecialchars($user['name']) ?></p></div>
        <div><p class="profile-summary-label">Email Address</p><p class="profile-summary-value"><?= htmlspecialchars($user['email']) ?></p></div>
        <div><p class="profile-summary-label"><?= $user['role'] === 'student' ? 'Year Level' : 'Department' ?></p><p class="profile-summary-value"><?= htmlspecialchars($user['academic_year'] ?? $user['department'] ?? 'Not set') ?></p></div>
        <div><p class="profile-summary-label">LRN</p><p class="profile-summary-value"><?= htmlspecialchars($user['studentId'] ?? 'Not set') ?></p></div>
      </div>
      <form id="edit-profile" method="POST" class="space-y-4" style="display:none">
        <input type="hidden" name="form_type" value="profile">
        <input type="hidden" name="profile_password" id="profile-password-value">
        <input type="hidden" name="avatar_color" id="avatar-color-value" value="<?= htmlspecialchars($avatarColor) ?>" data-original="<?= htmlspecialchars($avatarColor) ?>">
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">First Name</label>
          <input type="text" name="firstName" value="<?= htmlspecialchars($user['first_name'] ?? '') ?>" class="form-input">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Last Name</label>
          <input type="text" name="lastName" value="<?= htmlspecialchars($user['last_name'] ?? '') ?>" class="form-input">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Middle Name <span style="color:#9B7A82">(optional)</span></label>
          <input type="text" name="middleName" value="<?= htmlspecialchars($user['middle_name'] ?? '') ?>" class="form-input">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
          <input type="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" class="form-input">
        </div>
        <?php if ($user['role'] === 'student'): ?>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">LRN</label>
          <input type="text" name="studentId" value="<?= htmlspecialchars($user['studentId'] ?? '') ?>" class="form-input">
        </div>
        <?php endif; ?>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Academic Year</label>
          <input type="text" name="academic_year" value="<?= htmlspecialchars($user['academic_year'] ?? '') ?>" placeholder="e.g. 2023-2024 or Graduated 2024" class="form-input">
        </div>
        <div>
          <p class="block text-sm font-medium mb-2" style="color:var(--ink)">Avatar Color</p>
          <div class="profile-color-options" aria-label="Choose avatar color">
            <?php foreach ($avatarColors as $color): ?>
            <button type="button" class="profile-color-swatch <?= $avatarColor === $color ? 'is-selected' : '' ?>" data-color="<?= htmlspecialchars($color) ?>" style="background:<?= htmlspecialchars($color) ?>" aria-label="Use <?= htmlspecialchars($color) ?> avatar color" onclick="selectAvatarColor('<?= htmlspecialchars($color) ?>', this)"></button>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="flex gap-3">
          <button type="button" onclick="toggleSection('edit-profile')" class="btn-outline">Cancel</button>
          <button type="button" onclick="saveProfileChanges()" class="btn-primary"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg> Save Changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Change Password -->
  <div class="bg-white rounded-2xl border mb-5" style="border-color:#E8D5B7">
    <div class="flex items-center justify-between px-5 py-4 border-b" style="border-color:#E8D5B7">
      <div class="flex items-center gap-2">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        <h3 class="font-semibold text-sm" style="color:var(--ink)">Change Password</h3>
      </div>
      <button type="button" onclick="toggleSection('change-pw')" class="btn-outline text-xs">Change</button>
    </div>
    <div class="p-5">
      <div id="change-pw-placeholder" class="profile-summary">
        <div><p class="profile-summary-label">Last changed</p><p class="profile-summary-value">Password protected</p></div>
      </div>
      <form id="change-pw" method="POST" class="space-y-4" style="display:none">
        <input type="hidden" name="form_type" value="password">
        <?php foreach (['current'=>'Current Password','new'=>'New Password','confirm'=>'Confirm New Password'] as $k => $l): ?>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)" for="change-password-<?= $k ?>"><?= $l ?></label>
          <div class="relative">
            <input id="change-password-<?= $k ?>" type="password" name="<?= $k ?>" placeholder="••••••••" class="form-input pr-16">
            <button type="button" onclick="togglePasswordField('change-password-<?= $k ?>', this)" class="password-visibility-toggle absolute right-3 top-1/2 -translate-y-1/2" aria-label="Show password" style="color:var(--brand)">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
        </div>
        <?php endforeach; ?>
        <p class="text-xs" style="color:#9B7A82">⚙ Password must contain at least 1 capital letter and number</p>
        <div class="flex gap-3">
          <button type="button" onclick="toggleSection('change-pw')" class="btn-outline">Cancel</button>
          <button type="submit" class="btn-primary"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/></svg> Update Password</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Notification preferences -->
  <div class="bg-white rounded-2xl border">
    <div class="flex items-center px-5 py-4 border-b" style="border-color:#E8D5B7">
      <div class="flex items-center gap-3">
        <span class="w-8 h-8 rounded-full flex items-center justify-center" style="background:#FFF0F2;color:#B4234D">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
        </span>
        <div><h3 class="font-semibold text-sm" style="color:var(--ink)">Notification Preferences</h3><p class="text-xs" style="color:#9B7A82">Choose how you receive updates.</p></div>
      </div>
    </div>
    <div class="p-4 profile-setting-row">
      <?php foreach ([
        'notify_request_updates' => 'Request Updates',
        'notify_announcements' => 'Announcements',
        'notify_staff_requests' => 'Staff Updates',
      ] as $preferenceKey => $preferenceLabel): ?>
      <div>
        <p class="profile-summary-label"><?= htmlspecialchars($preferenceLabel) ?></p>
        <div class="flex items-center gap-2 mt-1">
          <form method="POST" class="profile-toggle-form">
            <input type="hidden" name="form_type" value="preferences">
            <input type="hidden" name="preference" value="<?= htmlspecialchars($preferenceKey) ?>">
            <input type="hidden" name="value" value="<?= empty($profileSettings[$preferenceKey]) ? 1 : 0 ?>">
            <button type="submit" class="profile-toggle <?= !empty($profileSettings[$preferenceKey]) ? 'is-on' : '' ?>" aria-label="<?= htmlspecialchars($preferenceLabel) ?>: <?= !empty($profileSettings[$preferenceKey]) ? 'On' : 'Off' ?>">
              <span class="profile-toggle-knob"></span>
            </button>
            <span class="profile-toggle-status"><?= !empty($profileSettings[$preferenceKey]) ? 'On' : 'Off' ?></span>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Account security -->
  <div class="bg-white rounded-2xl border">
    <div class="flex items-center justify-between px-5 py-4 border-b" style="border-color:#E8D5B7">
      <div class="flex items-center gap-3">
        <span class="w-8 h-8 rounded-full flex items-center justify-center" style="background:#FFF0F2;color:#B4234D">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
        </span>
        <div><h3 class="font-semibold text-sm" style="color:var(--ink)">Account Security</h3><p class="text-xs" style="color:#9B7A82">Your account access is protected.</p></div>
      </div>
      <button type="button" onclick="openModal('logout-all-modal')" class="btn-outline text-xs" style="border-color:#F2B8C4;color:#B4234D">Sign Out Other Devices</button>
    </div>
    <div class="p-4"><p class="profile-summary-label">Active Sessions</p><p class="profile-summary-value"><?= $activeSessionCount ?> active <?= $activeSessionCount === 1 ? 'session' : 'sessions' ?></p></div>
  </div>

  <!-- Danger zone -->
  <div class="bg-white rounded-2xl border" style="border-color:#FCA5A5">
    <div class="p-5 flex items-center justify-between gap-4 flex-wrap">
      <div>
        <p class="text-sm font-medium" style="color:var(--ink)">Sign out of your account</p>
        <p class="text-xs mt-0.5" style="color:#9B7A82">You will be redirected to the login page</p>
      </div>
      <button type="button" onclick="openModal('logout-modal')" class="btn-outline border-red-300 text-red-500">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg> Sign Out
      </button>
    </div>
  </div>
  </div>
</div>

<!-- Profile save confirmation -->
<div id="profile-password-modal" class="modal-overlay hidden">
  <div class="modal-box">
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Confirm Profile Changes</h3>
    <p class="text-sm mb-5" style="color:#7A5C62">Enter your password to save these changes to your profile.</p>
    <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)" for="profile-password-input">Password</label>
    <div class="relative mb-5">
      <input id="profile-password-input" type="password" class="form-input pr-16" required autocomplete="current-password">
      <button type="button" id="profile-password-toggle" onclick="toggleProfilePassword()" class="password-visibility-toggle absolute right-3 top-1/2 -translate-y-1/2" aria-label="Show password" style="color:var(--brand)">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
      </button>
    </div>
    <div class="flex gap-3">
      <button type="button" onclick="closeProfilePasswordModal()" class="btn-outline flex-1 justify-center">Cancel</button>
      <button type="button" onclick="confirmProfileChanges()" class="btn-primary flex-1 justify-center">Confirm &amp; Save</button>
    </div>
  </div>
</div>

<!-- Sign out all other devices -->
<div id="logout-all-modal" class="modal-overlay hidden">
  <div class="modal-box">
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Sign out other devices?</h3>
    <p class="text-sm mb-5" style="color:#7A5C62">Enter your password to sign out every other device. This device will stay signed in.</p>
    <form method="POST">
      <input type="hidden" name="form_type" value="logout_all">
      <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Password</label>
      <div class="relative mb-5">
        <input id="security-password-input" type="password" name="security_password" class="form-input pr-16" required autocomplete="current-password">
        <button type="button" onclick="togglePasswordField('security-password-input', this)" class="password-visibility-toggle absolute right-3 top-1/2 -translate-y-1/2" aria-label="Show password" style="color:var(--brand)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>
      <div class="flex gap-3">
        <button type="button" onclick="closeModal('logout-all-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-danger flex-1 justify-center">Sign Out All</button>
      </div>
    </form>
  </div>
</div>

<!-- Logout confirm modal -->
<div id="logout-modal" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FFE4E6">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
    </div>
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Confirm Logout?</h3>
    <p class="text-sm mb-5" style="color:#7A5C62">Are you sure you want to sign out of your account?</p>
    <div class="flex gap-3">
      <button type="button" onclick="closeModal('logout-modal')" class="btn-outline flex-1 justify-center">Stay</button>
      <a href="/Doc1/logout.php" class="btn-danger flex-1 justify-center">Sign Out</a>
    </div>
  </div>
</div>

<script>
function toggleSection(id) {
    const form = document.getElementById(id);
    const ph   = document.getElementById(id + '-placeholder');
    const show = form.style.display === 'none';
    form.style.display = show ? '' : 'none';
    if (ph) ph.style.display = show ? 'none' : '';
    // Closing the editor without saving puts the previewed avatar color back.
    if (id === 'edit-profile' && !show) {
      const value = document.getElementById('avatar-color-value');
      form.reset();
      if (value) applyAvatarColor(value.dataset.original);
    }
}

  // Show the chosen color on the avatar straight away; it is stored when the changes are saved.
  function applyAvatarColor(color) {
    const value = document.getElementById('avatar-color-value');
    if (!value || !color) return;
    value.value = color;
    document.querySelectorAll('.profile-color-swatch').forEach(button => button.classList.toggle('is-selected', button.dataset.color === color));
    const preview = document.getElementById('profile-avatar-preview');
    if (preview) preview.style.background = color;
  }

  function selectAvatarColor(color) {
    applyAvatarColor(color);
  }

  // Name, email, academic year or LRN changes need the password; a new avatar color alone does not.
  function saveProfileChanges() {
    const form = document.getElementById('edit-profile');
    if (!form) return;
    const detailsChanged = Array.from(form.querySelectorAll('input[type="text"], input[type="email"]'))
      .some(input => input.value.trim() !== input.defaultValue.trim());
    if (detailsChanged) {
      openModal('profile-password-modal');
      return;
    }
    const value = document.getElementById('avatar-color-value');
    if (!value || value.value === value.dataset.original) {
      showToast('There are no changes to save.', 'info');
      return;
    }
    form.submit();
  }

  function closeProfilePasswordModal() {
    const input = document.getElementById('profile-password-input');
    if (input) input.value = '';
    if (input) input.type = 'password';
    const toggle = document.getElementById('profile-password-toggle');
    if (toggle) {
      toggle.setAttribute('aria-label', 'Show password');
      toggle.innerHTML = eyeIcon(false);
    }
    closeModal('profile-password-modal');
  }

  function toggleProfilePassword() {
    const input = document.getElementById('profile-password-input');
    const toggle = document.getElementById('profile-password-toggle');
    if (!input || !toggle) return;
    const visible = input.type === 'text';
    input.type = visible ? 'password' : 'text';
    toggle.setAttribute('aria-label', visible ? 'Show password' : 'Hide password');
    toggle.innerHTML = eyeIcon(!visible);
  }

  function eyeIcon(isVisible) {
    return isVisible
      ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>'
      : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m3 3 18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 4.2A10.8 10.8 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-4.1 5.1M6.6 6.6C3.8 8.4 1 12 1 12s4 8 11 8a10.8 10.8 0 0 0 3.1-.5"/></svg>';
  }

  function togglePasswordField(inputId, toggle) {
    const input = document.getElementById(inputId);
    if (!input || !toggle) return;
    const visible = input.type === 'text';
    input.type = visible ? 'password' : 'text';
    toggle.setAttribute('aria-label', visible ? 'Show password' : 'Hide password');
    toggle.innerHTML = eyeIcon(!visible);
  }

  function confirmProfileChanges() {
    const input = document.getElementById('profile-password-input');
    const value = document.getElementById('profile-password-value');
    const form = document.getElementById('edit-profile');
    if (!input || !value || !form) return;
    if (!input.value) {
      input.reportValidity();
      return;
    }
    value.value = input.value;
    form.submit();
  }
</script>

<?php include 'includes/layout_end.php'; ?>
