<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$user = $user ?? currentUser();
$db = getDBConnection();
ensureHelpTables($db);
$returnTo = trim((string) ($_POST['return_to'] ?? ''));
$defaultReturnTo = APP_BASE . '/student/dashboard.php';
if ($returnTo === '' || !str_starts_with($returnTo, APP_BASE . '/') || str_contains($returnTo, "\r") || str_contains($returnTo, "\n")) {
    $returnTo = $defaultReturnTo;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_request') {
    requireCsrf();
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $message = trim((string) ($_POST['message'] ?? ''));
    if ($subject === '' || $message === '') {
        $_SESSION['message'] = 'Please enter a subject and describe your problem.';
        $_SESSION['message_type'] = 'error';
    } elseif (mb_strlen($subject) > 255 || mb_strlen($message) > 5000) {
        $_SESSION['message'] = 'Please shorten your question and try again.';
        $_SESSION['message_type'] = 'error';
    } else {
        $stmt = $db->prepare('INSERT INTO help_requests (student_id, subject, message) VALUES (?, ?, ?)');
        $stmt->execute([(int) $user['id'], $subject, $message]);
        $_SESSION['message'] = "Your question was sent. The Registrar's Office will reply in your notifications.";
        $_SESSION['message_type'] = 'success';
    }
}

header('Location: ' . $returnTo);
exit;
