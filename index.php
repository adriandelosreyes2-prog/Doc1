<?php
// ============================================================
//  Documate — Login / Register / Forgot Password
// ============================================================
require_once 'includes/config.php';
require_once 'includes/auth.php';

$error   = '';
$success = '';
$view    = $_GET['view'] ?? 'login';

// Check for registration success message from previous page
if (!empty($_SESSION['registration_success'])) {
    $success = $_SESSION['registration_success'];
    unset($_SESSION['registration_success']);
}

$loginLandingContent = [
    'heading' => 'Request School Documents Made Easy',
    'description' => 'Allow students to easily request academic records and school documents anytime & anywhere.',
    'features' => [
        'Request official documents anytime',
        'Track your document status in real-time',
        'Receive instant notifications & confirmation slips',
    ],
];

try {
    $db = getDBConnection();
    ensureUsersAcademicYearColumn($db);
    $loginLandingContent = getLoginLandingContent($db);
} catch (Exception $e) {
    // Use default text if database is unavailable.
}

// ── Handle POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';
    
    // Set view based on POST action to stay on the form with errors
    if ($action === 'register') {
        $view = 'register';
    } elseif ($action === 'forgot') {
        $view = 'forgot';
    }

    if (!verifyCsrfToken()) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($action === 'login') {
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        try {
            $db = getDBConnection();
            $result = attemptLogin($db, $email, $password);
            if ($result['ok']) {
                header('Location: ' . $result['redirect']);
                exit;
            }
            if (!empty($result['unverified'])) {
                $_SESSION['pending_verification_email'] = $result['email'] ?? $email;
                $_SESSION['verification_notice'] = 'Your email address is not verified yet. Enter the code we sent you, or resend the email below.';
                header('Location: verify.php');
                exit;
            }
            $error = $result['error'] ?? 'Invalid email or password.';
        } catch (PDOException $e) {
            $error = 'Unable to sign in right now. Please try again.';
        }

    } elseif ($action === 'register') {
        $firstName = trim($_POST['firstName'] ?? '');
        $lastName  = trim($_POST['lastName'] ?? '');
        $middleName = trim($_POST['middleName'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $password  = $_POST['password'] ?? '';
        $studentId = trim($_POST['studentId'] ?? '');
        $academicYear = trim($_POST['academic_year'] ?? '');

        if (empty($firstName) || empty($lastName) || empty($email) || empty($password) || empty($studentId)) {
            $error = 'First name, last name, LRN, email, and password are required.';
        } elseif (!validateStudentIdFormat($studentId)) {
          $error = 'LRN must be up to 12 digits.';
        } elseif (!validatePasswordStrength($password)) {
            $error = 'Password must contain at least one capital letter and number.';
        } else {
            try {
                $db = getDBConnection();
                $stmt = $db->prepare("SELECT id, email, studentId FROM users WHERE email = ? OR studentId = ?");
                $stmt->execute([$email, $studentId]);
                $existingUser = $stmt->fetch();

                if ($existingUser) {
                    if (strtolower($existingUser['email'] ?? '') === strtolower($email)) {
                        $error = 'Email already registered.';
                    } else {
                        $error = 'This LRN is already registered.';
                    }
                } else {
                    // Insert new user — unverified until they confirm the emailed link or code.
                    ensureUsersEmailVerifiedColumn($db);
                    $stmt = $db->prepare("INSERT INTO users (first_name, last_name, middle_name, email, password, role, studentId, academic_year, status, email_verified_at) VALUES (?, ?, ?, ?, ?, 'student', ?, ?, 'active', NULL)");
                    $stmt->execute([$firstName, $lastName, $middleName ?: null, $email, password_hash($password, PASSWORD_DEFAULT), $studentId, $academicYear]);

                    $newUser = [
                        'id' => (int) $db->lastInsertId(),
                        'email' => $email,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                    ];
                    $sent = sendVerificationEmail($db, $newUser);

                    $_SESSION['pending_verification_email'] = $email;
                    $_SESSION['verification_notice'] = $sent['ok']
                        ? 'Account created. We sent a verification link to ' . $email . '.'
                        : 'Account created, but the verification email could not be sent. Use "Resend email" below or contact the Registrar\'s Office.';

                    header('Location: verify.php?sent=1');
                    exit;
                }
            } catch (PDOException $e) {
                $error = 'Registration failed. Please try again.';
            }
        }

    } elseif ($action === 'forgot') {
        $email = trim($_POST['email'] ?? '');

        // Always answer the same way so the form cannot be used to discover accounts.
        $success = 'If an account with that email exists, a password reset link has been sent.';

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                $db = getDBConnection();
                $stmt = $db->prepare('SELECT id, email, first_name, last_name, status FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $account = $stmt->fetch();

                if ($account && strtolower((string) ($account['status'] ?? 'active')) === 'active') {
                    if (emailResendCooldownRemaining($db, (int) $account['id'], EMAIL_TOKEN_RESET) === 0) {
                        sendPasswordResetEmail($db, $account);
                    }
                }
            } catch (Exception $e) {
                error_log('Password reset request failed: ' . $e->getMessage());
            }
        }

        $_SESSION['reset_sent_to'] = $email;
        header('Location: reset_password.php?sent=1');
        exit;
    }
}

