<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
$pageTitle = 'Accountant Dashboard';

$db = getDBConnection();
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Dashboard', 'accountant', 'Superadmin Dashboard Access');
}

$dashRole = 'superadmin';
include '../includes/dashboard_page.php';
