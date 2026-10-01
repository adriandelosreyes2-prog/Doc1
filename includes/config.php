<?php
// ============================================================
//  Documate — Configuration & Database Connection
// ============================================================


define('APP_NAME', 'Documate');
define('APP_VERSION', '1.0.0');
define('APP_BASE', '/Doc1');
define('SESSION_IDLE_TIMEOUT', 7200); // 2 hours
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_SECONDS', 900); // 15 minutes

// ── Errors ──────────────────────────────────────────────────
//  Turn APP_DEBUG on only while working on the code. With it off, a broken
//  page says nothing to the visitor: PHP messages carry the server's file
//  paths and the shape of the code, which is a gift to anyone probing it.
//  Everything still lands in storage/logs/php-error.log either way.
define('APP_DEBUG', false);

$appLogDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($appLogDir)) {
    @mkdir($appLogDir, 0775, true);
}
ini_set('log_errors', '1');
ini_set('error_log', $appLogDir . '/php-error.log');
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');
error_reporting(E_ALL);
unset($appLogDir);

// ── Response headers ────────────────────────────────────────
//  Sent on every page. They cost nothing and close off the common
//  browser-side attacks: framing the admin pages, MIME sniffing, and
//  leaking the URL a student came from to another site.
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');            // no framing the portal
    header('X-Content-Type-Options: nosniff');        // trust the declared type
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), payment=()');
    header_remove('X-Powered-By');                    // stop announcing the PHP version
}

// ── Load Database Configuration ────────────────────────────
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/document_types.php';
require_once __DIR__ . '/user_settings.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/docx_template.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';
require_once __DIR__ . '/email_tokens.php';
require_once __DIR__ . '/onboarding.php';

// ── Demo Users (for initial setup, replace with DB queries) ─────────────────
$DEMO_USERS = [
    'student@uni.edu'    => ['password' => 'password', 'role' => 'student',    'name' => 'Juan dela Cruz',   'email' => 'student@uni.edu',    'studentId' => '2021-00123', 'academic_year' => '2023-2024'],
    'admin@uni.edu'      => ['password' => 'password', 'role' => 'admin',      'name' => 'Dr. Elena Reyes',  'email' => 'admin@uni.edu',      'department' => "Registrar's Office"],
    'superadmin@uni.edu' => ['password' => 'password', 'role' => 'superadmin', 'name' => 'Mr. Carlos Mendoza','email' => 'superadmin@uni.edu', 'department' => 'Accounting Office'],
];

// ── Helper: status colours ────────────────────────────────
/** @return array{bg:string,color:string,dot:string} */
function statusPalette(string $status): array {
    $cfg = [
        'Pending'           => ['bg'=>'#FEF3C7','color'=>'#92400E','dot'=>'#F59E0B'],
        'Sent to Accountant'=> ['bg'=>'#FEF3C7','color'=>'#92400E','dot'=>'#F59E0B'],
        'Cleared to Registrar' => ['bg'=>'#D1FAE5','color'=>'#065F46','dot'=>'#10B981'],
        'Processing'        => ['bg'=>'#DBEAFE','color'=>'#1E40AF','dot'=>'#3B82F6'],
        'Ready for Release' => ['bg'=>'#D1FAE5','color'=>'#065F46','dot'=>'#10B981'],
        'Claimed'           => ['bg'=>'#F3F4F6','color'=>'#374151','dot'=>'#9CA3AF'],
        'On Hold'           => ['bg'=>'#FFE4E6','color'=>'#9F1239','dot'=>'#F43F5E'],
        'Invalid'           => ['bg'=>'#FEE2E2','color'=>'#7F1D1D','dot'=>'#EF4444'],
        'Deleted'           => ['bg'=>'#FEE2E2','color'=>'#B91C1C','dot'=>'#EF4444'],
    ];
    return $cfg[$status] ?? $cfg['Pending'];
}

// ── Helper: status badge HTML ─────────────────────────────
function statusBadge(string $status): string {
    $c = statusPalette($status);
    return "<span class=\"inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium\" style=\"background:{$c['bg']};color:{$c['color']}\"><span class=\"w-1.5 h-1.5 rounded-full inline-block flex-shrink-0\" style=\"background:{$c['dot']}\"></span>{$status}</span>";
}

