<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';
require_once '../vendor/autoload.php';

$requestId = trim((string) ($_GET['request_id'] ?? ''));
$db = getDBConnection();
$stmt = $db->prepare('SELECT generated_file FROM generated_certificates gc JOIN document_requests dr ON dr.id = gc.request_id WHERE gc.request_id = ? AND dr.deleted_at IS NULL LIMIT 1');
$stmt->execute([$requestId]);
$certificate = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$certificate) {
    http_response_code(404);
    exit('Certificate not found.');
}

$filePath = __DIR__ . '/' . ltrim((string) $certificate['generated_file'], '/');
$adminRoot = realpath(__DIR__);
$realFile = realpath($filePath);
if (!$realFile || !$adminRoot || !str_starts_with($realFile, $adminRoot . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    http_response_code(404);
    exit('Certificate file not found.');
}

try {
    ini_set('display_errors', '0');
    $temporaryPdf = tempnam(sys_get_temp_dir(), 'documate_certificate_');
    if ($temporaryPdf === false) {
        throw new RuntimeException('Unable to create a temporary preview file.');
    }
    @unlink($temporaryPdf);
    $powershell = getenv('WINDIR') ? getenv('WINDIR') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe' : 'powershell.exe';
    $script = __DIR__ . '\\wps_export_pdf.ps1';
    $command = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script) . ' -InputPath ' . escapeshellarg($realFile) . ' -OutputPath ' . escapeshellarg($temporaryPdf) . ' 2>&1';
    exec($command, $output, $exitCode);
    if ($exitCode !== 0 || !is_file($temporaryPdf) || filesize($temporaryPdf) < 1000) {
        throw new RuntimeException('WPS Office could not export the certificate. ' . implode(' ', $output));
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="certificate-' . rawurlencode($requestId) . '.pdf"');
    header('Content-Length: ' . filesize($temporaryPdf));
    readfile($temporaryPdf);
    @unlink($temporaryPdf);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Certificate preview error: ' . $e->getMessage());
    echo 'Unable to preview this certificate.';
}
