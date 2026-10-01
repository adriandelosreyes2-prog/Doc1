<?php
// ============================================================
//  Documate — Email Verification
// ============================================================
//  Two ways in: the one-click link from the email (which signs the
//  student straight into their dashboard), or the 6-digit code.
// ============================================================

require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/auth_page.php';

$error   = '';
$success = '';
$badCode = false;

$pendingEmail = (string) ($_SESSION['pending_verification_email'] ?? '');

if (!empty($_SESSION['verification_notice'])) {
    $success = $_SESSION['verification_notice'];
    unset($_SESSION['verification_notice']);
}

try {
    $db = getDBConnection();
    ensureUsersEmailVerifiedColumn($db);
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

/**
 * Mark the account verified, sign the student in, and send them to their dashboard.
 */
function completeVerification(PDO $db, int $userId, int $tokenId): void
{
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $userData = $stmt->fetch();

    if (!$userData) {
        return;
    }

    $db->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = ? AND email_verified_at IS NULL')->execute([$userId]);
    consumeEmailToken($db, $tokenId);

    $userData['email_verified_at'] = date('Y-m-d H:i:s');

    unset($_SESSION['pending_verification_email'], $_SESSION['verification_notice']);

    establishUserSession($userData);
    registerActiveSession($db, $userId);

    $fullName = trim($userData['first_name'] . ' ' . $userData['last_name']);
    addLog($db, $fullName, $userData['role'], 'Email verified', 'login', $userData['email']);
    sendWelcomeEmail($db, $userData);

    header('Location: ' . roleDashboardUrl($userData['role']));
    exit;
}

// ── One-click link from the email ─────────────────────────
if ($db && isset($_GET['token'])) {
    $row = findEmailTokenByToken($db, (string) $_GET['token'], EMAIL_TOKEN_VERIFY);

    if ($row) {
        completeVerification($db, (int) $row['user_id'], (int) $row['id']);
    }

    $success = '';
    $error = 'That verification link is invalid or has expired. Enter your email below and we will send a new one.';
}

// ── Code entry / resend ───────────────────────────────────
if ($db && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'code';
    $email  = trim($_POST['email'] ?? $pendingEmail);

    if (!verifyCsrfToken()) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter the email address you registered with.';
    } elseif ($action === 'resend') {
        $pendingEmail = $email;
        $_SESSION['pending_verification_email'] = $email;

        $stmt = $db->prepare('SELECT id, email, first_name, last_name, email_verified_at FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $account = $stmt->fetch();

        // Same answer either way — the form must not reveal who has an account.
        $success = 'If that email needs verifying, a new link and code are on their way.';

        if ($account && empty($account['email_verified_at'])) {
            $wait = emailResendCooldownRemaining($db, (int) $account['id'], EMAIL_TOKEN_VERIFY);
            if ($wait > 0) {
                $success = '';
                $error = 'Please wait ' . $wait . ' more second' . ($wait === 1 ? '' : 's') . ' before requesting another email.';
            } else {
                $sent = sendVerificationEmail($db, $account);
                if (!$sent['ok']) {
                    $success = '';
                    $error = 'We could not send the email right now. Please try again shortly.';
                }
            }
        }
    } else {
        $pendingEmail = $email;
        $_SESSION['pending_verification_email'] = $email;

        $result = findEmailTokenByCode($db, $email, submittedCode(), EMAIL_TOKEN_VERIFY);
        if ($result['row']) {
            completeVerification($db, (int) $result['row']['user_id'], (int) $result['row']['id']);
        }
        $success = '';
        $error = $result['error'];
        $badCode = true;
    }
}

$hours = max(1, (int) round(EMAIL_VERIFY_TTL / 3600));

$toast = null;
if ($error !== '') {
    $toast = ['type' => 'error', 'text' => $error];
} elseif ($success !== '') {
    $toast = ['type' => 'success', 'text' => $success];
}

renderAuthPage('Documate — Verify your email', function () use ($pendingEmail, $hours, $badCode) {
    ?>
    <div class="auth-eyebrow">Almost there</div>
    <h1 class="auth-title">Check your email</h1>
    <p class="auth-sub">
      <?php if ($pendingEmail !== ''): ?>
        We sent a verification link and a 6-digit code to <strong><?= htmlspecialchars($pendingEmail) ?></strong>.
        Tap the link in the email and you will land in your dashboard already signed in — or enter the code here.
      <?php else: ?>
        Enter the email you registered with, along with the 6-digit code we sent you.
      <?php endif; ?>
    </p>

    <form method="POST" class="space-y-4">
      <?= csrfField() ?>
      <!-- Default action; the Resend button overrides it because it is later in the form. -->
      <input type="hidden" name="action" value="code">

      <div<?= $pendingEmail !== '' ? ' hidden' : '' ?>>
        <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Email Address</label>
        <div class="relative">
          <svg class="absolute left-3 top-1/2 -translate-y-1/2" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
          <input type="email" name="email" class="form-input pl-9" placeholder="Enter your email"
                 value="<?= htmlspecialchars($pendingEmail, ENT_QUOTES, 'UTF-8') ?>" required>
        </div>
      </div>

      <div>
        <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Verification Code</label>
        <?= str_replace('class="otp-grid"', 'class="otp-grid' . ($badCode ? ' is-wrong' : '') . '"', renderOtpInput()) ?>
        <p class="text-xs mt-2" style="color:#9B7A82">Expires <?= $hours ?> hour<?= $hours === 1 ? '' : 's' ?> after it is sent.</p>
      </div>

      <button type="submit" class="btn-primary w-full justify-center py-3">Verify My Account</button>

      <div class="auth-divider">or</div>

      <p class="text-sm text-center" style="color:#7A5C62">
        Didn't get the email?
        <button type="submit" name="action" value="resend" formnovalidate class="auth-link">Send it again</button>
      </p>
    </form>

    <?= otpInputScript() ?>

    <p class="auth-foot">
      <a href="<?= APP_BASE ?>/index.php" class="auth-link">Back to login</a>
    </p>
    <?php
}, $toast);
