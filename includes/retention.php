<?php
// ============================================================
//  Documate — Archive retention & backups
// ============================================================
//  Archived records are kept for two years counted from the day
//  they were archived. After that they are written to a backup
//  ZIP, the ZIP is read back and checked, and only then are the
//  records removed from the database.
//
//  Nothing here deletes anything that is not inside a verified
//  backup first.
// ============================================================

const RETENTION_YEARS = 2;

/** Where backups are written. Both folders are closed to the web server. */
function retentionBackupDir(string $kind = 'archive'): string {
    $base = dirname(__DIR__) . '/backups';
    $dir  = $base . '/' . ($kind === 'database' ? 'database' : 'archive');
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    // Apache must never serve these files; the deny file is written once.
    $guard = $base . '/.htaccess';
    if (is_dir($base) && !is_file($guard)) {
        file_put_contents($guard, "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    return $dir;
}

/** The two tables the archive holds, and how to read them. */
function retentionTables(): array {
    return [
        'document_requests' => [
            'label'   => 'Document requests',
            'select'  => 'id, student, studentId, type, purpose, copies, status, remarks, accountantCleared, uploaded_file, date, deleted_at',
            'headers' => ['Request ID', 'Student', 'LRN', 'Document', 'Purpose', 'Copies', 'Status', 'Remarks', 'Cleared by accountant', 'Attached file', 'Date filed', 'Date archived'],
            'file'    => 'uploaded_file',
        ],
        'announcements' => [
            'label'   => 'Announcements',
            'select'  => 'id, title, body, target, author, created_at, deleted_at',
            'headers' => ['ID', 'Title', 'Message', 'Audience', 'Author', 'Created', 'Date archived'],
            'file'    => null,
        ],
    ];
}

/** The cut-off date: anything archived on or before this is past its two years. */
function retentionCutoff(): string {
    return date('Y-m-d H:i:s', strtotime('-' . RETENTION_YEARS . ' years'));
}

function retentionEnsureTable(PDO $db): void {
    static $ready = false;
    if ($ready) return;
    $ready = true;
    $db->exec("CREATE TABLE IF NOT EXISTS retention_runs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        finished_at TIMESTAMP NULL DEFAULT NULL,
        source VARCHAR(20) NOT NULL DEFAULT 'manual',
        records_removed INT NOT NULL DEFAULT 0,
        files_saved INT NOT NULL DEFAULT 0,
        backup_file VARCHAR(255) NULL,
        backup_hash CHAR(64) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'ok',
        message TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Rows past their two years, per table. */
function retentionDueRecords(PDO $db, int $limitPerTable = 0): array {
    $cutoff = retentionCutoff();
    $due = [];
    foreach (retentionTables() as $table => $spec) {
        try {
            $sql = "SELECT {$spec['select']} FROM $table WHERE deleted_at IS NOT NULL AND deleted_at <= ? ORDER BY deleted_at ASC";
            if ($limitPerTable > 0) $sql .= ' LIMIT ' . $limitPerTable;
            $stmt = $db->prepare($sql);
            $stmt->execute([$cutoff]);
            $due[$table] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('Retention read of ' . $table . ': ' . $e->getMessage());
            $due[$table] = [];
        }
    }
    return $due;
}

/** How many records are waiting, per table plus a total. */
function retentionDueCounts(PDO $db): array {
    $cutoff = retentionCutoff();
    $counts = ['total' => 0];
    foreach (retentionTables() as $table => $spec) {
        try {
            $stmt = $db->prepare("SELECT COUNT(*) FROM $table WHERE deleted_at IS NOT NULL AND deleted_at <= ?");
            $stmt->execute([$cutoff]);
            $counts[$table] = (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $counts[$table] = 0;
        }
        $counts['total'] += $counts[$table];
    }
    return $counts;
}

/** The date an archived record is due to be removed. */
function retentionDueDate(string $archivedAt): string {
    return date('M j, Y', strtotime($archivedAt . ' +' . RETENTION_YEARS . ' years'));
}

/** One CSV sheet, Excel-friendly: UTF-8 BOM and no cell that Excel reads as a formula. */
function retentionCsv(array $headers, array $rows): string {
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, $headers);
    foreach ($rows as $row) {
        fputcsv($handle, array_map(static function ($value) {
            $value = (string) $value;
            return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
        }, array_values($row)));
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return $csv;
}

/**
 * Back up everything past its two years and then delete it.
 *
 * The ZIP is closed, re-opened and every entry checked against the checksum
 * written into its manifest. If any check fails nothing is deleted.
 *
 * @param string $source 'manual', 'scheduled' or 'safety-net'
 * @return array ['status' => ok|nothing|failed, 'records' => int, 'files' => int, 'backup' => string, 'message' => string]
 */
function retentionRunCleanup(PDO $db, ?array $user = null, string $source = 'manual'): array {
    retentionEnsureTable($db);

    $due = retentionDueRecords($db);
    $records = array_sum(array_map('count', $due));
    if ($records === 0) {
        return ['status' => 'nothing', 'records' => 0, 'files' => 0, 'backup' => '', 'message' => 'Nothing has reached ' . RETENTION_YEARS . ' years yet.'];
    }

    if (!class_exists('ZipArchive')) {
        return ['status' => 'failed', 'records' => 0, 'files' => 0, 'backup' => '',
                'message' => 'PHP cannot write ZIP files on this server (the zip extension is off), so nothing was deleted.'];
    }

    // Two backups taken in the same second must not overwrite each other.
    $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(2));
    $name = 'archive_' . $stamp . '.zip';
    $path = retentionBackupDir('archive') . '/' . $name;

    $uploadDir = dirname(__DIR__) . '/student/uploads';
    $entries = [];   // published name => contents (for checking afterwards)
    $savedFiles = [];

    foreach (retentionTables() as $table => $spec) {
        if (!$due[$table]) continue;
        $entries[$table . '.csv'] = retentionCsv($spec['headers'], $due[$table]);
        if ($spec['file']) {
            foreach ($due[$table] as $row) {
                $file = trim((string) ($row[$spec['file']] ?? ''));
                if ($file === '') continue;
                $full = $uploadDir . '/' . basename($file);
                if (!is_file($full)) continue;
                $entries['files/' . basename($file)] = file_get_contents($full);
                $savedFiles[basename($file)] = $full;
            }
        }
    }

    $manifest = [
        'created_at'      => date('c'),
        'created_by'      => $user['name'] ?? 'Scheduled job',
        'source'          => $source,
        'retention_years' => RETENTION_YEARS,
        'cutoff'          => retentionCutoff(),
        'records'         => array_map('count', $due),
        'files'           => count($savedFiles),
        'contents'        => [],
    ];
    foreach ($entries as $entryName => $contents) {
        $manifest['contents'][$entryName] = ['bytes' => strlen($contents), 'sha256' => hash('sha256', $contents)];
    }
    $entries['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return retentionRecordRun($db, $source, 0, 0, null, null, 'failed', 'The backup file could not be created, so nothing was deleted.');
    }
    foreach ($entries as $entryName => $contents) {
        $zip->addFromString($entryName, $contents);
    }
    $zip->close();

    // Read the finished file back before anything is deleted.
    $check = retentionVerifyBackup($path);
    if ($check !== true) {
        @unlink($path);
        return retentionRecordRun($db, $source, 0, 0, null, null, 'failed', $check . ' Nothing was deleted.');
    }

    // The backup is good, so the records can go.
    $removed = 0;
    try {
        $db->beginTransaction();
        foreach (retentionTables() as $table => $spec) {
            foreach ($due[$table] as $row) {
                $stmt = $db->prepare("DELETE FROM $table WHERE id = ?");
                $stmt->execute([$row['id']]);
                $removed += $stmt->rowCount();
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return retentionRecordRun($db, $source, 0, 0, $name, hash_file('sha256', $path), 'failed',
            'The records could not be deleted: ' . $e->getMessage() . ' The backup was kept.');
    }

    // Attached files go only after their request row is gone and no other
    // request still points at the same file.
    $filesRemoved = 0;
    foreach ($savedFiles as $fileName => $full) {
        try {
            $stmt = $db->prepare('SELECT COUNT(*) FROM document_requests WHERE uploaded_file = ?');
            $stmt->execute([$fileName]);
            if ((int) $stmt->fetchColumn() === 0 && is_file($full) && unlink($full)) $filesRemoved++;
        } catch (Throwable $e) {
            error_log('Retention file delete: ' . $e->getMessage());
        }
    }

    if ($user) {
        addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Ran Archive Cleanup',
            ($user['role'] ?? '') === 'superadmin' ? 'accountant' : 'admin',
            $removed . ' records older than ' . RETENTION_YEARS . ' years were backed up to ' . $name . ' and removed');
    }

    return retentionRecordRun($db, $source, $removed, $filesRemoved, $name, hash_file('sha256', $path), 'ok',
        $removed . ' records were backed up and removed.');
}

/** Open a finished backup and check every entry against its manifest. */
function retentionVerifyBackup(string $path) {
    if (!is_file($path)) return 'The backup file was not written.';
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return 'The backup file could not be re-opened for checking.';

    $manifestRaw = $zip->getFromName('manifest.json');
    if ($manifestRaw === false) { $zip->close(); return 'The backup has no manifest.'; }
    $manifest = json_decode($manifestRaw, true);
    if (!is_array($manifest) || empty($manifest['contents'])) { $zip->close(); return 'The backup manifest could not be read.'; }

    foreach ($manifest['contents'] as $entryName => $expected) {
        $contents = $zip->getFromName($entryName);
        if ($contents === false) { $zip->close(); return 'The backup is missing ' . $entryName . '.'; }
        if (strlen($contents) !== (int) $expected['bytes'] || hash('sha256', $contents) !== $expected['sha256']) {
            $zip->close();
            return 'The backup copy of ' . $entryName . ' does not match what was written.';
        }
    }
    $zip->close();
    return true;
}

/** Write one line into the run history and hand the same result back. */
function retentionRecordRun(PDO $db, string $source, int $records, int $files, ?string $backup, ?string $hash, string $status, string $message): array {
    retentionEnsureTable($db);
    try {
        $db->prepare('INSERT INTO retention_runs (finished_at, source, records_removed, files_saved, backup_file, backup_hash, status, message)
                      VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$source, $records, $files, $backup, $hash, $status, $message]);
    } catch (Throwable $e) {
        error_log('Retention run log: ' . $e->getMessage());
    }
    return ['status' => $status, 'records' => $records, 'files' => $files, 'backup' => (string) $backup, 'message' => $message];
}

/** The last few runs, newest first. */
function retentionRecentRuns(PDO $db, int $limit = 5): array {
    retentionEnsureTable($db);
    try {
        $stmt = $db->prepare('SELECT * FROM retention_runs ORDER BY id DESC LIMIT ' . max(1, $limit));
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * The safety net. The nightly task does the real work; this only steps in when
 * that task has not run for a week and something is already past its two years.
 */
function retentionSafetyNet(PDO $db, ?array $user = null): ?array {
    try {
        $last = $db->query("SELECT finished_at FROM retention_runs WHERE status = 'ok' ORDER BY id DESC LIMIT 1")->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
    if ($last && strtotime($last) > strtotime('-7 days')) return null;
    if (retentionDueCounts($db)['total'] === 0) return null;
    return retentionRunCleanup($db, $user, 'safety-net');
}

// ── Database backup ─────────────────────────────────────────

/**
 * Write the whole database to a .sql file inside a ZIP: the structure of every
 * table followed by its rows, the way a restore expects to read them.
 */
function retentionBackupDatabase(PDO $db, ?array $user = null, bool $retainCopy = true): array {
    if (!class_exists('ZipArchive')) {
        return ['status' => 'failed', 'message' => 'PHP cannot write ZIP files on this server (the zip extension is off).', 'backup' => ''];
    }

    // Two backups taken in the same second must not overwrite each other.
    $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(2));
    $sql = "-- Documate database backup\n-- Taken " . date('c') . "\n\nSET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n";

    try {
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $create = $db->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM);
            $sql .= "\n-- ── $table ──\nDROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n";

            $rows = $db->query('SELECT * FROM `' . $table . '`');
            foreach ($rows as $row) {
                $values = array_map(static function ($value) use ($db) {
                    return $value === null ? 'NULL' : $db->quote((string) $value);
                }, array_values($row));
                $columns = '`' . implode('`, `', array_keys($row)) . '`';
                $sql .= "INSERT INTO `$table` ($columns) VALUES (" . implode(', ', $values) . ");\n";
            }
        }
        $sql .= "\nSET FOREIGN_KEY_CHECKS=1;\n";
    } catch (Throwable $e) {
        return ['status' => 'failed', 'message' => 'The database could not be read: ' . $e->getMessage(), 'backup' => ''];
    }

    $name = 'database_' . $stamp . '.zip';
    $path = retentionBackupDir('database') . '/' . $name;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['status' => 'failed', 'message' => 'The backup file could not be created.', 'backup' => ''];
    }
    $zip->addFromString('documate_' . $stamp . '.sql', $sql);
    $zip->addFromString('manifest.json', json_encode([
        'created_at' => date('c'),
        'created_by' => $user['name'] ?? 'Scheduled job',
        'tables'     => count($tables),
        'bytes'      => strlen($sql),
        'sha256'     => hash('sha256', $sql),
    ], JSON_PRETTY_PRINT));
    $zip->close();

    // Read it back before calling it a backup.
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return ['status' => 'failed', 'message' => 'The backup could not be re-opened for checking.', 'backup' => ''];
    }
    $storedSql = $zip->getFromName('documate_' . $stamp . '.sql');
    $zip->close();
    if ($storedSql === false || hash('sha256', $storedSql) !== hash('sha256', $sql)) {
        @unlink($path);
        return ['status' => 'failed', 'message' => 'The backup did not read back correctly and was discarded.', 'backup' => ''];
    }

    if ($user) {
        addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Backed Up Database',
            ($user['role'] ?? '') === 'superadmin' ? 'accountant' : 'admin',
            count($tables) . ' tables ' . ($retainCopy ? 'saved to ' : 'prepared for download as ') . $name);
    }

    return ['status' => 'ok', 'backup' => $name, 'tables' => count($tables),
            'message' => $retainCopy ? 'The database was saved to ' . $name . '.' : 'The database backup is ready to download.'];
}

/** Every backup on disk, newest first. */
function retentionBackupList(string $kind = 'archive', int $limit = 10): array {
    $files = glob(retentionBackupDir($kind) . '/*.zip') ?: [];
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    $list = [];
    foreach (array_slice($files, 0, $limit) as $file) {
        $list[] = ['name' => basename($file), 'bytes' => filesize($file), 'time' => filemtime($file)];
    }
    return $list;
}

/** "1.2 MB" */
function retentionSize(int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024)    return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
}

/** Send one backup to the browser. Only files inside the backup folders. */
function retentionSendBackup(string $kind, string $name, bool $deleteAfterSend = false): void {
    $path = retentionBackupDir($kind) . '/' . basename($name);
    if (!is_file($path) || pathinfo($path, PATHINFO_EXTENSION) !== 'zip') {
        http_response_code(404);
        exit('Backup not found.');
    }
    if ($deleteAfterSend) {
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) @unlink($path);
        });
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}
