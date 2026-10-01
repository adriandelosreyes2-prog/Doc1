<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';
$user = $user ?? currentUser();
include '../includes/help_page.php';