// ── Status categories (tracker + confirmation slip filters) ──
const REQUEST_STATUS_CATEGORIES = [
    'Pending'              => 'In Progress',
    'Sent to Accountant'   => 'In Progress',
    'Cleared to Registrar' => 'In Progress',
    'Processing'           => 'In Progress',
    'Ready for Release'    => 'Ready',
    'Claimed'              => 'Claimed',
    'On Hold'              => 'On Hold',
    'Invalid'              => 'On Hold',
];

function requestStatusCategory(string $status): string {
    return REQUEST_STATUS_CATEGORIES[$status] ?? 'In Progress';
}

/** @param array<int, array> $rows */
function requestCategoryCounts(array $rows): array {
    $counts = ['In Progress' => 0, 'Ready' => 0, 'Claimed' => 0, 'On Hold' => 0];
    foreach ($rows as $row) {
        $counts[requestStatusCategory((string) ($row['status'] ?? ''))]++;
    }
    return $counts;
}

/** Search box + category pills. Categories with nothing in them are left out. */
function renderStatusFilterBar(array $categoryCounts, int $total, string $prefix, string $placeholder = 'Search type or ref no.'): void { ?>
  <div class="filter-bar">
    <div class="filter-search-wrap">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input type="search" id="<?= htmlspecialchars($prefix) ?>-search" class="filter-search" placeholder="<?= htmlspecialchars($placeholder) ?>" oninput="onFilterSearch(this)" aria-label="Search this list">
    </div>
    <div class="filter-pills">
      <button type="button" class="filter-pill is-active" data-filter="All" onclick="setFilterCategory('All')">All <span class="filter-pill-count"><?= $total ?></span></button>
      <?php foreach ($categoryCounts as $label => $count): ?>
        <?php if ($count === 0) continue; ?>
        <button type="button" class="filter-pill" data-filter="<?= htmlspecialchars($label) ?>" onclick="setFilterCategory('<?= htmlspecialchars($label, ENT_QUOTES) ?>')"><?= htmlspecialchars($label) ?> <span class="filter-pill-count"><?= $count ?></span></button>
      <?php endforeach; ?>
    </div>
  </div>
<?php }

/** How far along a request is (0-100), matching the tracker's progress bars. */
function requestProgressPercent(string $status): int {
    return [
        'Pending'              => 10,
        'Sent to Accountant'   => 25,
        'Cleared to Registrar' => 50,
        'Processing'           => 75,
        'Ready for Release'    => 90,
        'Claimed'              => 100,
        'On Hold'              => 15,
        'Invalid'              => 5,
    ][$status] ?? 10;
}

// ── Student list filters (tracker + confirmation slips) ─────
/**
 * Search box and, optionally, a "closest to done first" sort button for a
 * student's list (otherwise it stays newest first). Items need
 * data-filter-item and data-search; sorting also reads data-date and
 * data-progress. Duplicate copies (desktop + mobile) stay in step.
 */
function renderStudentListFilter(string $prefix, string $placeholder = 'Search type or ref no.', bool $withSort = true): void { ?>
  <div class="pf">
    <div class="pf-top">
      <div class="pf-search">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="search" id="<?= htmlspecialchars($prefix) ?>-search" class="filter-search" placeholder="<?= htmlspecialchars($placeholder) ?>" oninput="onFilterSearch(this)" aria-label="Search this list">
      </div>
      <?php if ($withSort): ?>
      <div class="filter-sort-group">
        <button type="button" class="filter-sort-btn filter-sort-icon" data-sort-progress onclick="toggleProgressSort()" aria-pressed="false" title="Closest to done first" aria-label="Sort closest to done first">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h11M4 18h6"/></svg>
        </button>
      </div>
      <?php endif; ?>
    </div>
  </div>
<?php }

function ensureRequestsDeletedAtColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM document_requests LIKE 'deleted_at'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE document_requests ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER uploaded_file");
        }
        
        // Ensure new student info columns exist
        $columnsToCheck = [
            'grade_level' => "VARCHAR(100) NULL DEFAULT NULL",
            'school_year' => "VARCHAR(50) NULL DEFAULT NULL",
            'adviser' => "VARCHAR(255) NULL DEFAULT NULL",
            'current_level' => "VARCHAR(100) NULL DEFAULT NULL",
            'track' => "VARCHAR(100) NULL DEFAULT NULL",
            'strand' => "VARCHAR(100) NULL DEFAULT NULL"
        ];
        
        foreach ($columnsToCheck as $columnName => $columnDef) {
            $stmt = $db->query("SHOW COLUMNS FROM document_requests LIKE '$columnName'");
            if (!$stmt->fetch()) {
                $db->exec("ALTER TABLE document_requests ADD COLUMN $columnName $columnDef");
            }
        }
    } catch (Exception $e) {
        // Ignore schema fix failures; page functionality continues without soft delete support.
    }
}

function getCertificateOptionLists(PDO $db): array {
    ensureSystemSettingsTable($db);
    $defaults = [
        'tracks' => ['Academic', 'Technical-Vocational-Livelihood'],
        'strands' => ['STEM', 'ABM', 'HUMSS', 'GAS', 'TVL'],
    ];
    $stmt = $db->prepare('SELECT name, value FROM system_settings WHERE name IN (?, ?)');
    $stmt->execute(['certificate_tracks', 'certificate_strands']);
    $stored = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $decoded = json_decode((string) $row['value'], true);
        $stored[$row['name']] = is_array($decoded) ? array_values(array_filter(array_map('trim', $decoded), fn($item) => $item !== '')) : [];
    }
    return [
        'tracks' => $stored['certificate_tracks'] ?? $defaults['tracks'],
        'strands' => $stored['certificate_strands'] ?? $defaults['strands'],
    ];
}

function saveCertificateOptionLists(PDO $db, array $tracks, array $strands): bool {
    ensureSystemSettingsTable($db);
    $stmt = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute(['certificate_tracks', json_encode(array_values(array_filter(array_map('trim', $tracks), fn($item) => $item !== '')), JSON_UNESCAPED_UNICODE)]);
    return $stmt->execute(['certificate_strands', json_encode(array_values(array_filter(array_map('trim', $strands), fn($item) => $item !== '')), JSON_UNESCAPED_UNICODE)]);
}

function ensureCertificateTables(PDO $db): void {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS generated_certificates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            certificate_type ENUM('cog', 'gmo') NOT NULL,
            lrn VARCHAR(100) NOT NULL,
            track_strand VARCHAR(255) NULL,
            section VARCHAR(100) NULL,
            batch_rank VARCHAR(100) NULL,
            gwa VARCHAR(100) NULL,
            award VARCHAR(255) NULL,
            grade_level VARCHAR(100) NULL,
            academic_year VARCHAR(50) NULL,
            purpose VARCHAR(255) NULL,
            issue_date DATE NOT NULL,
            generated_file VARCHAR(255) NOT NULL,
            generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            generated_by INT NULL,
            completed_at TIMESTAMP NULL DEFAULT NULL,
            completed_by INT NULL,
            UNIQUE KEY uq_generated_certificate_request (request_id),
            INDEX idx_certificate_type_status (certificate_type, completed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("ALTER TABLE generated_certificates MODIFY request_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL");
        ensureCertificateSectionColumn($db);
    } catch (Exception $e) {
        error_log('Certificate table setup error: ' . $e->getMessage());
    }
}

/** Added when the Certificate of Completion template gained a {{section}} box. */
function ensureCertificateSectionColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM generated_certificates LIKE 'section'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE generated_certificates ADD COLUMN section VARCHAR(100) NULL DEFAULT NULL AFTER track_strand");
        }
    } catch (Exception $e) {
        // Keep older installations usable if the optional migration cannot run.
    }
}

function ensureUsersAcademicYearColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'academic_year'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN academic_year VARCHAR(50) NULL DEFAULT NULL AFTER studentId");
        }
    } catch (Exception $e) {
        // Keep older installations usable if the optional migration cannot run.
    }
}

function ensureUsersSecurityVersionColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'security_version'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN security_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER status");
        }
    } catch (Exception $e) {
        // Keep older installations usable if the optional migration cannot run.
    }
}

function ensureUsersProfilePictureColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'profile_picture'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN profile_picture VARCHAR(255) NULL DEFAULT NULL AFTER security_version");
        }
    } catch (Exception $e) {
        // Keep older installations usable if the optional migration cannot run.
    }
}

