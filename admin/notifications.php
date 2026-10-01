<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';
$pageTitle = 'Notifications';

$db = getDBConnection();

// Log notification view
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Notifications', 'user', 'Checked admin notifications');
}

// ── Helper Functions ───────────────────────────────────────
function timeAgo($datetime) {
    $time = strtotime($datetime);
    $current = time();
    $diff = $current - $time;

    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return 'About ' . floor($diff / 60) . ' minutes ago';
    if ($diff < 86400) return 'About ' . floor($diff / 3600) . ' hours ago';
    if ($diff < 604800) return 'About ' . floor($diff / 86400) . ' days ago';
    
    return date('M d, Y', $time);
}

function getNotifTypeColor($type) {
    $colors = [
        'request_new' => '#FEF3C7',
        'request_update' => '#DBEAFE',
        'request_claim' => '#D1FAE5',
        'alert' => '#FFE4E6',
        'info' => '#F0F0F0',
    ];
    return $colors[$type] ?? '#F0F0F0';
}

function getNotifTypeIcon($type) {
    $icons = [
        'request_new' => '[Request]',
        'request_update' => '[Update]',
        'request_claim' => '[Claimed]',
        'alert' => '[Alert]',
        'info' => '[Info]',
    ];
    return $icons[$type] ?? '[Info]';
}

// ── Notification Actions ───────────────────────────────────
// Handle notification actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    
    if ($action === 'mark_read' && isset($_POST['notif_id'])) {
        $stmt = $db->prepare("UPDATE admin_notifications SET is_read = 1 WHERE id = ?");
        $stmt->execute([$_POST['notif_id']]);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }
    
    if ($action === 'mark_clicked' && isset($_POST['id'])) {
        $stmt = $db->prepare("UPDATE admin_notifications SET is_read = 1 WHERE id = ?");
        $stmt->execute([$_POST['id']]);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }
    
    if ($action === 'mark_all_read') {
        $stmt = $db->prepare("UPDATE admin_notifications SET is_read = 1 WHERE role = 'admin'");
        $stmt->execute();
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }
    
    if ($action === 'delete' && isset($_POST['notif_id'])) {
        $stmt = $db->prepare("DELETE FROM admin_notifications WHERE id = ?");
        $stmt->execute([$_POST['notif_id']]);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }
}

// Create notifications table if not exists
try {
    $db->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        message TEXT,
        type VARCHAR(50) DEFAULT 'info',
        related_id INT,
        related_type VARCHAR(100),
        is_read TINYINT(1) DEFAULT 0,
        role VARCHAR(50) DEFAULT 'admin',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (is_read, role),
        INDEX (created_at)
    )");
} catch (Exception $e) {
    // Table already exists
}

// Fetch notifications
$filter = $_GET['filter'] ?? 'all';
$query = "SELECT * FROM admin_notifications WHERE role = 'admin'";

if ($filter === 'unread') {
    $query .= " AND is_read = 0";
}

$query .= " ORDER BY created_at DESC LIMIT 50";
$stmt = $db->query($query);
$notifications = $stmt->fetchAll();

// Get unread count
$unreadStmt = $db->query("SELECT COUNT(*) as count FROM admin_notifications WHERE role = 'admin' AND is_read = 0");
$unreadCount = $unreadStmt->fetch()['count'];

// Handle AJAX requests
if (isset($_GET['ajax'])) {
    // Return only notification HTML for dropdown
    header('Content-Type: text/html');
    if (!empty($notifications)) {
        foreach ($notifications as $notif) {
            echo '<div data-notif-id="' . $notif['id'] . '" data-request-id="" data-read="' . ($notif['is_read'] ? '1' : '0') . '">';
            echo '<h3>' . htmlspecialchars($notif['title']) . '</h3>';
            echo '<p class="text-sm">' . htmlspecialchars($notif['message'] ?? '') . '</p>';
            echo '<p class="text-xs">' . timeAgo($notif['created_at']) . '</p>';
            echo '</div>';
        }
    }
    exit;
}

include '../includes/layout.php';
?>

