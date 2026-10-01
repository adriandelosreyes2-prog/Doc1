<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';

$templates = [
    'cog' => 'SCHAI CERTIFICATE OF COMPLETION.docx',
    'gmo' => 'SCHAI GOOD MORAL CERT.docx',
];
$kind = (string) ($_GET['kind'] ?? '');
if (!isset($templates[$kind])) {
    http_response_code(404);
    exit('Template not found.');
}

$templateDirectory = realpath(__DIR__ . '/../templates');
$templatePath = $templateDirectory ? realpath($templateDirectory . DIRECTORY_SEPARATOR . $templates[$kind]) : false;
if (!$templatePath || !$templateDirectory || !str_starts_with($templatePath, $templateDirectory . DIRECTORY_SEPARATOR) || !is_file($templatePath)) {
    http_response_code(404);
    exit('Template not found.');
}

try {
    ini_set('display_errors', '0');
    $temporaryPdf = tempnam(sys_get_temp_dir(), 'documate_template_');
    if ($temporaryPdf === false) throw new RuntimeException('Unable to create a temporary preview file.');
    @unlink($temporaryPdf);

    $powershell = getenv('WINDIR') ? getenv('WINDIR') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe' : 'powershell.exe';
    $script = __DIR__ . '\\wps_export_pdf.ps1';
    $command = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script)
        . ' -InputPath ' . escapeshellarg($templatePath) . ' -OutputPath ' . escapeshellarg($temporaryPdf) . ' 2>&1';
    exec($command, $output, $exitCode);
    if ($exitCode !== 0 || !is_file($temporaryPdf) || filesize($temporaryPdf) < 1000) {
        throw new RuntimeException('WPS Office could not export the template. ' . implode(' ', $output));
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="certificate-template-' . $kind . '.pdf"');
    header('Content-Length: ' . filesize($temporaryPdf));
    header('Cache-Control: private, no-store');
    readfile($temporaryPdf);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Certificate template preview error: ' . $e->getMessage());
    echo 'Unable to preview this template.';
} finally {
    if (isset($temporaryPdf) && is_file($temporaryPdf)) @unlink($temporaryPdf);
}