<?php
// ============================================================
//  Documate — Authentication, sessions, roles, CSRF
// ============================================================

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/config.php';
}

startAuthSession();

/**
 * Start a session with secure cookie flags.
 */
function startAuthSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => APP_BASE . '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function isLoggedIn(): bool
{
    return !empty($_SESSION['user']['id']) && !empty($_SESSION['user']['role']);
}

function currentUser(): ?array
{
    return isLoggedIn() ? $_SESSION['user'] : null;
}

function currentUserRole(): string
{
    return (string) ($_SESSION['user']['role'] ?? '');
}

function roleDashboardUrl(?string $role = null): string
{
    $role = $role ?? currentUserRole();
    return match ($role) {
        'admin' => APP_BASE . '/admin/dashboard.php',
        'superadmin' => APP_BASE . '/superadmin/dashboard.php',
        default => APP_BASE . '/student/dashboard.php',
    };
}

function loginUrl(): string
{
    return APP_BASE . '/index.php';
}

function validatePasswordStrength(string $password): bool
{
    return (bool) preg_match('/[A-Z]/', $password)
        && (bool) preg_match('/[0-9]/', $password)
        && strlen($password) >= 6;
}

function validateStudentIdFormat(string $studentId): bool
{
    $studentId = trim($studentId);
    return $studentId !== '' && preg_match('/^\d{1,12}$/', $studentId) === 1;
}

/**
 * Verify a password against a stored hash, with optional legacy plaintext.
 * Does not rewrite accounts unless the caller rehashes after success.
 */
function verifyStoredPassword(string $password, string $stored): bool
{
    if ($stored === '') {
        return false;
    }
    if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$2b$') || str_starts_with($stored, '$argon2')) {
        return password_verify($password, $stored);
    }
    return hash_equals($stored, $password);
}

function ensureActiveSessionsTable(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS active_sessions (
        session_id VARCHAR(128) PRIMARY KEY,
        user_id INT NOT NULL,
        last_activity DATETIME NOT NULL,
        INDEX idx_active_sessions_user (user_id),
        INDEX idx_active_sessions_activity (last_activity)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * One stable id per sign-in. PHP's session id changes on every regeneration
 * (at login and every 30 minutes), so tracking by it counted one browser many times.
 */
function currentSessionToken(): string
{
    startAuthSession();
    if (empty($_SESSION['session_token']) || !is_string($_SESSION['session_token'])) {
        $_SESSION['session_token'] = 't_' . bin2hex(random_bytes(24));
    }
    return $_SESSION['session_token'];
}

function registerActiveSession(PDO $db, int $userId): void
{
    ensureActiveSessionsTable($db);
    static $legacyCleared = false;
    if (!$legacyCleared) {
        // Rows written before sign-ins had their own token are duplicates; drop them.
        $db->exec("DELETE FROM active_sessions WHERE session_id NOT LIKE 't\\_%'");
        $legacyCleared = true;
    }
    $stmt = $db->prepare('INSERT INTO active_sessions (session_id, user_id, last_activity) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), last_activity = NOW()');
    $stmt->execute([currentSessionToken(), $userId]);
}

function removeActiveSession(PDO $db, ?string $sessionToken = null): void
{
    ensureActiveSessionsTable($db);
    $stmt = $db->prepare('DELETE FROM active_sessions WHERE session_id = ?');
    $stmt->execute([$sessionToken ?? currentSessionToken()]);
}

function countActiveUserSessions(PDO $db, int $userId): int
{
    ensureActiveSessionsTable($db);
    $timeout = (int) SESSION_IDLE_TIMEOUT;
    $db->exec('DELETE FROM active_sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL ' . $timeout . ' SECOND)');
    $stmt = $db->prepare('SELECT COUNT(*) FROM active_sessions WHERE user_id = ?');
    $stmt->execute([$userId]);
    return max(1, (int) $stmt->fetchColumn());
}

function passwordNeedsUpgrade(string $stored): bool
{
    if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$2b$') || str_starts_with($stored, '$argon2')) {
        return password_needs_rehash($stored, PASSWORD_DEFAULT);
    }
    return true;
}

function generateCsrfToken(): string
{
    startAuthSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken(?string $token = null): bool
{
    startAuthSession();
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($expected) || $expected === '') {
        return false;
    }
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    }
    return is_string($token) && hash_equals($expected, $token);
}

function requireCsrf(bool $json = false): void
{
    if (verifyCsrfToken()) {
        return;
    }
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh and try again.']);
        exit;
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Invalid Request</title></head><body>';
    echo '<p>Invalid security token. Please go back, refresh the page, and try again.</p>';
    echo '</body></html>';
    exit;
}

