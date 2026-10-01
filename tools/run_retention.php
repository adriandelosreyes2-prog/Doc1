<?php
/**
 * Nightly archive cleanup, for Windows Task Scheduler.
 *
 *   php C:\xampp\htdocs\Doc1\tools\run_retention.php
 *
 * Backs up everything archived more than two years ago, checks the backup,
 * then removes those records. Options:
 *
 *   --dry-run     only report what would be removed
 *   --database    also take a full database backup
 *
 * Setup and the scheduled-task command are in docs/BACKUP_AND_RETENTION.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script only runs from the command line.\n");
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/retention.php';

$options = $argv ?? [];
$dryRun = in_array('--dry-run', $options, true);
$alsoDatabase = in_array('--database', $options, true);

$stamp = date('Y-m-d H:i:s');
$db = getDBConnection();

$counts = retentionDueCounts($db);
echo "[$stamp] Archived records past " . RETENTION_YEARS . " years: {$counts['total']}",
     " ({$counts['document_requests']} requests, {$counts['announcements']} announcements)\n";

if ($dryRun) {
    foreach (retentionDueRecords($db) as $table => $rows) {
        foreach ($rows as $row) {
            echo "  would remove $table #{$row['id']} archived {$row['deleted_at']}\n";
        }
    }
    echo "[$stamp] Dry run only; nothing was changed.\n";
} else {
    $result = retentionRunCleanup($db, null, 'scheduled');
    echo "[$stamp] {$result['status']}: {$result['message']}",
         $result['backup'] !== '' ? " (backup {$result['backup']})" : '', "\n";
}

if ($alsoDatabase) {
    $backup = retentionBackupDatabase($db, null);
    echo "[$stamp] database backup {$backup['status']}: {$backup['message']}\n";
}

exit(0);
