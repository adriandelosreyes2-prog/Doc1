<?php
// ============================================================
//  Documate — Email Verification & Password Reset Tokens
// ============================================================
//  Every request creates one row holding a hashed long link token
//  and a hashed 6-digit code. Either one can be redeemed; both die
//  together the moment the row is consumed.
// ============================================================

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';

const EMAIL_TOKEN_VERIFY = 'verify';
const EMAIL_TOKEN_RESET  = 'reset';
const EMAIL_CODE_MAX_ATTEMPTS = 6;

function ensureEmailTokensTable(PDO $db): void
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS email_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            email VARCHAR(255) NOT NULL,
            purpose ENUM('verify', 'reset') NOT NULL,
            token_hash CHAR(64) NOT NULL,
            code_hash CHAR(64) NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_email_tokens_token (token_hash),
            INDEX idx_email_tokens_lookup (email, purpose, used_at),
            INDEX idx_email_tokens_user (user_id, purpose)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {
        error_log('Email token table setup error: ' . $e->getMessage());
    }
}

function ensureUsersEmailVerifiedColumn(PDO $db): void
{
    try {
        $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'email_verified_at'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL DEFAULT NULL AFTER status");
            // Accounts that already existed keep working — only new sign-ups must verify.
            $db->exec("UPDATE users SET email_verified_at = COALESCE(joined, NOW()) WHERE email_verified_at IS NULL");
        }
    } catch (Exception $e) {
        // Keep older installations usable if the optional migration cannot run.
    }
}

function hashEmailToken(string $value): string
{
    return hash('sha256', $value);
}

/**
 * Issue a fresh link token + 6-digit code, retiring any earlier unused ones.
 *
 * @return array{token:string, code:string, expires_at:string}
 */