function denyAccess(bool $json = false, int $status = 403): void
{
    if ($json) {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $status === 401 ? 'Unauthorized' : 'Access denied']);
        exit;
    }

    if (!isLoggedIn()) {
        $next = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: ' . loginUrl());
        exit;
    }

    http_response_code($status);
    $dash = htmlspecialchars(roleDashboardUrl(), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>403 — Access Denied</title>';
    echo '<link rel="stylesheet" href="' . htmlspecialchars(APP_BASE, ENT_QUOTES, 'UTF-8') . '/assets/css/style.css"></head>';
    echo '<body style="font-family:system-ui;background:#FFF8F0;color:var(--ink);padding:3rem;text-align:center">';
    echo '<h1>403 — Access Denied</h1>';
    echo '<p>You do not have permission to view this page.</p>';
    echo '<p><a href="' . $dash . '" style="color:var(--brand)">Go to your dashboard</a></p>';
    echo '</body></html>';
    exit;
}

function touchAuthSession(): void
{
    if (!isLoggedIn()) {
        return;
    }
    $now = time();
    $last = (int) ($_SESSION['last_activity'] ?? $now);
    if (defined('SESSION_IDLE_TIMEOUT') && ($now - $last) > SESSION_IDLE_TIMEOUT) {
        logoutUser();
        denyAccess(false, 401);
    }
    try {
        $db = getDBConnection();
        ensureUsersSecurityVersionColumn($db);
        $stmt = $db->prepare('SELECT security_version FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user']['id']]);
        $securityVersion = (int) ($stmt->fetchColumn() ?: 1);
        if (!isset($_SESSION['security_version'])) {
            $_SESSION['security_version'] = $securityVersion;
        } elseif ($_SESSION['security_version'] !== $securityVersion) {
            logoutUser();
            denyAccess(false, 401);
        }
        registerActiveSession($db, (int) $_SESSION['user']['id']);
    } catch (Exception $e) {
        // Keep authentication available if the optional session check cannot run.
    }
    $_SESSION['last_activity'] = $now;

    $lastRegen = (int) ($_SESSION['last_regen'] ?? 0);
    if ($now - $lastRegen > 1800) {
        session_regenerate_id(true);
        $_SESSION['last_regen'] = $now;
    }
}

function requireLogin(bool $json = false): void
{
    startAuthSession();
    if (!isLoggedIn()) {
        denyAccess($json, 401);
    }
    touchAuthSession();
    $GLOBALS['user'] = currentUser();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        requireCsrf($json);
        // Same rule for every form in the system: no emoji, invisible characters or < >.
        enforceCleanInput($json);
    }
}

function requireRole($roles, bool $json = false): void
{
    requireAnyRole((array) $roles, $json);
}

function requireAnyRole(array $roles, bool $json = false): void
{
    requireLogin($json);
    $role = currentUserRole();
    if (!in_array($role, $roles, true)) {
        denyAccess($json, 403);
    }
}

function clientIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return substr($ip, 0, 45);
}