<div class="w-full px-4 sm:px-6 lg:px-8 flex flex-col" style="height:calc(100vh - 100px)">
    <!-- Header -->
    <div class="mb-5">
        <h1 class="text-xl font-bold" style="color:var(--ink)">Notifications</h1>
        <p class="text-sm mt-1" style="color:#7A5C62">Manage your document request updates and system alerts</p>
    </div>

    <!-- Toolbar -->
    <div class="flex items-center justify-between mb-5 gap-4">
        <!-- Filter Tabs -->
        <div class="flex gap-2 border-b" style="border-color:#E8D5B7">
            <a href="?filter=all" class="px-4 py-2 text-sm font-medium transition-colors border-b-2" 
               style="<?= $filter === 'all' ? 'color:var(--brand); border-color:var(--brand); font-weight:600' : 'color:#9B7A82; border-color:transparent' ?>">
                All Notifications <?php if ($filter === 'all' && count($notifications) > 0) echo "(" . count($notifications) . ")"; ?>
            </a>
            <a href="?filter=unread" class="px-4 py-2 text-sm font-medium transition-colors border-b-2"
               style="<?= $filter === 'unread' ? 'color:var(--brand); border-color:var(--brand); font-weight:600' : 'color:#9B7A82; border-color:transparent' ?>">
                Unread <?php if ($unreadCount > 0) echo "(" . $unreadCount . ")"; ?>
            </a>
        </div>

        <!-- Mark All as Read Button -->
        <?php if ($unreadCount > 0): ?>
        <button onclick="markAllAsRead()" class="px-4 py-2 rounded-lg text-sm font-medium transition-colors" style="background:var(--brand); color:#FFF8F0">
            ✓ Mark All as Read
        </button>
        <?php endif; ?>
    </div>

    <!-- Notifications List Container -->
    <div class="flex-1 flex flex-col overflow-hidden" style="min-height:0">
        <div class="flex-1 overflow-y-auto space-y-3" style="min-height:0">
        <?php if (!empty($notifications)): ?>
            <?php foreach ($notifications as $notif): ?>
            <div class="bg-white rounded-2xl border p-4 transition-all hover:shadow-md" 
                 style="border-color:<?= $notif['is_read'] ? '#E8D5B7' : 'var(--brand)' ?>; background:<?= $notif['is_read'] ? '#FFFFFF' : '#FFF8F0' ?>"
                 data-notif-id="<?= $notif['id'] ?>">
                
                <div class="flex items-start gap-4">
                    <!-- Icon -->
                    <div class="flex-shrink-0 w-10 h-10 rounded-lg flex items-center justify-center font-bold" 
                         style="background:<?= getNotifTypeColor($notif['type']) ?>; color:var(--ink); font-size:12px">
                        <?= str_replace(['[', ']'], '', getNotifTypeIcon($notif['type'])) ?>
                    </div>

                    <!-- Content -->
                    <div class="flex-1 min-w-0">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex-1">
                                <h3 class="font-semibold" style="color:var(--ink)"><?= htmlspecialchars($notif['title']) ?></h3>
                                <p class="text-sm mt-1" style="color:#7A5C62"><?= htmlspecialchars($notif['message'] ?? '') ?></p>
                            </div>
                            <?php if (!$notif['is_read']): ?>
                            <span class="flex-shrink-0 w-2 h-2 rounded-full mt-1" style="background:var(--brand)"></span>
                            <?php endif; ?>
                        </div>
                        <p class="text-xs mt-2" style="color:#9B7A82"><?= timeAgo($notif['created_at']) ?></p>
                    </div>

                    <!-- Actions -->
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <?php if (!$notif['is_read']): ?>
                        <button onclick="markAsRead(<?= $notif['id'] ?>)" class="p-1.5 rounded-lg hover:bg-[#FFF8F0] transition-colors" title="Mark as read">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2">
                                <polyline points="20 6 9 17 4 12"/></svg>
                        </button>
                        <?php endif; ?>
                        <button onclick="deleteNotif(<?= $notif['id'] ?>)" class="p-1.5 rounded-lg hover:bg-[#FFF8F0] transition-colors" title="Delete">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2">
                                <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </div>
                </div>

                <?php if ($notif['related_type'] === 'request' && $notif['related_id']): ?>
                <div class="mt-3 pt-3" style="border-top:1px solid #E8D5B7">
                    <a href="/Doc1/admin/requests.php?id=<?= $notif['related_id'] ?>" class="inline-flex items-center gap-2 text-sm font-medium transition-colors" style="color:var(--brand)">
                        View Request #<?= $notif['related_id'] ?> →
                    </a>
                </div>
                <?php endif; ?>

            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="bg-white rounded-2xl border p-12 text-center" style="border-color:#E8D5B7">
                <h3 class="text-lg font-semibold mb-1" style="color:var(--ink)">No Notifications</h3>
                <p class="text-sm" style="color:#7A5C62">You're all caught up! Check back later for updates.</p>
            </div>
        <?php endif; ?>
        </div>
    </div>
</div>

<script>
function markAsRead(notifId) {
    const form = new FormData();
    form.append('action', 'mark_read');
    form.append('notif_id', notifId);

    fetch('', {
        method: 'POST',
        body: form
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            const elem = document.querySelector(`[data-notif-id="${notifId}"]`);
            if (elem) {
                elem.style.background = '#FFFFFF';
                elem.style.borderColor = '#E8D5B7';
                elem.querySelector('svg').remove();
            }
            location.reload();
        }
    });
}

function markAllAsRead() {
    const form = new FormData();
    form.append('action', 'mark_all_read');

    fetch('', {
        method: 'POST',
        body: form
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        }
    });
}

function deleteNotif(notifId) {
    if (confirm('Delete this notification?')) {
        const form = new FormData();
        form.append('action', 'delete');
        form.append('notif_id', notifId);

        fetch('', {
            method: 'POST',
            body: form
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                location.reload();
            }
        });
    }
}
</script>

<?php include '../includes/layout_end.php'; ?>
