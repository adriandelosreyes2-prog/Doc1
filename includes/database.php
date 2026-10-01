<?php
// ============================================================
//  Documate — Database Connection
// ============================================================

// Set system timezone (use server's local timezone)
date_default_timezone_set('Asia/Manila'); // Adjust to your timezone

// Database Configuration
$localDatabaseConfig = __DIR__ . '/database_config.php';
if (is_file($localDatabaseConfig)) {
    require_once $localDatabaseConfig;
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'documate');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');

// Database Connection Function
function getDBConnection() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
            // Set MySQL session timezone to match PHP timezone
            $pdo->query("SET time_zone = '+08:00'"); // Manila timezone (UTC+8)
        } catch (PDOException $e) {
            die("Database connection failed: " . $e->getMessage());
        }
    }
    return $pdo;
}

// Test Connection Function
function testDatabaseConnection() {
    try {
        $db = getDBConnection();
        $stmt = $db->query("SELECT 1");
        return $stmt !== false;
    } catch (Exception $e) {
        return false;
    }
}

// ── Email Notification Helper ──────────────────────────────
function sendNotificationEmail($studentEmail, $studentName, $title, $message) {
    // The sender is the school mailbox configured in mail_config.php.
    $subject = '[Documate] ' . $title;
    
    // The portal address comes from the mailer, so the link works wherever
    // the system is installed — not only on the school's own computer.
    $trackerUrl = function_exists('appUrl') ? appUrl('student/tracker.php') : 'student/tracker.php';

    // HTML email template
    $htmlBody = "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; background-color: #FFF8F0; }
            .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; border: 1px solid #E8D5B7; }
            .header { background: linear-gradient(180deg, #5C0016 0%, #800020 100%); color: #FFF8F0; padding: 24px; text-align: center; }
            .header h1 { margin: 0; font-size: 24px; }
            .content { padding: 24px; color: #3D0010; }
            .message { background: #FFF8F0; padding: 16px; border-radius: 8px; border-left: 4px solid #800020; margin: 16px 0; }
            .footer { background: #F5E6CC; padding: 16px; text-align: center; font-size: 12px; color: #7A5C62; }
            .button { display: inline-block; background: #800020; color: #FFF8F0; padding: 10px 20px; border-radius: 6px; text-decoration: none; margin: 16px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>Documate</h1>
                <p style='margin: 8px 0 0 0; opacity: 0.9;'>Document Management System</p>
            </div>
            <div class='content'>
                <p>Hello <strong>" . htmlspecialchars($studentName) . "</strong>,</p>
                <h2 style='color: #800020;'>" . htmlspecialchars($title) . "</h2>
                <div class='message'>
                    " . nl2br(htmlspecialchars($message)) . "
                </div>
                <p>For more details, please visit your Documate dashboard and check the tracker.</p>
                <p>
                    <a href='" . htmlspecialchars($trackerUrl) . "' class='button'>View in Dashboard</a>
                </p>
            </div>
            <div class='footer'>
                <p>This is an automated notification from Documate. Please do not reply to this email.</p>
                <p>&copy; " . date('Y') . " Documate. All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>";
    
    // Plain text version
    $textBody = "Hello " . $studentName . ",\n\n";
    $textBody .= $title . "\n";
    $textBody .= str_repeat("=", strlen($title)) . "\n\n";
    $textBody .= $message . "\n\n";
    $textBody .= "For more details, please visit your Documate dashboard.\n";
    $textBody .= "Visit: " . $trackerUrl . "\n\n";
    $textBody .= "---\n";
    $textBody .= "This is an automated notification from Documate.\n";
    $textBody .= "Please do not reply to this email.";
    
    // Send through the school's mailbox over SMTP, the same path the
    // verification and password-reset messages use.
    //
    // This used to call PHP's mail(), which needs a mail server on the machine
    // itself. XAMPP has none, so every status message to a student failed
    // quietly — the student was told nothing while the request moved along.
    try {
        if (!function_exists('sendAppEmail')) {
            error_log('Notification email skipped: the mailer is not loaded.');
            return false;
        }
        $result = sendAppEmail($studentEmail, $studentName, $subject, $htmlBody, $textBody);
        if (!$result['ok']) {
            error_log('Notification email to ' . $studentEmail . ' failed: ' . $result['error']);
        }
        return $result['ok'];
    } catch (Exception $e) {
        error_log('Email error: ' . $e->getMessage());
        return false;
    }
}
?>