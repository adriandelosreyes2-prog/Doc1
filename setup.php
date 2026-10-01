<?php
/**
 * Documate — first-time installer.
 *
 * Open this page once, on a fresh copy of the system, to create the database
 * and the first Registrar account. Every other table the system needs is
 * created by the application itself the first time a page that uses it loads.
 *
 * It refuses to run again once an account exists, so it cannot be used to
 * reset a live system or to plant an account. Delete it after installing if
 * you prefer — the system does not use it at any other time.
 */

require_once __DIR__ . '/includes/config.php';

$step = 'form';
$errors = [];
$notes = [];

/** Connect to MySQL without naming a database, so the database can be created. */
function installerServerConnection(): PDO
{
    return new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

/** True once the system has at least one staff account — it is then installed. */
function installerAlreadyDone(): bool
{
    try {
        $db = getDBConnection();
        $count = $db->query("SELECT COUNT(*) FROM users WHERE role IN ('admin', 'superadmin')")->fetchColumn();
        return (int) $count > 0;
    } catch (Throwable $e) {
        return false;   // no database or no users table yet
    }
}

$installed = installerAlreadyDone();

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName  = trim((string) ($_POST['last_name'] ?? ''));
    $email     = trim((string) ($_POST['email'] ?? ''));
    $password  = (string) ($_POST['password'] ?? '');
    $confirm   = (string) ($_POST['confirm'] ?? '');

    if ($firstName === '' || $lastName === '') $errors[] = 'Enter the first and last name of the Registrar account.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
    if (strlen($password) < 10)                  $errors[] = 'Use a password of at least 10 characters.';
    if ($password !== $confirm)                  $errors[] = 'The two passwords do not match.';

    if (!$errors) {
        try {
            $server = installerServerConnection();
            $server->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $notes[] = 'Database `' . DB_NAME . '` is ready.';

            $db = getDBConnection();
            $db->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    first_name VARCHAR(100) NOT NULL,
                    last_name VARCHAR(100) NOT NULL,
                    middle_name VARCHAR(100) NULL,
                    email VARCHAR(255) NOT NULL UNIQUE,
                    password VARCHAR(255) NOT NULL,
                    role ENUM('student', 'admin', 'superadmin') NOT NULL,
                    studentId VARCHAR(20) NULL,
                    academic_year VARCHAR(50) NULL,
                    course VARCHAR(100) NULL,
                    year VARCHAR(20) NULL,
                    department VARCHAR(100) NULL,
                    status ENUM('active', 'inactive') DEFAULT 'active',
                    email_verified_at DATETIME NULL,
                    security_version INT UNSIGNED NOT NULL DEFAULT 0,
                    profile_picture VARCHAR(255) NULL,
                    joined DATE NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $db->exec("
                CREATE TABLE IF NOT EXISTS document_requests (
                    id VARCHAR(20) PRIMARY KEY,
                    student VARCHAR(255) NOT NULL,
                    studentId VARCHAR(20) NOT NULL,
                    type VARCHAR(100) NOT NULL,
                    purpose VARCHAR(100) NOT NULL,
                    date DATE DEFAULT (CURRENT_DATE),
                    status VARCHAR(50) NOT NULL DEFAULT 'Pending',
                    copies INT DEFAULT 1,
                    course VARCHAR(100) NULL,
                    school_year VARCHAR(50) NULL,
                    adviser VARCHAR(255) NULL,
                    remarks TEXT NULL,
                    uploaded_file VARCHAR(255) NULL,
                    accountantCleared BOOLEAN DEFAULT FALSE,
                    deleted_at TIMESTAMP NULL DEFAULT NULL,
                    archived_by INT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $db->exec("
                CREATE TABLE IF NOT EXISTS announcements (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    title VARCHAR(255) NOT NULL,
                    body TEXT NOT NULL,
                    target VARCHAR(100) NOT NULL,
                    pinned BOOLEAN DEFAULT FALSE,
                    author VARCHAR(100) NOT NULL,
                    is_read BOOLEAN DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    expires_at TIMESTAMP NULL DEFAULT NULL,
                    deleted_at TIMESTAMP NULL DEFAULT NULL,
                    archived_by INT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $db->exec("
                CREATE TABLE IF NOT EXISTS notifications (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    request_id VARCHAR(20) NULL,
                    type VARCHAR(50) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    is_read BOOLEAN DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_user_read (user_id, is_read),
                    INDEX idx_request (request_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $db->exec("
                CREATE TABLE IF NOT EXISTS logs (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user VARCHAR(255) NOT NULL,
                    role VARCHAR(50) NOT NULL,
                    action VARCHAR(255) NOT NULL,
                    details TEXT NULL,
                    type VARCHAR(50) NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $notes[] = 'Core tables created. The rest are created by the system as it runs.';

            // The one account the school starts with. No default password exists
            // anywhere in this file — it is the one typed on this form.
            $stmt = $db->prepare("INSERT INTO users (first_name, last_name, email, password, role, department, status, email_verified_at, joined)
                                  VALUES (?, ?, ?, ?, 'admin', ?, 'active', NOW(), CURRENT_DATE)");
            $stmt->execute([$firstName, $lastName, $email, password_hash($password, PASSWORD_DEFAULT), "Registrar's Office"]);
            $notes[] = 'Registrar account created for ' . htmlspecialchars($email) . '.';

            // Seed the document catalogue and the other lookup tables.
            ensureDocumentTypesTable($db);
            $notes[] = 'Document catalogue prepared.';

            $step = 'done';
        } catch (Throwable $e) {
            error_log('Installer: ' . $e->getMessage());
            $errors[] = 'Setup could not finish: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Install Documate</title>
<style>
  :root { --brand:#800020; --ink:#3D0010; --cream:#FFF8F0; --sand:#E8D5B7; }
  * { box-sizing:border-box; margin:0; }
  body { font-family:-apple-system, 'Segoe UI', Roboto, sans-serif; background:var(--cream); color:var(--ink);
         min-height:100vh; display:flex; align-items:center; justify-content:center; padding:2rem 1rem; }
  .card { width:100%; max-width:34rem; background:#FFFFFF; border:1px solid var(--sand); border-radius:1rem;
          padding:1.75rem; box-shadow:0 10px 30px rgba(61,0,16,.06); }
  h1 { font-size:1.15rem; }
  .sub { margin-top:.35rem; font-size:.85rem; color:#7A5C62; line-height:1.5; }
  label { display:block; margin-top:.9rem; font-size:.8rem; font-weight:600; }
  input { width:100%; margin-top:.3rem; padding:.55rem .7rem; border:1px solid var(--sand); border-radius:.55rem;
          font-size:.9rem; background:#FFFDFA; color:var(--ink); }
  input:focus { outline:2px solid rgba(128,0,32,.25); border-color:var(--brand); }
  .row { display:flex; gap:.75rem; }
  .row > div { flex:1; min-width:0; }
  button { margin-top:1.25rem; width:100%; padding:.65rem; border:0; border-radius:.6rem;
           background:var(--brand); color:var(--cream); font-size:.9rem; font-weight:600; cursor:pointer; }
  button:hover { background:#6B0F1A; }
  .msg { margin-top:1rem; padding:.7rem .85rem; border-radius:.6rem; font-size:.82rem; line-height:1.5; }
  .bad { background:#FEE2E2; color:#991B1B; }
  .good { background:#DCFCE7; color:#065F46; }
  .note { background:#FFF8F0; border:1px solid var(--sand); color:#5A4044; }
  ul { margin:.4rem 0 0 1.1rem; font-size:.82rem; line-height:1.6; }
  a { color:var(--brand); font-weight:600; }
  code { background:#FFF8F0; padding:.1rem .3rem; border-radius:.3rem; font-size:.8rem; }
</style>
</head>
<body>
<div class="card">

<?php if ($installed): ?>
  <h1>Documate is already installed</h1>
  <p class="sub">A staff account already exists, so this installer will not run again. That is deliberate:
     it means nobody can use this page to reset the system or add an account to it.</p>
  <div class="msg note">To add more staff, sign in and use <strong>Manage Users</strong>.
     You can safely delete <code>setup.php</code> from the server.</div>
  <p class="sub" style="margin-top:1rem"><a href="index.php">Go to the sign-in page</a></p>

<?php elseif ($step === 'done'): ?>
  <h1>Setup complete</h1>
  <p class="sub">Documate is ready to use.</p>
  <div class="msg good">
    <ul><?php foreach ($notes as $note): ?><li><?= $note ?></li><?php endforeach; ?></ul>
  </div>
  <div class="msg note"><strong>Do this now:</strong> delete <code>setup.php</code> from the server,
     then sign in and create the Accountant account under Manage Users.</div>
  <p class="sub" style="margin-top:1rem"><a href="index.php">Go to the sign-in page</a></p>

<?php else: ?>
  <h1>Install Documate</h1>
  <p class="sub">This creates the database and the first Registrar account. It runs once —
     after that this page turns itself off.</p>

  <?php if ($errors): ?>
  <div class="msg bad"><ul><?php foreach ($errors as $error): ?><li><?= htmlspecialchars($error) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <form method="POST">
    <div class="row">
      <div>
        <label for="first_name">First name</label>
        <input id="first_name" name="first_name" required value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>">
      </div>
      <div>
        <label for="last_name">Last name</label>
        <input id="last_name" name="last_name" required value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>">
      </div>
    </div>
    <label for="email">Email address</label>
    <input id="email" name="email" type="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">

    <label for="password">Password <span style="font-weight:400;color:#7A5C62">(at least 10 characters)</span></label>
    <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password">

    <label for="confirm">Repeat the password</label>
    <input id="confirm" name="confirm" type="password" required minlength="10" autocomplete="new-password">

    <button type="submit">Create the database and this account</button>
  </form>
<?php endif; ?>

</div>
</body>
</html>
