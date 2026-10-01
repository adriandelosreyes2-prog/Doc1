<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';
$pageTitle = 'Registrar Dashboard';

$db = getDBConnection();
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Dashboard', 'user', 'Admin Dashboard Access');
}

$dashRole = 'admin';
include '../includes/dashboard_page.php';
