<?php
require_once '../includes/config.php';
$requiredRoles = ['superadmin'];
require_once '../includes/auth.php';

// Ensure user is loaded from auth
$currentUser = $user ?? $_SESSION['user'] ?? [];

$pageTitle = 'Manage Users';
$success = '';
$error = '';
$users = [];

try {
    $db = getDBConnection();
    ensureUsersAcademicYearColumn($db);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_user') {
            $firstName = trim($_POST['firstName'] ?? '');
            $lastName = trim($_POST['lastName'] ?? '');
            $middleName = trim($_POST['middleName'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = sanitizeAssignableRole($_POST['role'] ?? 'student', $currentUser['role'] ?? '');
            if ($role === null) {
                $_SESSION['message'] = 'You are not allowed to assign that role.';
                $_SESSION['message_type'] = 'error';
                header('Location: users.php');
                exit;
            }
            $studentId = trim($_POST['studentId'] ?? '');
            $academicYear = trim($_POST['academic_year'] ?? '');
            $department = trim($_POST['department'] ?? '');
            $status = 'active';

            if ($firstName === '' || $lastName === '' || $email === '') {
                $_SESSION['message'] = 'First name, last name, and email are required.';
                $_SESSION['message_type'] = 'error';
                header('Location: users.php');
                exit;
            }
            if ($role === 'student' && !validateStudentIdFormat($studentId)) {
              $_SESSION['message'] = 'LRN must be up to 12 digits.';
                $_SESSION['message_type'] = 'error';
                header('Location: users.php');
                exit;
            } else {
                $stmt = $db->prepare('INSERT INTO users (first_name, last_name, middle_name, email, password, role, studentId, academic_year, department, status, joined, email_verified_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
                $stmt->execute([
                    $firstName,
                    $lastName,
                    $middleName !== '' ? $middleName : null,
                    $email,
                    password_hash('password', PASSWORD_DEFAULT),
                    $role,
                    $studentId !== '' ? $studentId : null,
                    $academicYear,
                    $department !== '' ? $department : null,
                    $status,
                    date('Y-m-d'),
                ]);
                // Log user creation
                addLog($db, $currentUser['name'], $currentUser['role'], 'Created User Account', 'admin', $email . ' - Role: ' . $role);
                $_SESSION['message'] = 'User created successfully. The default password is "password".';
                $_SESSION['message_type'] = 'success';
                header('Location: users.php');
                exit;
            }
        } elseif ($action === 'edit_user') {
            $id = $_POST['id'] ?? '';
            $firstName = trim($_POST['firstName'] ?? '');
            $lastName = trim($_POST['lastName'] ?? '');
            $middleName = trim($_POST['middleName'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = sanitizeAssignableRole($_POST['role'] ?? 'student', $currentUser['role'] ?? '');
            if ($role === null) {
                $_SESSION['message'] = 'You are not allowed to assign that role.';
                $_SESSION['message_type'] = 'error';
                header('Location: users.php');
                exit;
            }
            $studentId = trim($_POST['studentId'] ?? '');
            $academicYear = trim($_POST['academic_year'] ?? '');
            $department = trim($_POST['department'] ?? '');
            $status = $_POST['status'] ?? 'active';

            if ($id === '' || $firstName === '' || $lastName === '' || $email === '') {
                $_SESSION['message'] = 'All required fields must be provided.';
                $_SESSION['message_type'] = 'error';
            } elseif ($role === 'student' && !validateStudentIdFormat($studentId)) {
              $_SESSION['message'] = 'LRN must be up to 12 digits.';
                $_SESSION['message_type'] = 'error';
            } else {
                if ($id == $currentUser['id']) {
                    // Allow editing own account but not deleting it here.
                }
                $stmt = $db->prepare('UPDATE users SET first_name = ?, last_name = ?, middle_name = ?, email = ?, role = ?, studentId = ?, academic_year = ?, department = ?, status = ? WHERE id = ?');
                $stmt->execute([
                    $firstName,
                    $lastName,
                    $middleName !== '' ? $middleName : null,
                    $email,
                    $role,
                    $studentId !== '' ? $studentId : null,
                    $academicYear,
                    $department !== '' ? $department : null,
                    $status,
                    $id,
                ]);
                // Log user update
                addLog($db, $currentUser['name'], $currentUser['role'], 'Updated User Account', 'admin', $email . ' - ID: ' . $id);
                $_SESSION['message'] = 'User updated successfully.';
                $_SESSION['message_type'] = 'success';
            }
            header('Location: users.php');
            exit;
        }
    }

} catch (PDOException $e) {
    $error = 'Database error. Please try again later.';
}

$viewerRole = $currentUser["role"] ?? "superadmin";
include __DIR__ . '/../includes/users_page.php';
