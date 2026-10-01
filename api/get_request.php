<?php
header('Content-Type: application/json');

require_once '../includes/config.php';
require_once '../includes/auth.php';
requireAnyRole(['admin', 'superadmin'], true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$requestId = $_GET['id'] ?? '';
if ($requestId === '') {
    echo json_encode(['success' => false, 'error' => 'No request ID provided']);
    exit;
}

try {
    $db = getDBConnection();

    $stmt = $db->prepare("SELECT * FROM document_requests WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$requestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$request) {
        echo json_encode(['success' => false, 'error' => 'Request not found']);
        exit;
    }

    if (currentUserRole() === 'superadmin') {
        if (!in_array($request['status'], ['Sent to Accountant', 'On Hold', 'Cleared to Registrar'], true)) {
            echo json_encode(['success' => false, 'error' => 'Request not available for your role']);
            exit;
        }
    }

    echo json_encode([
        'success' => true,
        'request' => $request
    ]);
} catch (Exception $e) {
    error_log('Error in get_request.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Server error']);
}