function ensureHelpTables(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS help_topics (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        question VARCHAR(255) NOT NULL,
        answer TEXT NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_help_topics_active (active, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("DELETE FROM help_topics WHERE question IN ('What should I do if I made a mistake in a request?', 'What should I do if I cannot log in?')");
    $db->exec("CREATE TABLE IF NOT EXISTS help_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        subject VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        status ENUM('pending', 'answered', 'closed') NOT NULL DEFAULT 'pending',
        response TEXT NULL,
        responded_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_help_requests_student (student_id, created_at),
        INDEX idx_help_requests_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS help_request_reads (
        user_id INT NOT NULL,
        request_id INT NOT NULL,
        seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, request_id),
        INDEX idx_help_reads_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $defaultTopics = [
        ['Document requests', 'How do I request a document?', 'Open Request Document from the sidebar. Choose the document type, complete the required fields, review the information, and submit the request. After submission, keep the confirmation slip for your records and follow the request from Tracker.'],
        ['Document requests', 'How do I choose the correct document type?', 'Read the description and requirements shown under each document option. If you are unsure, choose the closest purpose and contact the Registrar through Ask the support team before submitting. Do not submit duplicate requests while waiting for clarification.'],
        ['Tracking', 'Where can I see my request status?', 'Open Tracker to review the current status, staff remarks, clearance progress, and request history. Select a request to see its full details. Refresh the page if you are expecting a recent update.'],
        ['Confirmation', 'Where can I find my confirmation slip?', 'Open Confirmation Slip from the sidebar after submitting a request. Select the request to view the slip, then save a screenshot or print it. Present the confirmation slip when claiming the document.'],
        ['Uploads', 'How do I upload a document or take a photo?', 'In the request form, use Upload to choose a file from your device or Capture to take a photo. Use a clear PDF, JPG, JPEG, PNG, DOC, or DOCX file within the displayed size limit. If the preview is wrong, remove it and attach the file again.'],
        ['Account', 'How do I update my profile information?', 'Open your profile from the account menu. Update your name, email, academic year, or student number as needed, then save the changes. Use information that matches your official school records to avoid delays.'],
        ['Notifications', 'Where can I see replies and updates?', 'Open the bell icon in the top bar or Notifications from the sidebar. Unread items are marked with a badge. Select a notification to read the full update and follow any available action.'],
        ['Help Center', 'How do I contact the Registrar for a personal concern?', 'Open the Help icon and search the guides first. If your concern is not covered, use the Still need help form, enter a clear subject, describe what happened, and include the page or document involved. Staff will reply through Notifications.'],
    ];
    $topicExists = $db->prepare('SELECT id FROM help_topics WHERE question = ? LIMIT 1');
    $topicInsert = $db->prepare('INSERT INTO help_topics (title, question, answer) VALUES (?, ?, ?)');
    foreach ($defaultTopics as $topic) {
        $topicExists->execute([$topic[1]]);
        if (!$topicExists->fetchColumn()) {
            $topicInsert->execute($topic);
        }
    }
}

function ensureNotificationsRequestIdColumn(PDO $db): void {
    try {
        $columns = $db->query("SHOW COLUMNS FROM notifications LIKE 'request_id'")->fetchAll(PDO::FETCH_ASSOC);
        if (!$columns) {
            $db->exec("ALTER TABLE notifications ADD COLUMN request_id VARCHAR(100) NULL AFTER user_id");
        }
    } catch (Exception $e) {
        // Older installations may not have the notifications table yet.
    }
}

// ── Archive Helper Functions ────────────────────────────
function ensureArchiveTables(PDO $db): void {
    try {
        // Check if archive_log table exists
        $stmt = $db->prepare("SHOW TABLES LIKE 'archive_log'");
        $stmt->execute();
        if (!$stmt->fetch()) {
            // Create archive tables
            $db->exec("
                CREATE TABLE archive_log (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    table_name VARCHAR(100) NOT NULL,
                    record_id VARCHAR(50) NOT NULL,
                    action VARCHAR(50) NOT NULL,
                    archived_by INT,
                    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    reason TEXT,
                    archived_data LONGTEXT,
                    restored_at TIMESTAMP NULL DEFAULT NULL,
                    restored_by INT NULL,
                    INDEX idx_table (table_name),
                    INDEX idx_record (record_id),
                    INDEX idx_action (action),
                    INDEX idx_archived_at (archived_at)
                );
                
                CREATE TABLE archived_document_requests (
                    id VARCHAR(20) PRIMARY KEY,
                    student VARCHAR(255),
                    studentId VARCHAR(20),
                    type VARCHAR(100),
                    purpose VARCHAR(100),
                    date TIMESTAMP,
                    status VARCHAR(50),
                    copies INT,
                    course VARCHAR(100),
                    remarks TEXT,
                    accountantCleared BOOLEAN,
                    uploaded_file VARCHAR(255),
                    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    archived_by INT,
                    archive_reason TEXT,
                    restoration_date TIMESTAMP NULL DEFAULT NULL
                );
            ");
        }
        
        // Add archived_by column if not exists
        $stmt = $db->prepare("SHOW COLUMNS FROM document_requests LIKE 'archived_by'");
        $stmt->execute();
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE document_requests ADD COLUMN archived_by INT NULL DEFAULT NULL");
        }
    } catch (Exception $e) {
        // Ignore schema failures
    }
}

function archiveRecord(PDO $db, string $table, string $recordId, ?int $userId = null, string $reason = ''): bool {
    try {
        ensureArchiveTables($db);
        
        // Get the record data before archiving
        $stmt = $db->prepare("SELECT * FROM $table WHERE id = ? OR id = ?");
        $stmt->execute([$recordId, $recordId]);
        $record = $stmt->fetch();
        
        if (!$record) {
            return false;
        }
        
        // Store in archive_log
        $stmt = $db->prepare("
            INSERT INTO archive_log (table_name, record_id, action, archived_by, reason, archived_data)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $table,
            $recordId,
            'ARCHIVE',
            $userId,
            $reason,
            json_encode($record)
        ]);
        
        // Soft delete the record
        $stmt = $db->prepare("UPDATE $table SET deleted_at = CURRENT_TIMESTAMP, archived_by = ? WHERE id = ?");
        return $stmt->execute([$userId, $recordId]);
    } catch (Exception $e) {
        error_log("Archive error: " . $e->getMessage());
        return false;
    }
}

function restoreRecord(PDO $db, string $table, string $recordId, ?int $userId = null): bool {
    try {
        // Restore the record
        $stmt = $db->prepare("UPDATE $table SET deleted_at = NULL, archived_by = NULL WHERE id = ?");
        if (!$stmt->execute([$recordId])) {
            return false;
        }
        
        // Log the restoration
        $stmt = $db->prepare("
            UPDATE archive_log 
            SET restored_at = CURRENT_TIMESTAMP, restored_by = ?
            WHERE table_name = ? AND record_id = ? AND restored_at IS NULL
            ORDER BY archived_at DESC LIMIT 1
        ");
        return $stmt->execute([$userId, $table, $recordId]);
    } catch (Exception $e) {
        error_log("Restoration error: " . $e->getMessage());
        return false;
    }
}

function getArchivedRecords(PDO $db, string $table, int $limit = 100): array {
    try {
        ensureArchiveTables($db);
        
        if ($table === 'document_requests') {
            $query = "
                SELECT id, student, studentId, type, status, date, deleted_at as archived_at, archived_by
                FROM document_requests 
                WHERE deleted_at IS NOT NULL 
                ORDER BY deleted_at DESC 
                LIMIT ?
            ";
        } elseif ($table === 'announcements') {
            $query = "
                SELECT id, title, author, created_at, deleted_at as archived_at, archived_by
                FROM announcements 
                WHERE deleted_at IS NOT NULL 
                ORDER BY deleted_at DESC 
                LIMIT ?
            ";
        } else {
            return [];
        }
        
        $stmt = $db->prepare($query);
        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Archive fetch error: " . $e->getMessage());
        return [];
    }
}

/**
 * Shape of one archive tab: which columns it shows and which it searches.
 *
 * @return array{select:string,table:string,search:string[]}|null
 */
/**
 * Records which uploaded file each balance came from, so the balances list can
 * be grouped and filtered by source file.
 */
/**
 * The next reference number for this year, e.g. REQ-2026-584.
 *
 * Numbers run in sequence rather than being picked at random: the old
 * random 3-digit pick had only 900 possible values for a whole year and
 * no uniqueness check, so collisions were a matter of when, not if.
 * Callers must still handle a duplicate-key error, since two students
 * submitting at the same moment can read the same maximum.
 */
function nextRequestReference(PDO $db): string {
    $year = date('Y');
    try {
        // SUBSTRING(id, 10) is the counter that follows "REQ-YYYY-".
        $stmt = $db->prepare(
            "SELECT MAX(CAST(SUBSTRING(id, 10) AS UNSIGNED)) FROM document_requests WHERE id LIKE ?"
        );
        $stmt->execute(['REQ-' . $year . '-%']);
        $highest = (int) $stmt->fetchColumn();
    } catch (Exception $e) {
        error_log('Reference number lookup failed: ' . $e->getMessage());
        $highest = 0;
    }
    // Keep the familiar three-digit shape; it widens on its own past 999.
    $next = max($highest + 1, 100);
    return 'REQ-' . $year . '-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
}

/**
 * When a request became ready to claim and when it was claimed. Requests that reached
 * those steps before the columns existed take the time from the status-change log.
 */
require_once __DIR__ . '/input_rules.php';
require_once __DIR__ . '/branding.php';

/**
 * Indexes for the columns every list and report filters on.
 *
 * With a few dozen rows MySQL scans the table and nobody notices. After a few
 * school years the requests and the activity log are the two tables that grow
 * without limit, and every page that reads them slows down together. Adding
 * these now costs nothing and saves a rebuild later.
 */
function ensureQueryIndexes(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // Adding an index is a one-off, so a flag keeps this from touching the
    // schema on every page load.
    try {
        ensureSystemSettingsTable($db);
        if ((int) $db->query("SELECT value FROM system_settings WHERE name = 'index_version'")->fetchColumn() >= 1) {
            return;
        }
    } catch (Throwable $e) {
        return;
    }

    $wanted = [
        'document_requests' => [
            'idx_requests_state'   => '(deleted_at, status, date)',
            'idx_requests_student' => '(studentId)',
        ],
        'logs' => [
            'idx_logs_created' => '(created_at)',
            'idx_logs_action'  => '(action)',
        ],
        'student_balances' => [
            'idx_balances_plan' => '(plan)',
        ],
    ];

    foreach ($wanted as $table => $indexes) {
        try {
            $existing = $db->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_COLUMN, 2);
            foreach ($indexes as $name => $columns) {
                if (!in_array($name, $existing, true)) {
                    $db->exec("ALTER TABLE `$table` ADD INDEX `$name` $columns");
                }
            }
        } catch (Throwable $e) {
            error_log('Index check on ' . $table . ': ' . $e->getMessage());
        }
    }

    try {
        $db->prepare("INSERT INTO system_settings (name, value) VALUES ('index_version', '1')
                      ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute();
    } catch (Throwable $e) {
        error_log('Index version flag: ' . $e->getMessage());
    }
}

function ensureRequestMilestoneColumns(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $columns = $db->query('SHOW COLUMNS FROM document_requests')->fetchAll(PDO::FETCH_COLUMN);
        $added = false;
        if (!in_array('ready_at', $columns, true)) {
            $db->exec('ALTER TABLE document_requests ADD COLUMN ready_at DATETIME NULL');
            $added = true;
        }
        if (!in_array('claimed_at', $columns, true)) {
            $db->exec('ALTER TABLE document_requests ADD COLUMN claimed_at DATETIME NULL');
            $added = true;
        }
        if ($added) {
            $backfill = [
                'ready_at'   => ['Ready for Release', "'Ready for Release','Claimed'"],
                'claimed_at' => ['Claimed', "'Claimed'"],
            ];
            foreach ($backfill as $column => [$logStatus, $statuses]) {
                $db->exec("UPDATE document_requests dr
                    JOIN (
                        SELECT SUBSTRING_INDEX(details, ' - Status: ', 1) AS request_id, MAX(created_at) AS reached_at
                        FROM logs
                        WHERE action = 'Updated Request Status' AND details LIKE '% - Status: $logStatus'
                        GROUP BY request_id
                    ) l ON CONVERT(l.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    SET dr.$column = l.reached_at
                    WHERE dr.status IN ($statuses) AND dr.$column IS NULL");
            }
        }
    } catch (Exception $e) {
        error_log('Request milestone columns: ' . $e->getMessage());
    }
}

/** Keep ready_at / claimed_at in step with a request's current status. */
function syncRequestMilestones(PDO $db, string $requestId): void {
    ensureRequestMilestoneColumns($db);
    try {
        $db->prepare("UPDATE document_requests SET
            ready_at   = CASE WHEN status IN ('Ready for Release', 'Claimed') THEN COALESCE(ready_at, NOW()) ELSE NULL END,
            claimed_at = CASE WHEN status = 'Claimed' THEN COALESCE(claimed_at, NOW()) ELSE NULL END
            WHERE id = ?")->execute([$requestId]);
    } catch (Exception $e) {
        error_log('Request milestone sync: ' . $e->getMessage());
    }
}

function ensureBalanceImportColumn(PDO $db): void {
    try {
        $stmt = $db->query("SHOW COLUMNS FROM student_balances LIKE 'import_id'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE student_balances ADD COLUMN import_id INT NULL AFTER remaining_balance");
        }
    } catch (Exception $e) {
        error_log('Balance import column error: ' . $e->getMessage());
    }
}

function archiveTableSpec(string $table): ?array {
    $specs = [
        'document_requests' => [
            'table'  => 'document_requests',
            'select' => 'id, student, studentId, type, status, date, deleted_at AS archived_at, archived_by',
            'search' => ['id', 'student', 'studentId', 'type', 'status'],
        ],
        'announcements' => [
            'table'  => 'announcements',
            'select' => 'id, title, author, created_at, deleted_at AS archived_at, archived_by',
            'search' => ['id', 'title', 'author'],
        ],
    ];
    return $specs[$table] ?? null;
}

/** Build the shared WHERE clause and its bindings for an archive query. */
function archiveSearchClause(?array $spec, string $search): array {
    $where = 'deleted_at IS NOT NULL';
    $args = [];
    $search = trim($search);
    if ($spec && $search !== '') {
        $parts = [];
        foreach ($spec['search'] as $i => $column) {
            $parts[] = "$column LIKE :q$i";
            $args[":q$i"] = '%' . $search . '%';
        }
        $where .= ' AND (' . implode(' OR ', $parts) . ')';
    }
    return [$where, $args];
}

/** Count archived rows matching a search, so pagination knows how many pages. */
function countArchivedRecords(PDO $db, string $table, string $search = ''): int {
    $spec = archiveTableSpec($table);
    if (!$spec) return 0;
    try {
        ensureArchiveTables($db);
        [$where, $args] = archiveSearchClause($spec, $search);
        $stmt = $db->prepare("SELECT COUNT(*) AS c FROM {$spec['table']} WHERE $where");
        $stmt->execute($args);
        return (int) $stmt->fetch()['c'];
    } catch (Exception $e) {
        error_log('Archive count error: ' . $e->getMessage());
        return 0;
    }
}

/**
 * One page of archived rows, filtered and ordered in SQL rather than in PHP —
 * so searching and sorting see every archived record, not just the first 100.
 *
 * @param string $sort 'new' (most recently archived first) or 'old'
 */
function queryArchivedRecords(PDO $db, string $table, string $search = '', string $sort = 'new', int $limit = 10, int $offset = 0): array {
    $spec = archiveTableSpec($table);
    if (!$spec) return [];
    try {
        ensureArchiveTables($db);
        [$where, $args] = archiveSearchClause($spec, $search);
        $direction = $sort === 'old' ? 'ASC' : 'DESC';
        // LIMIT/OFFSET are cast to int above the query, never bound as strings.
        $sql = "SELECT {$spec['select']} FROM {$spec['table']} WHERE $where
                ORDER BY deleted_at $direction LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log('Archive fetch error: ' . $e->getMessage());
        return [];
    }
}
function getArchiveStats(PDO $db): array {
    try {
        ensureArchiveTables($db);
        
        $stats = [];
        
        // Archived document requests
        $stmt = $db->query("SELECT COUNT(*) as count FROM document_requests WHERE deleted_at IS NOT NULL");
        $result = $stmt->fetch();
        $stats['archived_requests'] = ($result && isset($result['count'])) ? (int)$result['count'] : 0;
        
        // Archived announcements
        $stmt = $db->query("SELECT COUNT(*) as count FROM announcements WHERE deleted_at IS NOT NULL");
        $result = $stmt->fetch();
        $stats['archived_announcements'] = ($result && isset($result['count'])) ? (int)$result['count'] : 0;
        
        return $stats;
    } catch (Exception $e) {
        error_log("Archive stats error: " . $e->getMessage());
        return ['archived_requests' => 0, 'archived_announcements' => 0];
    }
}

// ── Activity Logging Functions ────────────────────────────
/**
 * Log user activity to the database
 * 
 * @param PDO $db Database connection
 * @param string $user Username or email
 * @param string $role User role (student, admin, superadmin)
 * @param string $action Action description
 * @param string $type Log type (login, request, admin, accountant, user, alert)
 * @param string|null $details Additional details
 * @return bool Success status
 */
function addLog(PDO $db, string $user, string $role, string $action, string $type, ?string $details = null): bool {
    try {
        $stmt = $db->prepare("
            INSERT INTO logs (user, role, action, type, details, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        return $stmt->execute([$user, $role, $action, $type, $details]);
    } catch (Exception $e) {
        error_log("Logging error: " . $e->getMessage());
        return false;
    }
}

/**
 * Get recent logs with optional filtering
 * 
 * @param PDO $db Database connection
 * @param int $limit Number of logs to retrieve
 * @param string|null $type Filter by log type
 * @return array Array of log records
 */
function getRecentLogs(PDO $db, int $limit = 100, ?string $type = null): array {
    try {
        if ($type) {
            $stmt = $db->prepare("SELECT * FROM logs WHERE type = ? ORDER BY created_at DESC LIMIT ?");
            $stmt->execute([$type, $limit]);
        } else {
            $stmt = $db->prepare("SELECT * FROM logs ORDER BY created_at DESC LIMIT ?");
            $stmt->execute([$limit]);
        }
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error retrieving logs: " . $e->getMessage());
        return [];
    }
}

/**
 * Marks requests the same student has already filed before.
 *
 * A request counts as a repeat when the same student asked for the same
 * document with the same purpose earlier. Invalid and deleted requests are
 * ignored, so a refused request does not make the next one look like a repeat.
 * Each row comes back with repeat_count (how many earlier ones there are) and
 * repeat_last (the date of the most recent earlier one).
 */
function flagRepeatRequests(PDO $db, array $rows): array {
    if (!$rows) return $rows;

    $key = static function ($studentId, $type, $purpose): string {
        return strtolower(trim((string) $studentId)) . '|'
             . strtolower(trim((string) $type)) . '|'
             . strtolower(trim((string) $purpose));
    };

    $studentIds = [];
    foreach ($rows as $row) {
        $id = trim((string) ($row['studentId'] ?? ''));
        if ($id !== '') $studentIds[$id] = true;
    }
    $studentIds = array_keys($studentIds);

    $history = [];
    if ($studentIds) {
        try {
            $marks = implode(',', array_fill(0, count($studentIds), '?'));
            $stmt = $db->prepare(
                "SELECT id, studentId, type, purpose, date FROM document_requests
                 WHERE deleted_at IS NULL AND status <> 'Invalid' AND studentId IN ($marks)
                 ORDER BY date ASC, id ASC"
            );
            $stmt->execute($studentIds);
            foreach ($stmt as $past) {
                $history[$key($past['studentId'], $past['type'], $past['purpose'])][] = $past;
            }
        } catch (Exception $e) {
            error_log('Repeat request check failed: ' . $e->getMessage());
            $history = [];
        }
    }

    foreach ($rows as &$row) {
        $row['repeat_count'] = 0;
        $row['repeat_last'] = null;
        if (!empty($row['deleted_at']) || ($row['status'] ?? '') === 'Invalid') continue;

        $earlier = [];
        foreach ($history[$key($row['studentId'] ?? '', $row['type'] ?? '', $row['purpose'] ?? '')] ?? [] as $past) {
            if ((string) $past['id'] === (string) $row['id']) break; // only what came before it
            $earlier[] = $past;
        }
        if ($earlier) {
            $row['repeat_count'] = count($earlier);
            $row['repeat_last'] = end($earlier)['date'];
        }
    }
    unset($row);

    return $rows;
}

?>