function ensureLoginAttemptsTable(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(255) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email_time (email, attempted_at),
            INDEX idx_ip_time (ip_address, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function tooManyLoginAttempts(PDO $db, string $email): bool
{
    try {
        ensureLoginAttemptsTable($db);
        $window = date('Y-m-d H:i:s', time() - LOGIN_LOCKOUT_SECONDS);
        $stmt = $db->prepare("
            SELECT COUNT(*) AS c FROM login_attempts
            WHERE attempted_at >= ? AND (email = ? OR ip_address = ?)
        ");
        $stmt->execute([$window, $email, clientIp()]);
        $row = $stmt->fetch();
        return (int) ($row['c'] ?? 0) >= LOGIN_MAX_ATTEMPTS;
    } catch (Exception $e) {
        return false;
    }
}

function recordFailedLogin(PDO $db, string $email): void
{
    try {
        ensureLoginAttemptsTable($db);
        $stmt = $db->prepare('INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)');
        $stmt->execute([$email, clientIp()]);
    } catch (Exception $e) {
        // Ignore rate-limit storage failures
    }
}

function clearLoginAttempts(PDO $db, string $email): void
{
    try {
        ensureLoginAttemptsTable($db);
        $stmt = $db->prepare('DELETE FROM login_attempts WHERE email = ? OR ip_address = ?');
        $stmt->execute([$email, clientIp()]);
    } catch (Exception $e) {
        // Ignore
    }
}

/**
 * @return array{ok:bool, error?:string, user?:array, redirect?:string}
 */
function attemptLogin(PDO $db, string $email, string $password): array
{
    ensureUsersAcademicYearColumn($db);
    ensureUsersSecurityVersionColumn($db);
    ensureUsersProfilePictureColumn($db);
    ensureUsersEmailVerifiedColumn($db);
    $email = trim($email);
    $genericError = 'Invalid email or password.';

    if ($email === '' || $password === '') {
        return ['ok' => false, 'error' => $genericError];
    }

    if (tooManyLoginAttempts($db, $email)) {
        return ['ok' => false, 'error' => 'Too many login attempts. Please try again in a few minutes.'];
    }

    try {
        $stmt = $db->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $userData = $stmt->fetch();
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'Unable to sign in right now. Please try again.'];
    }

    if (!$userData || !verifyStoredPassword($password, (string) $userData['password'])) {
        recordFailedLogin($db, $email);
        return ['ok' => false, 'error' => $genericError];
    }

    $status = strtolower((string) ($userData['status'] ?? 'active'));
    if ($status !== '' && $status !== 'active') {
        recordFailedLogin($db, $email);
        return ['ok' => false, 'error' => $genericError];
    }

    // Students must confirm their email address before the first sign-in.
    if (array_key_exists('email_verified_at', $userData) && empty($userData['email_verified_at'])) {
        clearLoginAttempts($db, $email);
        return [
            'ok' => false,
            'error' => 'Please verify your email address before signing in. Check your inbox for the verification link.',
            'unverified' => true,
            'email' => (string) $userData['email'],
        ];
    }

    if (passwordNeedsUpgrade((string) $userData['password'])) {
        try {
            $upd = $db->prepare('UPDATE users SET password = ? WHERE id = ?');
            $upd->execute([password_hash($password, PASSWORD_DEFAULT), $userData['id']]);
        } catch (PDOException $e) {
            // Keep login working even if rehash fails
        }
    }

    clearLoginAttempts($db, $email);
    establishUserSession($userData);

    $fullName = trim($userData['first_name'] . ' ' . ($userData['middle_name'] ? $userData['middle_name'] . ' ' : '') . $userData['last_name']);
    addLog($db, $fullName, $userData['role'], 'Login', 'login', $userData['email']);

    return [
        'ok' => true,
        'user' => $_SESSION['user'],
        'redirect' => roleDashboardUrl($userData['role']),
    ];
}

function establishUserSession(array $userData): void
{
    startAuthSession();
    session_regenerate_id(true);

    // A sign-in in this browser replaces any earlier one, so it is never counted twice.
    try {
        $sessionDb = getDBConnection();
        if (!empty($_SESSION['session_token'])) {
            removeActiveSession($sessionDb, (string) $_SESSION['session_token']);
        }
    } catch (Exception $e) {
        $sessionDb = null;
    }
    unset($_SESSION['session_token']);

    $fullName = trim($userData['first_name'] . ' ' . (($userData['middle_name'] ?? '') ? $userData['middle_name'] . ' ' : '') . $userData['last_name']);

    $_SESSION['user'] = [
        'id' => (int) $userData['id'],
        'name' => $fullName,
        'first_name' => $userData['first_name'],
        'last_name' => $userData['last_name'],
        'middle_name' => $userData['middle_name'] ?? null,
        'email' => $userData['email'],
        'role' => $userData['role'],
        'studentId' => $userData['studentId'] ?? null,
        'academic_year' => $userData['academic_year'] ?? null,
        'department' => $userData['department'] ?? null,
        'profile_picture' => $userData['profile_picture'] ?? null,
    ];
    $_SESSION['last_activity'] = time();
    $_SESSION['last_regen'] = time();
    $_SESSION['security_version'] = (int) ($userData['security_version'] ?? 1);
    $GLOBALS['user'] = $_SESSION['user'];

    if ($sessionDb) {
        try {
            registerActiveSession($sessionDb, (int) $userData['id']);
        } catch (Exception $e) {
            // Session tracking is informational; never block sign-in on it.
        }
    }
}

function logoutUser(): void
{
    startAuthSession();
    if (!empty($_SESSION['user'])) {
        try {
            $db = getDBConnection();
            $user = $_SESSION['user'];
            removeActiveSession($db);
            addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Logout', 'login', $user['email'] ?? '');
        } catch (Exception $e) {
            // Continue logout even if logging fails
        }
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
}

/**
 * Only student/admin/superadmin. Admins cannot assign superadmin.
 */
function sanitizeAssignableRole(string $requestedRole, string $actorRole): ?string
{
    $requestedRole = strtolower(trim($requestedRole));
    $allowed = ['student', 'admin', 'superadmin'];
    if (!in_array($requestedRole, $allowed, true)) {
        return null;
    }
    if ($requestedRole === 'superadmin' && $actorRole !== 'superadmin') {
        return null;
    }
    return $requestedRole;
}

// Legacy support: pages that set $requiredRoles before including this file
if (isset($requiredRoles) && !empty($requiredRoles)) {
    requireAnyRole((array) $requiredRoles);
}
