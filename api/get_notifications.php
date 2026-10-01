<?php
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once '../includes/config.php';
require_once '../includes/auth.php';
requireLogin(true);

$user = currentUser();
$role = $user['role'] ?? '';

try {
    $db = getDBConnection();
    ensureHelpTables($db);
    ensureUserSettingsTable($db);
    
    // Handle student notifications
    if ($role === 'student') {
        $userId = (int)$user['id'];
        
        // Announcements follow their own setting when they are sent, so they
        // still show here when request updates are switched off.
        $showRequestUpdates = userWantsNotification($db, $userId, 'notify_request_updates') ? 1 : 0;
        
        $stmt = $db->prepare("
            SELECT 
                n.id, 
                n.title, 
                n.message, 
                n.type,
                hr.subject as help_subject,
                hr.message as help_request,
                hr.response as help_reply,
                CASE WHEN n.type = 'help_reply' THEN NULL ELSE n.request_id END as related_id,
                CASE WHEN n.type = 'help_reply' THEN 'help' WHEN n.type = 'announcement' THEN 'announcement' ELSE 'request' END as related_type,
                n.created_at, 
                n.is_read 
            FROM notifications n
            LEFT JOIN help_requests hr ON n.type = 'help_reply' AND hr.id = n.request_id
            WHERE n.user_id = ? AND (? = 1 OR n.type = 'announcement')
            ORDER BY n.created_at DESC 
            LIMIT 20
        ");
        $stmt->execute([$userId, $showRequestUpdates]);
        $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $stmt = $db->prepare("
            SELECT COUNT(*) as unread_count 
            FROM notifications 
            WHERE user_id = ? AND is_read = 0 AND (? = 1 OR type = 'announcement')
        ");
        $stmt->execute([$userId, $showRequestUpdates]);
        $unread = $stmt->fetch(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'notifications' => $notifications,
            'unread_count' => $unread['unread_count'] ?? 0,
            'user_role' => $role
        ]);
        exit;
    }
    
    if (!in_array($role, ['admin', 'superadmin'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
    
    $db->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        message TEXT,
        type VARCHAR(50) DEFAULT 'info',
        related_id VARCHAR(100),
        related_type VARCHAR(100),
        is_read TINYINT(1) DEFAULT 0,
        role VARCHAR(50) DEFAULT 'admin',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (is_read, role),
        INDEX (created_at)
    )");
    
    if ($role === 'admin') {
        $stmt = $db->prepare("
            SELECT id, title, message, type, related_id, related_type, created_at, is_read 
            FROM admin_notifications 
            WHERE role = 'admin' OR role = 'all'
            ORDER BY created_at DESC 
            LIMIT 20
        ");
        $stmt->execute();
    } else {
        $stmt = $db->prepare("
            SELECT id, title, message, type, related_id, related_type, created_at, is_read 
            FROM admin_notifications 
            WHERE role = 'superadmin' OR role = 'all'
            ORDER BY created_at DESC 
            LIMIT 20
        ");
        $stmt->execute();
    }
    
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $staffUserId = (int) ($user['id'] ?? 0);
    if ($staffUserId > 0 && !userWantsNotification($db, $staffUserId, 'notify_staff_requests')) {
        $notifications = array_values(array_filter($notifications, function ($n) {
            return ($n['type'] ?? '') !== 'request_new';
        }));
    }
    
    if ($role === 'admin') {
        $stmt = $db->prepare("
            SELECT COUNT(*) as unread_count 
            FROM admin_notifications 
            WHERE (role = 'admin' OR role = 'all') AND is_read = 0
        ");
        $stmt->execute();
    } else {
        $stmt = $db->prepare("
            SELECT COUNT(*) as unread_count 
            FROM admin_notifications 
            WHERE (role = 'superadmin' OR role = 'all') AND is_read = 0
        ");
        $stmt->execute();
    }
    
    $unread = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($staffUserId > 0 && !userWantsNotification($db, $staffUserId, 'notify_staff_requests')) {
        $unreadCount = count(array_filter($notifications, fn($n) => empty($n['is_read'])));
    } else {
        $unreadCount = (int) ($unread['unread_count'] ?? 0);
    }

    $helpStmt = $db->prepare("SELECT hr.id, hr.subject, hr.message, hr.created_at, CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) AS student_name, u.email, us.avatar_color, CASE WHEN hrr.user_id IS NULL THEN 0 ELSE 1 END AS is_seen FROM help_requests hr LEFT JOIN users u ON u.id = hr.student_id LEFT JOIN user_settings us ON us.user_id = hr.student_id LEFT JOIN help_request_reads hrr ON hrr.request_id = hr.id AND hrr.user_id = ? WHERE hr.status = 'pending' ORDER BY hr.created_at DESC LIMIT 20");
    $helpStmt->execute([(int) ($user['id'] ?? 0)]);
    $helpRequests = $helpStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($helpRequests as &$helpRow) {
        $helpRow['avatar_color'] = avatarColorFor($helpRow['avatar_color'] ?? null);
    }
    unset($helpRow);
    
    echo json_encode([
        'success' => true,
        'notifications' => $notifications,
        'unread_count' => $unreadCount,
        'help_requests' => $helpRequests,
        'help_unread_count' => count(array_filter($helpRequests, fn($request) => empty($request['is_seen']))),
        'user_role' => $role
    ]);
} catch (Exception $e) {
    error_log('get_notifications: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to load notifications']);
}
