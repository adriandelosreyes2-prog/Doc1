<?php
// One month of requests for the calendar panel, fetched as the month changes
// so the page never has to carry the whole table.
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once '../includes/config.php';
require_once '../includes/auth.php';
requireLogin(true);

$user = currentUser();
$role = $user['role'] ?? '';
if (!in_array($role, ['admin', 'superadmin'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Not allowed.']);
    exit;
}

$month = (string) ($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = date('Y-m');
}

$from = $month . '-01';
$to = date('Y-m-t', strtotime($from));

try {
    $db = getDBConnection();

    // A request is due processing_days after it was filed; that figure lives in
    // the catalogue, so the due date is derived rather than stored.
    // The two columns carry different collations, hence the explicit CONVERT.
    $sql = "
        SELECT dr.id, dr.student, dr.type, dr.status, DATE(dr.date) AS filed,
               DATE(DATE_ADD(dr.date, INTERVAL COALESCE(dt.processing_days, 3) DAY)) AS due
        FROM document_requests dr
        LEFT JOIN document_types dt
               ON CONVERT(dt.name USING utf8mb4) COLLATE utf8mb4_unicode_ci
                = CONVERT(dr.type USING utf8mb4) COLLATE utf8mb4_unicode_ci
        WHERE dr.deleted_at IS NULL
          AND (
                DATE(dr.date) BETWEEN :from1 AND :to1
                OR DATE(DATE_ADD(dr.date, INTERVAL COALESCE(dt.processing_days, 3) DAY)) BETWEEN :from2 AND :to2
              )
        ORDER BY dr.date DESC, dr.id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute([':from1' => $from, ':to1' => $to, ':from2' => $from, ':to2' => $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // A finished request has no live deadline, whatever its date said.
    $open = ['Claimed', 'Invalid'];
    foreach ($rows as &$row) {
        $row['open'] = !in_array($row['status'], $open, true);
    }
    unset($row);

    echo json_encode([
        'ok' => true,
        'month' => $month,
        'today' => date('Y-m-d'),
        'requests' => $rows,
    ]);
} catch (Throwable $e) {
    error_log('Request calendar API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to load the calendar.']);
}
