<?php
header('Content-Type: application/json');

require_once '../includes/config.php';
require_once '../includes/auth.php';
requireLogin(true);
requireCsrf(true);

$user = currentUser();
if (!in_array($user['role'] ?? '', ['admin', 'superadmin'], true)) {
    denyAccess(true);
}

try {
    $db = getDBConnection();
    ensureHelpTables($db);
    $requestIds = $_POST['request_ids'] ?? [];
    if (!is_array($requestIds)) {
        $requestIds = [$requestIds];
    }
    $stmt = $db->prepare('INSERT INTO help_request_reads (user_id, request_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE seen_at = CURRENT_TIMESTAMP');
    foreach ($requestIds as $requestId) {
        $requestId = (int) $requestId;
        if ($requestId > 0) {
            $stmt->execute([(int) $user['id'], $requestId]);
        }
    }
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to mark help requests as seen']);
}