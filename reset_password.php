<?php
// ============================================================
//  Documate — Password Reset
// ============================================================
//  Stage 1: confirm identity with the emailed link or 6-digit code.
//  Stage 2: choose a new password. Changing it bumps security_version,
//  which signs the account out of every other device.
// ============================================================

require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/auth_page.php';

$error    = '';
$success  = '';
$stage    = 'confirm';   // 'confirm' → enter code, 'choose' → set new password
$badCode  = false;       // shakes the code boxes

$resetEmail = (string) ($_SESSION['reset_sent_to'] ?? '');

if (!empty($_GET['sent'])) {
    $success = 'If an account with that email exists, a password reset link has been sent.';
}

try {
    $db = getDBConnection();
    ensureUsersSecurityVersionColumn($db);
} catch (Exception $e) {
    $db = null;
    $error = 'The system is unavailable right now. Please try again in a moment.';
}

/** The six boxes post as code_digit[]; JS also mirrors them into `code`. */
function submittedCode(): string
{
    $code = (string) ($_POST['code'] ?? '');
    if ($code === '' && !empty($_POST['code_digit']) && is_array($_POST['code_digit'])) {
        $code = implode('', array_map('strval', $_POST['code_digit']));
    }
    return preg_replace('/\D/', '', $code);
}

/** Hand the browser a short-lived, single-purpose pass to the "choose password" step. */
function grantResetStage(array $row): void
{
    $_SESSION['pw_reset'] = [
        'token_id' => (int) $row['id'],
        'user_id'  => (int) $row['user_id'],
        'email'    => (string) $row['email'],
        'granted'  => time(),
    ];
}

function activeResetGrant(): ?array
{
    $grant = $_SESSION['pw_reset'] ?? null;
    if (!is_array($grant)) {
        return null;
    }
    // The grant itself times out, even if the token has longer to live.
    if (time() - (int) $grant['granted'] > 900) {
        unset($_SESSION['pw_reset']);
        return null;
    }
    return $grant;
}

// ── Link from the email ───────────────────────────────────
if ($db && isset($_GET['token'])) {
    $row = findEmailTokenByToken($db, (string) $_GET['token'], EMAIL_TOKEN_RESET);

    if ($row) {
        grantResetStage($row);
        $stage = 'choose';
        $resetEmail = (string) $row['email'];
        $success = '';
    } else {
        $error = 'That reset link is invalid or has expired. Request a new one below.';
    }
}

// ── Form submissions ──────────────────────────────────────
if ($db && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'code';

    if (!verifyCsrfToken()) {
        $error = 'Invalid security token. Please refresh and try again.';

    } elseif ($action === 'code') {
        $email = trim($_POST['email'] ?? $resetEmail);
        $resetEmail = $email;

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter the email address on your account.';
        } else {
            $result = findEmailTokenByCode($db, $email, submittedCode(), EMAIL_TOKEN_RESET);
            if ($result['row']) {
                grantResetStage($result['row']);
                $stage = 'choose';
            } else {
                $error = $result['error'];
                $badCode = true;
            }
        }

    } elseif ($action === 'resend') {
        $email = trim($_POST['email'] ?? $resetEmail);
        $resetEmail = $email;
        $success = 'If an account with that email exists, a new reset link has been sent.';

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = $db->prepare('SELECT id, email, first_name, last_name, status FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            $account = $stmt->fetch();

            if ($account && strtolower((string) ($account['status'] ?? 'active')) === 'active') {
                $wait = emailResendCooldownRemaining($db, (int) $account['id'], EMAIL_TOKEN_RESET);
                if ($wait > 0) {
                    $success = '';
                    $error = 'Please wait ' . $wait . ' more second' . ($wait === 1 ? '' : 's') . ' before requesting another email.';
                } else {
                    sendPasswordResetEmail($db, $account);
                }
            }
        }

    } elseif ($action === 'choose') {
        $grant = activeResetGrant();
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['password_confirm'] ?? '');

        if (!$grant) {
            $error = 'Your reset session expired. Request a new link and try again.';
        } elseif (!validatePasswordStrength($password)) {
            $stage = 'choose';
            $resetEmail = $grant['email'];
            $error = 'Password must be at least 6 characters and contain a capital letter and a number.';
        } elseif ($password !== $confirm) {
            $stage = 'choose';
            $resetEmail = $grant['email'];
            $error = 'The two passwords do not match.';
        } else {
            // Re-check the token so a stale grant cannot outlive a consumed token.
            $stmt = $db->prepare('SELECT * FROM email_tokens WHERE id = ? AND purpose = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
            $stmt->execute([$grant['token_id'], EMAIL_TOKEN_RESET]);
            $row = $stmt->fetch();

            if (!$row) {
                unset($_SESSION['pw_reset']);
                $error = 'That reset request is no longer valid. Request a new link and try again.';
            } else {
                $update = $db->prepare('UPDATE users SET password = ?, security_version = security_version + 1 WHERE id = ?');
                $update->execute([password_hash($password, PASSWORD_DEFAULT), $grant['user_id']]);

                consumeEmailToken($db, (int) $row['id']);
                unset($_SESSION['pw_reset'], $_SESSION['reset_sent_to']);

                $stmt = $db->prepare('SELECT id, email, first_name, last_name, role FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([$grant['user_id']]);
                $account = $stmt->fetch() ?: [];

                if ($account) {
                    $fullName = trim($account['first_name'] . ' ' . $account['last_name']);
                    addLog($db, $fullName, $account['role'], 'Password reset', 'login', $account['email']);
                    sendPasswordChangedEmail($account);
                }

                $_SESSION['registration_success'] = 'Your password has been updated. You can now sign in.';
                header('Location: ' . APP_BASE . '/index.php');
                exit;
            }
        }
    }
}

