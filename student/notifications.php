<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$pageTitle = 'Notifications';

// Initialize variables
$user = $user ?? null;

try {
    $db = getDBConnection();
    if (!isset($user)) {
        throw new Exception('User not authenticated');
    }
    $userId = (int)$user['id'];

    // Log notification view
    if (isset($user)) {
        addLog($db, $user['name'], $user['role'], 'Viewed Notifications', 'user', 'Checked notifications');
    }

    // Ensure announcement read history storage exists.
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS announcement_reads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            announcement_id INT NOT NULL,
            user_id INT NOT NULL,
            is_read TINYINT(1) DEFAULT 0,
            read_at TIMESTAMP NULL,
            UNIQUE KEY announcement_user_unique (announcement_id, user_id)
        )");
    } catch (PDOException $migrationError) {
        // Optional migration; continue if it fails.
    }

    // Handle AJAX requests to mark as read when user clicks
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        if ($_POST['action'] === 'mark_clicked' && !empty($_POST['id'])) {
            $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            $stmt->execute([(int)$_POST['id'], $userId]);
            // Log notification marked as read
            if (isset($user)) {
                addLog($db, $user['name'], $user['role'], 'Marked Notification as Read', 'user', 'Notification ID: ' . $_POST['id']);
            }
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit;
        }
    }

    $stmt = $db->prepare("
        SELECT
            n.type,
            n.id,
            n.title,
            n.message,
            n.created_at,
            n.is_read,
            0 as pinned,
            hr.subject AS help_subject,
            hr.message AS help_request,
            hr.response AS help_reply,
            CASE WHEN n.type = 'help_reply' THEN NULL ELSE n.request_id END AS request_id
        FROM notifications n
        LEFT JOIN help_requests hr ON n.type = 'help_reply' AND hr.id = n.request_id
        WHERE n.user_id = ?
        ORDER BY n.created_at DESC
        LIMIT 20
    ");
    $stmt->execute([$userId]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $notifications = [];
}

// Handle AJAX requests for dropdown
if (isset($_GET['ajax'])) {
    // Return only notification HTML for dropdown
    header('Content-Type: text/html');
    if (!empty($notifications)) {
        foreach ($notifications as $notif) {
            echo '<div data-notif-id="' . $notif['id'] . '" data-notif-type="' . htmlspecialchars($notif['type'] ?? 'notification') . '" data-request-id="' . htmlspecialchars($notif['request_id'] ?? '') . '" data-read="' . ($notif['is_read'] ? '1' : '0') . '">';
            echo '<h3>' . htmlspecialchars($notif['title']) . '</h3>';
            echo '<p class="text-sm">' . htmlspecialchars($notif['message'] ?? '') . '</p>';
            echo '<p class="text-xs">' . timeAgo($notif['created_at']) . '</p>';
            echo '</div>';
        }
    }
    exit;
}

include '../includes/layout.php';

$notifIconMap = [
    'announcement' => ['bg'=>'#DBEAFE','color'=>'#1E40AF','icon'=>'📢'],
    'status_update' => ['bg'=>'#D1FAE5','color'=>'#065F46','icon'=>'✓'],
    'request_submitted' => ['bg'=>'#DBEAFE','color'=>'#1E40AF','icon'=>'📄'],
    'certificate_ready' => ['bg'=>'#F5E6CC','color'=>'var(--brand)','icon'=>'🎓'],
    'warning' => ['bg'=>'#FEF3C7','color'=>'#92400E','icon'=>'⚠'],
    'info' => ['bg'=>'#DBEAFE','color'=>'#1E40AF','icon'=>'ℹ'],
    'pinned'  => ['bg'=>'#FFF8F0','color'=>'var(--brand)','icon'=>'📌'],
];
?>

<div class="w-full px-4 sm:px-6 lg:px-8 flex flex-col" style="height:calc(100vh - 100px)">
  <!-- Header -->
  <div class="mb-5">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Notifications</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Click on any notification to view details in your tracker</p>
  </div>

  <!-- Notifications List Container -->
  <div class="flex-1 flex flex-col overflow-hidden" style="min-height:0">
    <div class="flex-1 overflow-y-auto space-y-3" style="min-height:0">
    <?php if (empty($notifications)): ?>
    <div class="text-center py-12 bg-white rounded-2xl border" style="border-color:#E8D5B7">
      <h3 class="text-lg font-semibold mb-1" style="color:var(--ink)">No Notifications</h3>
      <p class="text-sm" style="color:#7A5C62">You're all caught up! Check back later for updates.</p>
    </div>
    <?php else: ?>
    <?php foreach ($notifications as $n):
      $cfg = $notifIconMap[$n['type'] ?? 'status_update'] ?? $notifIconMap['status_update'];
      $isRead = $n['is_read'] ? 1 : 0;
    ?>
    <div class="notif-card bg-white rounded-2xl border p-4 transition-all cursor-pointer hover:shadow-md" 
         data-read="<?= $isRead ?>" 
         data-notif-type="<?= htmlspecialchars($n['type'] ?? 'notification') ?>"
         data-notif-id="<?= $n['id'] ?>"
         data-request-id="<?= ($n['type'] ?? '') === 'help_reply' ? '' : htmlspecialchars($n['request_id'] ?? '') ?>"
            data-help-subject="<?= htmlspecialchars($n['help_subject'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
            data-help-request="<?= htmlspecialchars($n['help_request'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
             data-help-reply="<?= htmlspecialchars($n['help_reply'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
         id="notif-<?= $n['id'] ?>"
         onclick="handleNotificationClick('<?= $n['id'] ?>', '<?= htmlspecialchars($n['request_id'] ?? '') ?>', '<?= htmlspecialchars($n['type'] ?? 'notification') ?>')"
         style="border-color:<?= $isRead ? '#E8D5B7' : 'var(--brand)' ?>;background-color: <?= $isRead ? '#FFFFFF' : '#FFF8F0' ?>">
      <div class="flex items-start gap-4">
        <!-- Icon -->
        <div class="w-10 h-10 rounded-lg flex items-center justify-center flex-shrink-0 font-bold" style="background:<?= $cfg['bg'] ?>;color:<?= $cfg['color'] ?>">
          <?= $cfg['icon'] ?>
        </div>
        <!-- Content -->
        <div class="flex-1 min-w-0">
          <div class="flex items-start justify-between gap-2">
            <div class="flex-1">
              <h3 class="font-semibold" style="color:var(--ink)"><?= htmlspecialchars($n['title']) ?></h3>
              <p class="text-sm mt-1" style="color:#7A5C62"><?= htmlspecialchars($n['message']) ?></p>
                            <?php if ($n['request_id'] && !in_array($n['type'] ?? '', ['help_reply', 'announcement'], true)): ?>
              <p class="text-xs mt-1" style="color:var(--brand)">Request ID: <?= htmlspecialchars($n['request_id']) ?></p>
              <?php endif; ?>
            </div>
            <?php if (!$isRead): ?>
            <span class="flex-shrink-0 w-2 h-2 rounded-full mt-1" style="background:var(--brand)"></span>
            <?php endif; ?>
          </div>
          <p class="text-xs mt-2" style="color:#9B7A82"><?= htmlspecialchars(date('M j, Y \a\t g:i A', strtotime($n['created_at']))) ?></p>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    </div>
  </div>
</div>

<script>
async function handleNotificationClick(notifId, requestId, notificationType) {
    try {
        // Mark as read
        await fetch('notifications.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'mark_clicked', id: notifId }),
        });
        
        // Update UI
        const card = document.getElementById('notif-' + notifId);
        if (card) {
            card.dataset.read = '1';
            card.style.borderColor = '#E8D5B7';
            card.style.borderWidth = '1px';
            card.style.backgroundColor = '#FFFFFF';
            const badge = card.querySelector('span');
            if (badge && badge.textContent.includes('New')) {
                badge.remove();
            }
        }
        
        if (notificationType === 'help_reply') {
            const card = document.getElementById('notif-' + notifId);
            if (card && typeof openHelpReplyNotificationModal === 'function') {
                openHelpReplyNotificationModal(
                    'Reply from the Registrar',
                    card.querySelector('p.text-sm')?.textContent.trim() || '',
                    card.querySelector('p.text-xs:last-child')?.textContent.trim() || '',
                    card.dataset.helpSubject || '',
                    card.dataset.helpRequest || '',
                    card.dataset.helpReply || ''
                );
            }
            return;
        }

        if (notificationType === 'announcement') {
            window.location.href = '/Doc1/student/dashboard.php#announcements';
            return;
        }

        // Navigate to tracker for document-related notifications only.
        if (requestId && requestId.trim()) {
            window.location.href = '/Doc1/student/tracker.php?request_id=' + encodeURIComponent(requestId);
        }
    } catch (error) {
        console.error('Error handling notification click:', error);
    }
}

</script>

<?php
// Time ago helper function for AJAX responses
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
?>

<?php include '../includes/layout_end.php'; ?>