function createEmailToken(PDO $db, int $userId, string $email, string $purpose): array
{
    ensureEmailTokensTable($db);

    $ttl = $purpose === EMAIL_TOKEN_RESET ? (int) PASSWORD_RESET_TTL : (int) EMAIL_VERIFY_TTL;

    $retire = $db->prepare('UPDATE email_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL');
    $retire->execute([$userId, $purpose]);

    $token     = bin2hex(random_bytes(32));
    $code      = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

    $stmt = $db->prepare('INSERT INTO email_tokens (user_id, email, purpose, token_hash, code_hash, expires_at) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $email, $purpose, hashEmailToken($token), hashEmailToken($code), $expiresAt]);

    return ['token' => $token, 'code' => $code, 'expires_at' => $expiresAt];
}

/** Seconds since the newest live token of this purpose, or null if there is none. */
function secondsSinceLastEmailToken(PDO $db, int $userId, string $purpose): ?int
{
    ensureEmailTokensTable($db);
    $stmt = $db->prepare('SELECT created_at FROM email_tokens WHERE user_id = ? AND purpose = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$userId, $purpose]);
    $createdAt = $stmt->fetchColumn();
    if ($createdAt === false) {
        return null;
    }
    return max(0, time() - strtotime((string) $createdAt));
}

function emailResendCooldownRemaining(PDO $db, int $userId, string $purpose): int
{
    $elapsed = secondsSinceLastEmailToken($db, $userId, $purpose);
    if ($elapsed === null) {
        return 0;
    }
    return max(0, (int) EMAIL_RESEND_COOLDOWN - $elapsed);
}

/** Look up a live token row by its raw link token. */
function findEmailTokenByToken(PDO $db, string $token, string $purpose): ?array
{
    ensureEmailTokensTable($db);
    if ($token === '' || !ctype_xdigit($token)) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM email_tokens WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
    $stmt->execute([hashEmailToken($token), $purpose]);
    return $stmt->fetch() ?: null;
}

/**
 * Look up a live token row by the 6-digit code for a given address.
 * Wrong guesses count against the row and burn it after too many.
 *
 * @return array{row:?array, error:string}
 */
function findEmailTokenByCode(PDO $db, string $email, string $code, string $purpose): array
{
    ensureEmailTokensTable($db);
    $code = preg_replace('/\D/', '', $code);

    if (strlen($code) !== 6) {
        return ['row' => null, 'error' => 'Enter the 6-digit code from your email.'];
    }

    $stmt = $db->prepare('SELECT * FROM email_tokens WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
    $stmt->execute([$email, $purpose]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['row' => null, 'error' => 'That code is no longer valid. Request a new one.'];
    }

    if (strtotime((string) $row['expires_at']) <= time()) {
        return ['row' => null, 'error' => 'That code has expired. Request a new one.'];
    }

    if ((int) $row['attempts'] >= EMAIL_CODE_MAX_ATTEMPTS) {
        $db->prepare('UPDATE email_tokens SET used_at = NOW() WHERE id = ?')->execute([$row['id']]);
        return ['row' => null, 'error' => 'Too many incorrect codes. Request a new one.'];
    }

    if (!hash_equals((string) $row['code_hash'], hashEmailToken($code))) {
        $db->prepare('UPDATE email_tokens SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $left = EMAIL_CODE_MAX_ATTEMPTS - ((int) $row['attempts'] + 1);
        return ['row' => null, 'error' => 'Incorrect code.' . ($left > 0 ? " {$left} attempt" . ($left === 1 ? '' : 's') . ' left.' : '')];
    }

    return ['row' => $row, 'error' => ''];
}

function consumeEmailToken(PDO $db, int $tokenId): void
{
    $db->prepare('UPDATE email_tokens SET used_at = NOW() WHERE id = ?')->execute([$tokenId]);
}

function emailDisplayName(array $user): string
{
    $name = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
    return $name !== '' ? $name : 'there';
}

// ── High-level senders ─────────────────────────────────────

/**
 * Issue a verification token and email the link + code.
 *
 * @return array{ok:bool, error:string}
 */
function sendVerificationEmail(PDO $db, array $user): array
{
    $email = (string) $user['email'];
    $name  = emailDisplayName($user);
    $ttl   = (int) EMAIL_VERIFY_TTL;

    $issued = createEmailToken($db, (int) $user['id'], $email, EMAIL_TOKEN_VERIFY);
    $link   = appUrl('verify.php') . '?token=' . urlencode($issued['token']);

    return sendAppEmail(
        $email,
        $name,
        'Verify your Documate account',
        verificationEmailHtml($name, $link, $issued['code'], $ttl),
        verificationEmailText($name, $link, $issued['code'], $ttl)
    );
}

/**
 * Issue a password-reset token and email the link + code.
 *
 * @return array{ok:bool, error:string}
 */
function sendPasswordResetEmail(PDO $db, array $user): array
{
    $email = (string) $user['email'];
    $name  = emailDisplayName($user);
    $ttl   = (int) PASSWORD_RESET_TTL;

    $issued = createEmailToken($db, (int) $user['id'], $email, EMAIL_TOKEN_RESET);
    $link   = appUrl('reset_password.php') . '?token=' . urlencode($issued['token']);

    return sendAppEmail(
        $email,
        $name,
        'Reset your Documate password',
        passwordResetEmailHtml($name, $link, $issued['code'], $ttl),
        passwordResetEmailText($name, $link, $issued['code'], $ttl)
    );
}

function sendWelcomeEmail(PDO $db, array $user): void
{
    $name = emailDisplayName($user);
    sendAppEmail(
        (string) $user['email'],
        $name,
        'Welcome to Documate',
        welcomeEmailHtml($name, appUrl('student/dashboard.php'))
    );
}

function sendPasswordChangedEmail(array $user): void
{
    $name = emailDisplayName($user);
    sendAppEmail(
        (string) $user['email'],
        $name,
        'Your Documate password was changed',
        passwordChangedEmailHtml($name, appUrl('index.php'))
    );
}
