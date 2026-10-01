<?php
header('Content-Type: application/json');

require_once '../includes/config.php';
require_once '../includes/auth.php';
requireLogin(true);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$user = currentUser();
$role = $user['role'] ?? '';
$notificationId = $_POST['notification_id'] ?? null;

if (!$notificationId) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing notification_id']);
    exit;
}

try {
    $db = getDBConnection();

    if ($role === 'student') {
        $userId = (int)$user['id'];
        $stmt = $db->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE id = ? AND user_id = ?
        ");
        $stmt->execute([$notificationId, $userId]);
        echo json_encode(['success' => true]);
        exit;
    }

    if (!in_array($role, ['admin', 'superadmin'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }

    $stmt = $db->prepare("
        UPDATE admin_notifications
        SET is_read = 1
        WHERE id = ? AND (role = ? OR role = 'all')
    ");
    $stmt->execute([$notificationId, $role]);

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    error_log('mark_notification_read: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to update notification']);
}