// A refresh on the choose step should keep showing the choose step.
if ($stage === 'confirm' && activeResetGrant() && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sent'])) {
    $stage = 'choose';
}

$minutes = max(1, (int) round(PASSWORD_RESET_TTL / 60));

$toast = null;
if ($error !== '') {
    $toast = ['type' => 'error', 'text' => $error];
} elseif ($success !== '') {
    $toast = ['type' => 'success', 'text' => $success];
}

renderAuthPage('Documate — Reset your password', function () use ($stage, $resetEmail, $minutes, $badCode) {
    ?>
    <?= authSteps(['Confirm', 'New password'], $stage === 'choose' ? 1 : 0) ?>

    <?php if ($stage === 'choose'): ?>
      <div class="auth-eyebrow">Step 2 of 2</div>
      <h1 class="auth-title">Choose a new password</h1>
      <p class="auth-sub">
        Identity confirmed<?= $resetEmail !== '' ? ' for <strong>' . htmlspecialchars($resetEmail) . '</strong>' : '' ?>.
        Pick something you have not used before.
      </p>
    <?php else: ?>
      <div class="auth-eyebrow">Step 1 of 2</div>
      <h1 class="auth-title">Check your email</h1>
      <p class="auth-sub">
        <?php if ($resetEmail !== ''): ?>
          We sent a reset link and a 6-digit code to <strong><?= htmlspecialchars($resetEmail) ?></strong>.
          Tap the link in the email, or enter the code here.
        <?php else: ?>
          Enter the email on your account along with the 6-digit code we sent you.
        <?php endif; ?>
      </p>
    <?php endif; ?>

    <?php if ($stage === 'choose'): ?>

      <form method="POST" class="space-y-4">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="choose">

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">New Password</label>
          <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            <input type="password" name="password" id="pw-new" class="form-input pl-9 pr-10" placeholder="Create a strong password" required>
            <button type="button" onclick="const i=document.getElementById('pw-new');i.type=i.type==='password'?'text':'password'" class="absolute right-3 top-1/2 -translate-y-1/2" aria-label="Show password">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </div>
          <div class="pw-rules">
            <?= passwordRule('len', 'At least 6 characters') ?>
            <?= passwordRule('cap', 'One capital letter') ?>
            <?= passwordRule('num', 'One number') ?>
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Confirm New Password</label>
          <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            <input type="password" name="password_confirm" class="form-input pl-9" placeholder="Re-type your new password" required>
          </div>
        </div>

        <button type="submit" class="btn-primary w-full justify-center py-3">Update Password</button>
      </form>

      <p class="auth-foot">Saving signs you out of every other device where this account is open.</p>
      <?= passwordRulesScript('pw-new') ?>

    <?php else: ?>

      <form method="POST" class="space-y-4">
        <?= csrfField() ?>
        <!-- Default action; the Resend button overrides it because it is later in the form. -->
        <input type="hidden" name="action" value="code">

        <div<?= $resetEmail !== '' ? ' hidden' : '' ?>>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
          <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
            <input type="email" name="email" class="form-input pl-9" placeholder="Enter your email"
                   value="<?= htmlspecialchars($resetEmail, ENT_QUOTES, 'UTF-8') ?>" required>
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Reset Code</label>
          <?= str_replace('class="otp-grid"', 'class="otp-grid' . ($badCode ? ' is-wrong' : '') . '"', renderOtpInput()) ?>
          <p class="text-xs mt-2" style="color:#9B7A82">Expires <?= $minutes ?> minutes after it is sent.</p>
        </div>

        <button type="submit" class="btn-primary w-full justify-center py-3">Continue</button>

        <div class="auth-divider">or</div>

        <p class="text-sm text-center" style="color:#7A5C62">
          Didn't get the email?
          <button type="submit" name="action" value="resend" formnovalidate class="auth-link">Send it again</button>
        </p>
      </form>

      <?= otpInputScript() ?>

    <?php endif; ?>

    <p class="auth-foot">
      <a href="<?= APP_BASE ?>/index.php" class="auth-link">Back to login</a>
    </p>
    <?php
}, $toast);
