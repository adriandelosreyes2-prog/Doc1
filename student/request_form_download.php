<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';

// The form the student just generated is remembered in their own session, so
// there is no guessable id in the URL and nobody can fetch someone else's form.
$generated = $_SESSION['request_form'] ?? null;
if (!is_array($generated) || empty($generated['file'])) {
    http_response_code(404);
    exit('No generated request form to download.');
}

$filePath   = __DIR__ . '/' . ltrim((string) $generated['file'], '/');
$outputRoot = realpath(__DIR__ . '/generated');
$realFile   = realpath($filePath);

// Confine the read to the generated-forms folder even though the path came
// from our own session.
if (!$realFile || !$outputRoot || !str_starts_with($realFile, $outputRoot . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    http_response_code(404);
    exit('Request form file not found.');
}

$refNo = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($generated['ref'] ?? 'request-form'));

header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="request-form-' . $refNo . '.docx"');
header('Content-Length: ' . filesize($realFile));
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($realFile);
