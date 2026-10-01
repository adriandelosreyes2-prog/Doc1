<?php
/**
 * Safe document/image upload handling.
 */

function allowedUploadExtensions(): array
{
    return ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'csv'];
}

function allowedUploadMimes(): array
{
    return [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/csv',
        'text/plain',
        'application/csv',
        'application/octet-stream', // some browsers send this for xlsx/docx
    ];
}

function storeSafeUpload(array $file, string $destinationDir, array $allowedExt = [], int $maxBytes = 10485760): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'filename' => '', 'skipped' => true];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload failed.'];
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        return ['ok' => false, 'error' => 'The file is too large (max ' . round($maxBytes / 1048576, 1) . ' MB).'];
    }

    $originalName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExt = $allowedExt ?: allowedUploadExtensions();
    if ($ext === '' || !in_array($ext, $allowedExt, true)) {
        return ['ok' => false, 'error' => 'That file type is not allowed.'];
    }

    // Anything that can carry other files inside it is refused as well: a ZIP
    // hides what is really being uploaded until it is opened.
    $blockedExt = ['php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'js', 'html', 'htm', 'shtml', 'cgi', 'pl', 'py', 'sh', 'bat', 'cmd',
                   'zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'iso', 'cab', 'jar', 'msi', 'apk', 'dmg'];
    if (in_array($ext, $blockedExt, true)) {
        return ['ok' => false, 'error' => 'That file type is not allowed.'];
    }

    $tmp = $file['tmp_name'] ?? '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: '';
    if ($mime && !in_array($mime, allowedUploadMimes(), true)) {
        $imageOk = str_starts_with($mime, 'image/') && in_array($ext, ['jpg', 'jpeg', 'png'], true);
        if (!$imageOk) {
            return ['ok' => false, 'error' => 'The file content does not match an allowed document type.'];
        }
    }

    if (!is_dir($destinationDir) && !mkdir($destinationDir, 0755, true) && !is_dir($destinationDir)) {
        return ['ok' => false, 'error' => 'Unable to prepare the upload folder.'];
    }

    $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($originalName, PATHINFO_FILENAME));
    $safeBase = substr($safeBase !== '' ? $safeBase : 'file', 0, 80);
    $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . $safeBase . '.' . $ext;
    $target = rtrim($destinationDir, '/\\') . DIRECTORY_SEPARATOR . $storedName;

    if (!move_uploaded_file($tmp, $target)) {
        return ['ok' => false, 'error' => 'Unable to save the uploaded file.'];
    }

    return ['ok' => true, 'filename' => $storedName, 'path' => $target];
}
