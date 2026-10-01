<?php
/**
 * Per-user preferences (all roles).
 */

function ensureUserSettingsTable(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS user_settings (
            user_id INT PRIMARY KEY,
            notify_request_updates TINYINT(1) NOT NULL DEFAULT 1,
            notify_announcements TINYINT(1) NOT NULL DEFAULT 1,
            notify_staff_requests TINYINT(1) NOT NULL DEFAULT 1,
            compact_layout TINYINT(1) NOT NULL DEFAULT 0,
            default_copies TINYINT UNSIGNED NOT NULL DEFAULT 1,
            avatar_color VARCHAR(7) NOT NULL DEFAULT '#800020',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    try {
        $cols = $db->query('SHOW COLUMNS FROM user_settings')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('default_copies', $cols, true)) {
            $db->exec('ALTER TABLE user_settings ADD COLUMN default_copies TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER compact_layout');
        }
        if (!in_array('avatar_color', $cols, true)) {
            $db->exec("ALTER TABLE user_settings ADD COLUMN avatar_color VARCHAR(7) NOT NULL DEFAULT '#800020' AFTER default_copies");
        }
    } catch (Exception $e) {
        // optional migration
    }
}

function defaultUserSettings(): array {
    return [
        'notify_request_updates' => 1,
        'notify_announcements' => 1,
        'notify_staff_requests' => 1,
        'compact_layout' => 0,
        'default_copies' => 1,
        'avatar_color' => '#800020',
    ];
}

function getUserSettings(PDO $db, int $userId): array {
    ensureUserSettingsTable($db);
    $stmt = $db->prepare('SELECT * FROM user_settings WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return array_merge(defaultUserSettings(), ['user_id' => $userId]);
    }
    return $row;
}

function saveUserSettings(PDO $db, int $userId, array $input): bool {
    ensureUserSettingsTable($db);
    $defaults = defaultUserSettings();
    $defaultCopies = max(1, min(5, (int) ($input['default_copies'] ?? 1)));
    $existing = getUserSettings($db, $userId);
    if (!isset($input['default_copies'])) {
        $defaultCopies = max(1, min(5, (int) ($existing['default_copies'] ?? 1)));
    }
    $data = [
        'notify_request_updates' => array_key_exists('notify_request_updates', $input) ? (!empty($input['notify_request_updates']) ? 1 : 0) : (int) ($existing['notify_request_updates'] ?? 1),
        'notify_announcements' => array_key_exists('notify_announcements', $input) ? (!empty($input['notify_announcements']) ? 1 : 0) : (int) ($existing['notify_announcements'] ?? 1),
        'notify_staff_requests' => array_key_exists('notify_staff_requests', $input) ? (!empty($input['notify_staff_requests']) ? 1 : 0) : (int) ($existing['notify_staff_requests'] ?? 1),
        'compact_layout' => array_key_exists('compact_layout', $input) ? (!empty($input['compact_layout']) ? 1 : 0) : (int) ($existing['compact_layout'] ?? 0),
        'default_copies' => $defaultCopies,
        'avatar_color' => in_array($input['avatar_color'] ?? '', ['#800020', '#9B1C36', '#1E40AF', '#065F46', '#B45309', '#6D28D9'], true)
            ? $input['avatar_color']
            : ($existing['avatar_color'] ?? '#800020'),
    ];

    $stmt = $db->prepare('SELECT user_id FROM user_settings WHERE user_id = ?');
    $stmt->execute([$userId]);
    if ($stmt->fetch()) {
        $upd = $db->prepare("
            UPDATE user_settings SET notify_request_updates = ?, notify_announcements = ?, notify_staff_requests = ?, compact_layout = ?, default_copies = ?, avatar_color = ?
            WHERE user_id = ?
        ");
        return $upd->execute([
            $data['notify_request_updates'],
            $data['notify_announcements'],
            $data['notify_staff_requests'],
            $data['compact_layout'],
            $data['default_copies'],
            $data['avatar_color'],
            $userId,
        ]);
    }

    $ins = $db->prepare("
        INSERT INTO user_settings (user_id, notify_request_updates, notify_announcements, notify_staff_requests, compact_layout, default_copies, avatar_color)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    return $ins->execute([
        $userId,
        $data['notify_request_updates'],
        $data['notify_announcements'],
        $data['notify_staff_requests'],
        $data['compact_layout'],
        $data['default_copies'],
        $data['avatar_color'],
    ]);
}

function userWantsNotification(PDO $db, int $userId, string $key): bool {
    $settings = getUserSettings($db, $userId);
    return !empty($settings[$key]);
}

function insertStudentNotification(PDO $db, int $userId, string $requestId, string $type, string $title, string $message): bool {
    if (!userWantsNotification($db, $userId, 'notify_request_updates')) {
        return false;
    }
    $stmt = $db->prepare('INSERT INTO notifications (user_id, request_id, type, title, message) VALUES (?, ?, ?, ?, ?)');
    return $stmt->execute([$userId, $requestId, $type, $title, $message]);
}

/**
 * Tell every active student about a new announcement, skipping anyone who
 * switched announcement notifications off. Returns how many were notified.
 */
function notifyStudentsOfAnnouncement(PDO $db, int $announcementId, string $title, string $body): int {
    ensureUserSettingsTable($db);
    $excerpt = trim(preg_replace('/\s+/u', ' ', $body));
    if (mb_strlen($excerpt) > 180) {
        $excerpt = rtrim(mb_substr($excerpt, 0, 177)) . '...';
    }
    $stmt = $db->prepare(
        "INSERT INTO notifications (user_id, request_id, type, title, message)
         SELECT u.id, ?, 'announcement', ?, ?
         FROM users u
         LEFT JOIN user_settings us ON us.user_id = u.id
         WHERE u.role = 'student' AND u.status = 'active' AND COALESCE(us.notify_announcements, 1) = 1"
    );
    $stmt->execute(['ANN-' . $announcementId, mb_substr('New announcement: ' . $title, 0, 255), $excerpt]);
    return $stmt->rowCount();
}

/** Drop the notifications for an announcement that no longer exists. */
function removeAnnouncementNotifications(PDO $db, int $announcementId): void {
    $stmt = $db->prepare("DELETE FROM notifications WHERE type = 'announcement' AND request_id = ?");
    $stmt->execute(['ANN-' . $announcementId]);
}

/** Colours a user can pick for their initials on the Profile page. */
const AVATAR_COLORS = ['#800020', '#9B1C36', '#1E40AF', '#065F46', '#B45309', '#6D28D9'];

/** A user's saved avatar colour, or the default maroon when unset or not on the palette. */
function avatarColorFor(?string $color): string {
    return in_array($color, AVATAR_COLORS, true) ? $color : '#800020';
}