// ── Already logged in ─────────────────────────────────────
if (isLoggedIn()) {
    header('Location: ' . roleDashboardUrl());
    exit;
}

require_once 'includes/auth_page.php';

$resetMinutes = max(1, (int) round(PASSWORD_RESET_TTL / 60));

$toast = null;
if ($error !== '') {
    $toast = ['type' => 'error', 'text' => $error];
} elseif ($success !== '') {
    $toast = ['type' => 'success', 'text' => $success];
}

renderAuthPage('Documate — Sign In', function () use ($view, $resetMinutes) {
    $old = fn(string $key) => htmlspecialchars((string) ($_POST[$key] ?? ''), ENT_QUOTES, 'UTF-8');
    ?>

    <!-- ── LOGIN ─────────────────────────────────────────── -->
    <div id="view-login"<?= $view !== 'login' ? ' style="display:none"' : '' ?>>
      <div class="auth-eyebrow">Sign in</div>
      <h1 class="auth-title">Welcome back</h1>
      <p class="auth-sub">Request school documents and follow every request through to release.</p>

      <form method="POST" class="space-y-4">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="login">
        <input type="hidden" name="role" id="form-role" value="student">

        <!-- Role selector -->
        <!-- <div class="grid grid-cols-3 gap-2 mb-6">
          <?php
          $roles = [
            ['id'=>'student',    'label'=>'Student',    'desc'=>'Request documents & track status'],
            ['id'=>'admin',      'label'=>'Registrar',  'desc'=>'Process document requests'],
            ['id'=>'superadmin', 'label'=>'Accountant', 'desc'=>'Manage clearances & accounts'],
          ];
          foreach ($roles as $r):
          ?>
          <button type="button" onclick="selectRole('<?= $r['id'] ?>')"
                  id="role-btn-<?= $r['id'] ?>"
                  class="flex flex-col items-center gap-1.5 py-2.5 px-2 rounded-xl border-2 transition-all text-center"
                  style="border-color:#E8D5B7;background:#FFFFFF;color:var(--brand)">
            <span class="text-xs font-medium"><?= $r['label'] ?></span>
          </button>
          <?php endforeach; ?>
        </div>
        <input type="hidden" id="selected-role" name="role" value="student"> -->

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
          <div class="relative">
            <?= authFieldIcon('mail') ?>
            <input type="email" name="email" class="form-input pl-9" placeholder="Enter your email"
                   value="<?= $view === 'login' ? $old('email') : '' ?>" required autocomplete="email">
          </div>
        </div>

        <div>
          <div class="flex items-baseline justify-between mb-1.5">
            <label class="block text-sm font-medium" style="color:var(--ink)">Password</label>
            <button type="button" onclick="showView('forgot')" class="auth-link" style="font-size:.75rem">Forgot password?</button>
          </div>
          <div class="relative">
            <?= authFieldIcon('lock') ?>
            <input type="password" name="password" id="pw-login" class="form-input pl-9 pr-10"
                   placeholder="Enter your password" required autocomplete="current-password">
            <?= authPasswordToggle('pw-login') ?>
          </div>
        </div>

        <button type="submit" class="btn-primary w-full justify-center py-3">Sign In</button>
      </form>

      <p class="auth-foot">
        Don't have an account?
        <button type="button" onclick="showView('register')" class="auth-link">Create one</button>
      </p>
    </div>

    <!-- ── CREATE ACCOUNT ────────────────────────────────── -->
    <div id="view-register"<?= $view !== 'register' ? ' style="display:none"' : '' ?>>
      <button type="button" onclick="showView('login')" class="auth-back">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
        Back to login
      </button>

      <div class="auth-eyebrow">New student</div>
      <h1 class="auth-title">Create your account</h1>
      <p class="auth-sub">Use the details exactly as they appear on your school records, so your requests can be matched to you without delay.</p>

      <form method="POST" class="reg-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="register">

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">First Name</label>
          <div class="relative">
            <?= authFieldIcon('user') ?>
            <input type="text" name="firstName" class="form-input pl-9" placeholder="First name" value="<?= $old('firstName') ?>" required>
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Last Name</label>
          <div class="relative">
            <?= authFieldIcon('user') ?>
            <input type="text" name="lastName" class="form-input pl-9" placeholder="Last name" value="<?= $old('lastName') ?>" required>
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">
            Middle Name <span style="color:#B9A08A;font-weight:400">(optional)</span>
          </label>
          <div class="relative">
            <?= authFieldIcon('user') ?>
            <input type="text" name="middleName" class="form-input pl-9" placeholder="Middle name" value="<?= $old('middleName') ?>">
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">LRN</label>
          <div class="relative">
            <?= authFieldIcon('id') ?>
            <input type="text" name="studentId" class="form-input pl-9" placeholder="12-digit LRN" value="<?= $old('studentId') ?>"
                   required inputmode="numeric" pattern="\d{1,12}" maxlength="12" title="LRN must be up to 12 digits.">
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
          <div class="relative">
            <?= authFieldIcon('mail') ?>
            <input type="email" name="email" class="form-input pl-9" placeholder="you@gmail.com" value="<?= $old('email') ?>" required autocomplete="email">
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Academic Year</label>
          <div class="relative">
            <?= authFieldIcon('calendar') ?>
            <input type="text" name="academic_year" class="form-input pl-9" placeholder="e.g. 2023-2024" value="<?= $old('academic_year') ?>" required>
          </div>
        </div>

        <div class="col-full">
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Password</label>
          <div class="relative">
            <?= authFieldIcon('lock') ?>
            <input type="password" name="password" id="pw-reg" class="form-input pl-9 pr-10"
                   placeholder="Create a strong password" required autocomplete="new-password">
            <?= authPasswordToggle('pw-reg') ?>
          </div>
          <div class="pw-rules">
            <?= passwordRule('len', 'At least 6 characters') ?>
            <?= passwordRule('cap', 'One capital letter') ?>
            <?= passwordRule('num', 'One number') ?>
          </div>
        </div>

        <div class="col-full">
          <button type="submit" class="btn-primary w-full justify-center py-3">Create Account</button>
          <p class="text-xs text-center mt-3" style="color:#9B7A82">
            We'll email you a link and a 6-digit code to confirm your address.
          </p>
        </div>
      </form>

      <p class="auth-foot">
        Already have an account?
        <button type="button" onclick="showView('login')" class="auth-link">Sign in</button>
      </p>
    </div>

    <!-- ── FORGOT PASSWORD (email input) ─────────────────── -->
    <div id="view-forgot"<?= $view !== 'forgot' ? ' style="display:none"' : '' ?>>
      <button type="button" onclick="showView('login')" class="auth-back">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
        Back to login
      </button>

      <div class="auth-eyebrow">Password reset</div>
      <h1 class="auth-title">Reset your password</h1>
      <p class="auth-sub">Enter the email address on your account. We'll send a reset link and a 6-digit code — use whichever is easier.</p>

      <form method="POST" class="space-y-4">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="forgot">

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
          <div class="relative">
            <?= authFieldIcon('mail') ?>
            <input type="email" name="email" class="form-input pl-9" placeholder="Enter your email"
                   value="<?= $view === 'forgot' ? $old('email') : '' ?>" required autocomplete="email">
          </div>
        </div>

        <button type="submit" class="btn-primary w-full justify-center py-3">Send Reset Link</button>

        <p class="text-xs text-center" style="color:#9B7A82">
          The link and code expire in <?= $resetMinutes ?> minutes and can be used once.
        </p>
      </form>

      <p class="auth-foot">
        Remembered it?
        <button type="button" onclick="showView('login')" class="auth-link">Back to login</button>
      </p>
    </div>

    <?= passwordRulesScript('pw-reg') ?>

    <script>
    var AUTH_VIEWS = ['login', 'register', 'forgot'];

    function showView(v) {
        AUTH_VIEWS.forEach(function (id) {
            var el = document.getElementById('view-' + id);
            if (el) el.style.display = (id === v) ? '' : 'none';
        });

        // The register form is a two-column grid and needs the wider card.
        var card = document.getElementById('auth-card');
        if (card) card.classList.toggle('is-wide', v === 'register');

        // Keep the URL shareable and the back button honest.
        try {
            var url = (v === 'login') ? location.pathname : location.pathname + '?view=' + v;
            history.replaceState(null, '', url);
        } catch (e) { /* file:// and old browsers */ }

        var first = document.querySelector('#view-' + v + ' input:not([type=hidden])');
        if (first) first.focus();
    }

    // Retained for the role selector above, which is currently commented out.
    function selectRole(role) {
        ['student', 'admin', 'superadmin'].forEach(function (r) {
            var btn = document.getElementById('role-btn-' + r);
            if (!btn) return;
            var active = r === role;
            btn.style.borderColor = active ? 'var(--brand)' : '#E8D5B7';
            btn.style.background  = active ? 'var(--brand)' : '#FFFFFF';
            btn.style.color       = active ? '#FFF8F0' : 'var(--brand)';
        });
        var formRole = document.getElementById('form-role');
        if (formRole) formRole.value = role;
    }
    </script>
    <?php
}, $toast, $loginLandingContent, $view === 'register');
