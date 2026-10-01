<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
require_once '../includes/archive_page.php';
$pageTitle = 'Archive';

$db = getDBConnection();
ensureArchiveTables($db);

if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Archive', 'accountant', 'Accessed archive & deleted records');
}

handleArchiveAction($db, $user ?? null, 'superadmin');

// Sidebar badge counts everything still archived, across both tabs.
$archivedCount = countArchivedRecords($db, 'document_requests') + countArchivedRecords($db, 'announcements');

include '../includes/layout.php';
renderArchivePage($db);
include '../includes/layout_end.php';
