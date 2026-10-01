<?php
header('Content-Type: application/json');

require_once '../includes/config.php';
require_once '../includes/onboarding.php';
require_once '../includes/auth.php';
requireLogin(true);
requireCsrf(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$user = currentUser();
$action = $_POST['action'] ?? '';
$version = (int) ($_POST['version'] ?? 0);
$allowedActions = ['complete' => 'completed', 'skip' => 'skipped'];

if (!$user || empty($user['id']) || !isset($allowedActions[$action]) || $version !== ONBOARDING_TOUR_VERSION) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid onboarding update']);
    exit;
}

try {
    $db = getDBConnection();
    ensureOnboardingTable($db);
    $stmt = $db->prepare("INSERT INTO user_onboarding (user_id, tour_key, tour_version, status)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE tour_version = VALUES(tour_version), status = VALUES(status), updated_at = CURRENT_TIMESTAMP");
    $stmt->execute([
        (int) $user['id'],
        ($user['role'] ?? 'student') . '-dashboard',
        ONBOARDING_TOUR_VERSION,
        $allowedActions[$action],
    ]);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('Unable to save onboarding status: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to save onboarding status']);
}