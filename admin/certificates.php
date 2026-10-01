<?php
require_once '../includes/config.php';
$requiredRoles = ['admin'];
require_once '../includes/auth.php';
$pageTitle = 'Certificate Generator';
$db = getDBConnection();
ensureRequestsDeletedAtColumn($db);
ensureCertificateTables($db);

function certificateKind(string $type): ?string {
    $normalized = strtolower($type);
    if (str_contains($normalized, 'good moral')) return 'gmo';
    if (str_contains($normalized, 'completion') || str_contains($normalized, 'graduation')) return 'cog';
    return null;
}

function certificateTemplateConfig(): array {
  return [
    'cog' => [
      'label' => 'Certificate of Completion',
      'filename' => 'SCHAI CERTIFICATE OF COMPLETION.docx',
      'macros' => ['certificate_date', 'student_name', 'lrn', 'track', 'strand', 'section', 'academic_year', 'batch_rank', 'gwa', 'award', 'purpose'],
    ],
    'gmo' => [
      'label' => 'Good Moral Certificate',
      'filename' => 'SCHAI GOOD MORAL CERT.docx',
      'macros' => ['certificate_date', 'student_name', 'lrn', 'grade_level', 'academic_year', 'purpose'],
    ],
  ];
}

function installCertificateTemplate(string $kind, array $file): string {
  $config = certificateTemplateConfig()[$kind] ?? null;
  if (!$config) throw new RuntimeException('Choose a valid certificate type.');
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    throw new RuntimeException(($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
      ? 'Choose a Word .docx template to upload.'
      : 'The upload failed. Check the file size and try again.');
  }
  if (($file['size'] ?? 0) > 10485760) throw new RuntimeException('The template is too large. Maximum size is 10 MB.');
  if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'docx') {
    throw new RuntimeException('Upload a Word .docx file.');
  }

  $source = (string) ($file['tmp_name'] ?? '');
  if ($source === '' || !is_uploaded_file($source)) throw new RuntimeException('The uploaded file is invalid.');
  if (!class_exists('ZipArchive')) throw new RuntimeException('PHP ZIP support is required to validate Word templates.');

  $directory = __DIR__ . '/../templates';
  if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
    throw new RuntimeException('The templates folder could not be prepared.');
  }
  $target = $directory . '/' . $config['filename'];
  $staged = $directory . '/.certificate-template-' . bin2hex(random_bytes(8)) . '.docx';
  $previous = $target . '.previous-' . bin2hex(random_bytes(4));
  if (!move_uploaded_file($source, $staged)) throw new RuntimeException('The uploaded template could not be saved.');

  $previousMoved = false;
  try {
    $zip = new ZipArchive();
    if ($zip->open($staged) !== true) throw new RuntimeException('This file is not a valid Word document.');
    $validDocx = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false;
    $zip->close();
    if (!$validDocx) throw new RuntimeException('This file is not a valid Word .docx template.');

    $available = docxTemplateMacros($staged);
    $missing = array_values(array_diff($config['macros'], $available));
    if ($missing) {
      $placeholders = array_map(static fn($macro) => '{{' . $macro . '}}', $missing);
      throw new RuntimeException('This template is missing required placeholders: ' . implode(', ', $placeholders) . '.');
    }

    $template = openDocxTemplate($staged);
    unset($template);

    if (is_file($target)) {
      if (!rename($target, $previous)) throw new RuntimeException('The current template could not be backed up for replacement.');
      $previousMoved = true;
    }
    if (!rename($staged, $target)) {
      if ($previousMoved) rename($previous, $target);
      throw new RuntimeException('The new template could not be installed. The current template was kept.');
    }
    if ($previousMoved) @unlink($previous);
  } finally {
    if (is_file($staged)) @unlink($staged);
    if ($previousMoved && is_file($previous) && !is_file($target)) @rename($previous, $target);
  }

  return $config['label'] . ' template uploaded successfully.';
}

  function certificateGradeLevel(?string $value): string {
    $value = trim((string) $value);
    return preg_match('/^\d+$/', $value, $matches) ? $matches[0] : (preg_match('/\d+/', $value, $matches) ? $matches[0] : '');
  }

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['certificate_action'] ?? '';
  if ($action === 'upload_template') {
    requireCsrf();
    try {
      $kind = (string) ($_POST['template_kind'] ?? '');
      $message = installCertificateTemplate($kind, $_FILES['certificate_template'] ?? []);
      if (isset($user)) addLog($db, $user['name'], $user['role'], 'Updated Certificate Template', 'certificate', $kind);
    } catch (Throwable $e) {
      $message = $e->getMessage();
      $messageType = 'error';
    }
  } else {
  $requestId = trim($_POST['request_id'] ?? '');
  $stmt = $db->prepare("SELECT dr.*, u.first_name, u.middle_name, u.last_name, u.studentId AS account_student_id FROM document_requests dr LEFT JOIN users u ON u.studentId = dr.studentId WHERE dr.id = ? AND dr.deleted_at IS NULL");
  $stmt->execute([$requestId]);
  $request = $stmt->fetch(PDO::FETCH_ASSOC);
  $kind = $request ? certificateKind($request['type']) : null;

    if (!$request || !$kind || ($action === 'generate_certificate' && $request['status'] !== 'Processing')) {
      $message = !$request || !$kind
        ? 'Select a valid Certificate of Completion or Good Moral request.'
        : 'This request must be confirmed, cleared, and processed by the Registrar before generating a certificate.';
        $messageType = 'error';
    } elseif ($action === 'generate_certificate') {
        // Staff can correct any of these; human error in the student's own
        // submission should not require the student to re-file the request.
        $lrn = trim($_POST['lrn'] ?? (string) ($request['account_student_id'] ?? $request['studentId'] ?? ''));
        $track = trim($_POST['track'] ?? $request['track'] ?? '');
        $strand = trim($_POST['strand'] ?? $request['strand'] ?? '');
        $section = trim($_POST['section'] ?? '');
        $batchRank = trim($_POST['batch_rank'] ?? '');
        $gwa = trim($_POST['gwa'] ?? '');
        $award = trim($_POST['award'] ?? '');
        $gradeLevel = certificateGradeLevel($_POST['grade_level'] ?? $request['grade_level'] ?? $request['current_level'] ?? '');
        $academicYear = trim($_POST['academic_year'] ?? $request['school_year'] ?? '');
        $purpose = trim($_POST['purpose'] ?? (string) ($request['purpose'] ?? ''));
        $issueDate = trim($_POST['issue_date'] ?? date('Y-m-d'));

        $missing = $lrn === '' || $academicYear === '' || $purpose === '' || ($kind === 'cog' && ($track === '' || $strand === '' || $section === '' || $batchRank === '' || $gwa === '' || $award === '')) || ($kind === 'gmo' && ($gradeLevel === '' || (int) $gradeLevel < 1 || (int) $gradeLevel > 12));
        if ($missing) {
            $message = 'Complete all required certificate credentials before generating.';
            $messageType = 'error';
        } else {
            try {
                require_once __DIR__ . '/../vendor/autoload.php';
                $outputDir = __DIR__ . '/generated/certificates';
                if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
                    throw new RuntimeException('Unable to create the certificate directory.');
                }
                $templatePath = __DIR__ . '/../templates/' . ($kind === 'cog' ? 'SCHAI CERTIFICATE OF COMPLETION.docx' : 'SCHAI GOOD MORAL CERT.docx');
                $studentName = trim($_POST['student_name'] ?? '');
                if ($studentName === '') {
                    $studentName = trim(($request['first_name'] ?? '') . ' ' . ($request['middle_name'] ?? '') . ' ' . ($request['last_name'] ?? ''));
                }
                if ($studentName === '') $studentName = $request['student'];
                $template = openDocxTemplate($templatePath);
                $values = [
                    // Completion certificates print a numeric date (9/13/2026);
                    // Good Moral keeps the long form (September 13, 2026).
                    'certificate_date' => date($kind === 'cog' ? 'n/j/Y' : 'F j, Y', strtotime($issueDate)),
                    'student_name' => $studentName,
                    'lrn' => $lrn,
                    'track' => $track,
                    'strand' => $strand,
                    'track_strand' => $track . ' / ' . $strand,
                    'section' => $section,
                    'academic_year' => $academicYear,
                    'batch_rank' => $batchRank,
                    'gwa' => $gwa,
                    'award' => $award,
                    'grade_level' => $gradeLevel,
                    'purpose' => $purpose,
                ];
                foreach ($values as $macro => $value) $template->setValue($macro, htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));

                $filename = strtolower($kind) . '-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $requestId) . '.docx';
                $relativeFile = 'generated/certificates/' . $filename;
                $template->saveAs(__DIR__ . '/' . $relativeFile);
                $stmt = $db->prepare("INSERT INTO generated_certificates (request_id, certificate_type, lrn, track_strand, section, batch_rank, gwa, award, grade_level, academic_year, purpose, issue_date, generated_file, generated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE certificate_type = VALUES(certificate_type), lrn = VALUES(lrn), track_strand = VALUES(track_strand), section = VALUES(section), batch_rank = VALUES(batch_rank), gwa = VALUES(gwa), award = VALUES(award), grade_level = VALUES(grade_level), academic_year = VALUES(academic_year), purpose = VALUES(purpose), issue_date = VALUES(issue_date), generated_file = VALUES(generated_file), generated_at = CURRENT_TIMESTAMP, generated_by = VALUES(generated_by)");
                $stmt->execute([$requestId, $kind, $lrn, $track . ' / ' . $strand, $section, $batchRank, $gwa, $award, $gradeLevel, $academicYear, $purpose, $issueDate, $relativeFile, $user['id'] ?? null]);
                $message = 'Certificate generated. Review and print the Word file, then mark it completed when it has been stamped.';
            } catch (Throwable $e) {
                $message = 'The certificate could not be generated. Check that the Word template contains the required placeholders.';
                $messageType = 'error';
                error_log('Certificate generation error: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'complete_certificate') {
        $stmt = $db->prepare('SELECT gc.*, dr.student, dr.studentId, dr.type FROM generated_certificates gc JOIN document_requests dr ON CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE gc.request_id = ? AND dr.deleted_at IS NULL');
        $stmt->execute([$requestId]);
        $certificate = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$certificate) {
            $message = 'Generate the certificate before marking it completed.';
            $messageType = 'error';
        } else {
            $stmt = $db->prepare('UPDATE generated_certificates SET completed_at = CURRENT_TIMESTAMP, completed_by = ? WHERE request_id = ?');
            $stmt->execute([$user['id'] ?? null, $requestId]);
            $stmt = $db->prepare('SELECT id, email, CONCAT(first_name, " ", last_name) AS name FROM users WHERE studentId = ?');
            $stmt->execute([$certificate['studentId']]);
            $student = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($student) {
                insertStudentNotification($db, (int) $student['id'], $requestId, 'certificate_ready', 'Certificate Preview Available', 'Your ' . $certificate['type'] . ' is ready to preview. Visit your Document Tracker. The official stamped copy must be collected from the Registrar\'s Office.');
            }
            if (isset($user)) addLog($db, $user['name'], $user['role'], 'Completed Certificate', 'certificate', $requestId . ' - ' . $certificate['type']);
            $message = 'Certificate marked completed. The student can now view the preview in the Document Tracker.';
        }
    }
      }
}

$perPage = 10;
$certificatePage = max(1, (int) ($_GET['page'] ?? 1));
$certSort = ($_GET['sort'] ?? 'new') === 'old' ? 'old' : 'new';

// Which certificate, and how far along it is. Both are whitelisted, so only
// these fixed SQL fragments ever reach the query.
$certTypes = [
    'all' => 'All certificates',
    'cog' => 'Certificate of Completion',
    'gmo' => 'Good Moral Certificate',
];
$certStages = [
    'all'       => 'Any stage',
    'ready'     => 'Ready to prepare',
    'generated' => 'Generated',
    'completed' => 'Completed',
];
$certType  = array_key_exists($_GET['type'] ?? '', $certTypes) ? $_GET['type'] : 'all';
$certStage = array_key_exists($_GET['stage'] ?? '', $certStages) ? $_GET['stage'] : 'all';

$isCertificate = "(LOWER(dr.type) LIKE '%good moral%' OR LOWER(dr.type) LIKE '%completion%' OR LOWER(dr.type) LIKE '%graduation%')";
$certBase = "dr.deleted_at IS NULL AND $isCertificate AND (dr.status = 'Processing' OR gc.id IS NOT NULL)";

$typeClause = [
    'all' => '',
    'cog' => " AND (LOWER(dr.type) LIKE '%completion%' OR LOWER(dr.type) LIKE '%graduation%')",
    'gmo' => " AND LOWER(dr.type) LIKE '%good moral%'",
][$certType];
$stageClause = [
    'all'       => '',
    'ready'     => ' AND gc.id IS NULL',
    'generated' => ' AND gc.id IS NOT NULL AND gc.completed_at IS NULL',
    'completed' => ' AND gc.completed_at IS NOT NULL',
][$certStage];

$certificateWhere = $certBase . $typeClause . $stageClause;

// Counts for the two dropdowns, each narrowed by the *other* filter so the
// numbers describe what picking it would actually show.
$certJoin = "FROM document_requests dr LEFT JOIN generated_certificates gc ON CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci";
$certCount = static function (string $where) use ($db, $certJoin): int {
    try { return (int) $db->query("SELECT COUNT(*) $certJoin WHERE $where")->fetchColumn(); }
    catch (Exception $e) { error_log('Certificate count error: ' . $e->getMessage()); return 0; }
};
$typeCounts = [];
foreach (['all' => '', 'cog' => " AND (LOWER(dr.type) LIKE '%completion%' OR LOWER(dr.type) LIKE '%graduation%')", 'gmo' => " AND LOWER(dr.type) LIKE '%good moral%'"] as $key => $clause) {
    $typeCounts[$key] = $certCount($certBase . $clause . $stageClause);
}
$stageCounts = [];
foreach (['all' => '', 'ready' => ' AND gc.id IS NULL', 'generated' => ' AND gc.id IS NOT NULL AND gc.completed_at IS NULL', 'completed' => ' AND gc.completed_at IS NOT NULL'] as $key => $clause) {
    $stageCounts[$key] = $certCount($certBase . $typeClause . $clause);
}
$countStmt = $db->query("SELECT COUNT(*) FROM document_requests dr LEFT JOIN generated_certificates gc ON CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE $certificateWhere");
$totalCertificateRequests = (int) $countStmt->fetchColumn();
$totalCertificatePages = max(1, (int) ceil($totalCertificateRequests / $perPage));
$certificatePage = min($certificatePage, $totalCertificatePages);
$certificateOffset = ($certificatePage - 1) * $perPage;
$stmt = $db->prepare("SELECT dr.id, dr.student, dr.studentId, dr.type, dr.purpose, dr.date, dr.status, dr.grade_level, dr.current_level, dr.school_year, dr.adviser, dr.track, dr.strand, u.studentId AS account_student_id, u.academic_year AS account_academic_year, u.year AS account_year, u.course AS account_course, gc.id AS certificate_id, gc.certificate_type, gc.section, gc.generated_file, gc.generated_at, gc.completed_at, gc.lrn AS cert_lrn, gc.track_strand AS cert_track_strand, gc.batch_rank AS cert_batch_rank, gc.gwa AS cert_gwa, gc.award AS cert_award, gc.grade_level AS cert_grade_level, gc.academic_year AS cert_academic_year, gc.purpose AS cert_purpose, gc.issue_date AS cert_issue_date FROM document_requests dr LEFT JOIN users u ON u.studentId = dr.studentId LEFT JOIN generated_certificates gc ON CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE $certificateWhere ORDER BY dr.date " . ($certSort === 'old' ? 'ASC' : 'DESC') . " LIMIT ? OFFSET ?");
$stmt->bindValue(1, $perPage, PDO::PARAM_INT);
$stmt->bindValue(2, $certificateOffset, PDO::PARAM_INT);
$stmt->execute();
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
$certificateTemplates = certificateTemplateConfig();
/** Link back to this page with one thing changed and the rest kept. */
function certHref(array $overrides = []): string {
    $params = array_intersect_key($_GET, array_flip(['type', 'stage', 'sort', 'page']));
    $params = array_merge($params, $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    foreach (['type' => 'all', 'stage' => 'all', 'sort' => 'new'] as $key => $default) {
        if (($params[$key] ?? $default) === $default) unset($params[$key]);
    }
    if ((int) ($params['page'] ?? 1) === 1) unset($params['page']);
    return '?' . http_build_query($params);
}

/** "Today" / "Yesterday" / "September 7, 2026" heading for a request date. */
$certDateGroup = static function (string $date): string {
    $day = date('Y-m-d', strtotime($date));
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('F j, Y', strtotime($date));
};
$lastCertGroup = null;

include '../includes/layout.php';
?>

<!-- Laid out like Document Requests — same margins, header, toolbar, column
     split, table and detail panel — so switching between the two pages does
     not shift the design. -->
<div class="w-full px-6 flex flex-col h-full min-h-0">
  <div class="flex justify-between items-start mb-6 flex-shrink-0 certificate-desk-head">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Certificate Desk</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Prepare, review, and complete student certificates for release</p>
    </div>
    <button type="button" class="btn-outline text-sm certificate-settings-trigger" aria-haspopup="dialog" aria-controls="certificate-settings-modal" onclick="openModal('certificate-settings-modal')">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="2" y1="14" x2="6" y2="14"/><line x1="10" y1="8" x2="14" y2="8"/><line x1="18" y1="16" x2="22" y2="16"/></svg>
      Template settings
    </button>
  </div>

  <?php if ($message !== ''): ?><div id="toast-message-data" data-type="<?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?>" style="display:none"><?= htmlspecialchars($message) ?></div><?php endif; ?>

  <div class="request-toolbar mb-4 flex-shrink-0">
    <div class="request-toolbar-search">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input id="cert-search" type="text" placeholder="Search by student, LRN or request ID..." class="form-input request-toolbar-search-input">
    </div>
    <form method="GET" class="request-toolbar-group">
      <?php if ($certStage !== 'all'): ?><input type="hidden" name="stage" value="<?= htmlspecialchars($certStage) ?>"><?php endif; ?>
      <?php if ($certSort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
      <select name="type" id="cert-type-filter" class="request-toolbar-select" aria-label="Certificate" onchange="this.form.submit()">
        <?php foreach ($certTypes as $key => $label): ?>
        <option value="<?= $key ?>" <?= $certType === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?> (<?= $typeCounts[$key] ?? 0 ?>)</option>
        <?php endforeach; ?>
      </select>
    </form>

    <form method="GET" class="request-toolbar-group">
      <?php if ($certType !== 'all'): ?><input type="hidden" name="type" value="<?= htmlspecialchars($certType) ?>"><?php endif; ?>
      <?php if ($certSort === 'old'): ?><input type="hidden" name="sort" value="old"><?php endif; ?>
      <select name="stage" id="cert-stage-filter" class="request-toolbar-select" aria-label="Stage" onchange="this.form.submit()">
        <?php foreach ($certStages as $key => $label): ?>
        <option value="<?= $key ?>" <?= $certStage === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?> (<?= $stageCounts[$key] ?? 0 ?>)</option>
        <?php endforeach; ?>
      </select>
    </form>

    <a href="<?= htmlspecialchars(certHref(['sort' => $certSort === 'old' ? 'new' : 'old', 'page' => 1])) ?>"
       class="btn-outline text-xs request-toolbar-btn" title="Sort by date added">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"<?= $certSort === 'old' ? ' style="transform:scaleY(-1)"' : '' ?>><path d="M3 6h18M6 12h12M10 18h4"/></svg>
      <span class="sort-label"><span><?= $certSort === 'old' ? 'Oldest first' : 'Newest first' ?></span><span aria-hidden="true"><?= $certSort === 'old' ? 'Newest first' : 'Oldest first' ?></span></span>
    </a>
  </div>

  <div class="grid lg:grid-cols-5 gap-4 flex-1 min-h-0 pb-1">
    <!-- Table -->
    <div class="lg:col-span-3 bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7;display:flex;flex-direction:column;min-height:0">
      <div class="table-wrap" style="flex:1 1 auto;min-height:0;overflow-y:auto;">
        <table id="certificate-requests-table" class="w-full" style="border-collapse:collapse;border-spacing:0;">
          <thead class="sticky top-0" style="background:#FFF8F0;z-index:10">
            <tr style="border-bottom:2px solid #E8D5B7">
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Student</th>
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Certificate</th>
              <th class="text-left px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Status</th>
              <th class="text-right px-4 py-3 text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($requests as $request): $kind = certificateKind($request['type']); $done = !empty($request['completed_at']); ?>
            <?php $group = $certDateGroup($request['date']); if ($group !== $lastCertGroup): $lastCertGroup = $group; ?>
            <tr class="cert-group" data-group="<?= htmlspecialchars($group) ?>">
              <td colspan="4" class="px-4 py-2 text-xs font-semibold uppercase tracking-wide" style="background:#F7ECDF;color:#7A5C62;border-top:1px solid #E8D5B7;border-bottom:1px solid #E8D5B7"><?= htmlspecialchars($group) ?></td>
            </tr>
            <?php endif; ?>
            <?php
              // Same pill as the request status badge, in the stage's colours.
              $stageLabel = $done ? 'Completed' : (!empty($request['certificate_id']) ? 'Generated' : 'Ready to prepare');
              $stageTone  = $done ? ['#D1FAE5', '#065F46', '#10B981']
                          : (!empty($request['certificate_id']) ? ['#FEF3C7', '#92400E', '#F59E0B']
                          : ['#F3F4F6', '#4B5563', '#9CA3AF']);
            ?>
            <tr class="cert-row cursor-pointer transition-colors tr-hover"
                data-id="<?= htmlspecialchars($request['id']) ?>"
                data-group="<?= htmlspecialchars($group) ?>"
                data-search="<?= htmlspecialchars(strtolower($request['student'] . ' ' . $request['id'] . ' ' . $request['studentId'])) ?>"
                onclick='selectCertificate(<?= json_encode($request, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
              <td class="px-4 py-3">
                <p class="text-sm font-medium" style="color:var(--ink)"><?= htmlspecialchars($request['student']) ?></p>
                <p class="text-xs" style="color:#9B7A82"><?= htmlspecialchars($request['id']) ?> &middot; LRN <?= htmlspecialchars($request['studentId']) ?></p>
              </td>
              <td class="px-4 py-3">
                <p class="text-xs" style="color:var(--ink)"><?= $kind === 'cog' ? 'Certificate of Completion' : 'Good Moral Certificate' ?></p>
              </td>
              <td class="px-4 py-3">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium" style="background:<?= $stageTone[0] ?>;color:<?= $stageTone[1] ?>"><span class="w-1.5 h-1.5 rounded-full inline-block flex-shrink-0" style="background:<?= $stageTone[2] ?>"></span><?= $stageLabel ?></span>
              </td>
              <td class="px-4 py-3 text-right">
                <?php if (!empty($request['generated_file'])): ?>
                <button type="button" aria-label="Print certificate" title="Print certificate"
                        class="cert-print" onclick="event.stopPropagation();printCertificateDirect('<?= htmlspecialchars($request['id'], ENT_QUOTES, 'UTF-8') ?>')">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                </button>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$requests): ?>
            <tr><td colspan="4" class="text-center py-10 text-sm" style="color:#9B7A82">
              <?= ($certType !== 'all' || $certStage !== 'all') ? 'No certificates match this view.' : 'No certificate requests yet.' ?>
            </td></tr>
            <?php endif; ?>
            <tr id="cert-no-results" style="display:none"><td colspan="4" class="text-center py-10 text-sm" style="color:#9B7A82">No requests found</td></tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <?php if ($totalCertificatePages > 1): ?>
      <div class="px-4 py-3 border-t flex items-center justify-between" style="border-color:#E8D5B7;background:#FFF8F0;flex-shrink:0">
        <div class="text-xs" style="color:#9B7A82">
          Showing <?= $certificateOffset + 1 ?> to <?= min($certificateOffset + count($requests), $totalCertificateRequests) ?> of <?= $totalCertificateRequests ?> requests
        </div>
        <div class="flex items-center gap-2">
          <?php if ($certificatePage > 1): ?>
            <a href="<?= htmlspecialchars(certHref(['page' => $certificatePage - 1])) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Previous</a>
          <?php endif; ?>
          <?php
            $startPage = max(1, $certificatePage - 2);
            $endPage   = min($totalCertificatePages, $certificatePage + 2);
          ?>
          <?php if ($startPage > 1): ?>
            <a href="<?= htmlspecialchars(certHref(['page' => 1])) ?>" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">1</a>
            <?php if ($startPage > 2): ?><span class="px-2 py-1 text-xs" style="color:#9B7A82">...</span><?php endif; ?>
          <?php endif; ?>
          <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
            <a href="<?= htmlspecialchars(certHref(['page' => $i])) ?>" class="px-2 py-1 text-xs rounded border transition-colors <?= $i === $certificatePage ? 'bg-[var(--brand)] text-white' : 'hover:bg-[#F5E6CC]' ?>" style="color:<?= $i === $certificatePage ? '#FFF8F0' : 'var(--brand)' ?>;border-color:#E8D5B7"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($endPage < $totalCertificatePages): ?>
            <?php if ($endPage < $totalCertificatePages - 1): ?><span class="px-2 py-1 text-xs" style="color:#9B7A82">...</span><?php endif; ?>
            <a href="<?= htmlspecialchars(certHref(['page' => $totalCertificatePages])) ?>" class="px-2 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7"><?= $totalCertificatePages ?></a>
          <?php endif; ?>
          <?php if ($certificatePage < $totalCertificatePages): ?>
            <a href="<?= htmlspecialchars(certHref(['page' => $certificatePage + 1])) ?>" class="px-3 py-1 text-xs rounded border hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand);border-color:#E8D5B7">Next</a>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Detail pane: same empty state and card as Document Requests -->
    <div class="lg:col-span-2" style="display:flex;flex-direction:column;min-height:0">
      <div id="certificate-empty" class="flex-1 flex items-center justify-center bg-white rounded-2xl border text-center p-8" style="border-color:#E8D5B7;height:100%;min-height:0">
        <div>
          <svg class="mx-auto mb-3 opacity-20" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          <p class="text-sm" style="color:#9B7A82">Click a request to view details</p>
        </div>
      </div>

      <div id="certificate-panel" class="rd-card" style="display:none;flex:1 1 auto;min-height:0">
        <div class="rd-head">
          <div class="rd-head-text">
            <h3 id="cert-student" class="rd-student"></h3>
            <p id="cert-ref" class="rd-ref"></p>
          </div>
          <button type="button" onclick="resetCertificateForm()" class="rd-close" aria-label="Close details">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          </button>
        </div>
        <div id="cert-statusbar" class="rd-statusbar">
          <span id="cert-status-dot" class="rd-dot"></span>
          <span id="cert-status-text"></span>
        </div>

        <div class="rd-body">
          <p id="form-hint" class="rd-banner" style="margin-top:.85rem;background:#FFF8F0;color:#7A5C62;border:1px solid #E8D5B7"></p>

          <form method="POST" id="certificate-form" class="cf-form">
            <input type="hidden" name="certificate_action" value="generate_certificate">
            <input type="hidden" name="request_id" id="request-id">
            <?= csrfField() ?>

            <div class="cf-section">
              <h4 class="cf-section-title">Student</h4>
              <div class="cf-grid">
                <label class="cf-field cf-span">
                  <span class="cf-label">Student Name <i>*</i></span>
                  <input name="student_name" id="student-name" required class="form-input">
                </label>
                <label class="cf-field">
                  <span class="cf-label">LRN <i>*</i></span>
                  <input name="lrn" id="lrn" required class="form-input">
                </label>
                <label class="cf-field">
                  <span class="cf-label">Academic Year <i>*</i></span>
                  <input name="academic_year" id="academic-year" required class="form-input">
                </label>
              </div>
            </div>

            <div class="cf-section">
              <h4 class="cf-section-title">Certificate details</h4>

              <!-- Completion certificates carry the academic standing. -->
              <div id="cog-fields" class="cf-grid">
                <label class="cf-field">
                  <span class="cf-label">Track <i>*</i></span>
                  <input name="track" id="track" required class="form-input">
                </label>
                <label class="cf-field">
                  <span class="cf-label">Strand <i>*</i></span>
                  <input name="strand" id="strand" required class="form-input">
                </label>
                <label class="cf-field cf-span">
                  <span class="cf-label">Section <i>*</i></span>
                  <input name="section" id="section" class="form-input" placeholder="e.g. St. Augustine">
                </label>
                <label class="cf-field">
                  <span class="cf-label">Batch Rank <i>*</i></span>
                  <input name="batch_rank" id="batch-rank" class="form-input" inputmode="numeric">
                </label>
                <label class="cf-field">
                  <span class="cf-label">GWA <i>*</i></span>
                  <input name="gwa" id="gwa" class="form-input">
                </label>
                <label class="cf-field cf-span">
                  <span class="cf-label">Award / Distinction <i>*</i></span>
                  <input name="award" id="award" class="form-input">
                </label>
              </div>

              <div id="gmo-fields" class="cf-grid">
                <label class="cf-field">
                  <span class="cf-label">Grade Level <i>*</i></span>
                  <input name="grade_level" id="grade-level" type="number" min="1" max="12" step="1" inputmode="numeric" placeholder="1-12" class="form-input">
                </label>
              </div>

              <div class="cf-grid" style="margin-top:.55rem">
                <label class="cf-field cf-span">
                  <span class="cf-label">Purpose <i>*</i></span>
                  <input name="purpose" id="purpose" required class="form-input">
                  <span class="cf-hint">Taken from the student's request &mdash; edit if it needs correcting.</span>
                </label>
                <label class="cf-field">
                  <span class="cf-label">Certificate Date <i>*</i></span>
                  <input type="date" name="issue_date" id="issue-date" value="<?= date('Y-m-d') ?>" required class="form-input">
                </label>
              </div>
            </div>
          </form>
        </div>

        <div class="rd-foot">
          <p class="rd-foot-title">Actions</p>
          <div class="rd-actions">
            <button type="submit" form="certificate-form" class="btn-primary justify-center">Generate</button>
            <form method="POST" id="complete-form" class="hidden">
              <input type="hidden" name="certificate_action" value="complete_certificate">
              <input type="hidden" name="request_id" id="complete-request-id">
              <?= csrfField() ?>
              <button type="submit" id="complete-button" class="btn-success w-full justify-center">Mark Completed and Notify Student</button>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<div id="certificate-settings-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="certificate-settings-title">
  <div class="modal-box certificate-settings-box">
    <div class="certificate-settings-head">
      <div>
        <p class="certificate-settings-eyebrow">CERTIFICATE DESK</p>
        <h2 id="certificate-settings-title" class="text-lg font-semibold" style="color:var(--ink)">Templates &amp; instructions</h2>
        <p class="text-sm mt-1" style="color:#7A5C62">Manage the Word files used for generated certificates.</p>
      </div>
      <button type="button" onclick="closeModal('certificate-settings-modal')" class="rd-close" aria-label="Close template settings">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <div class="certificate-settings-body">
    <div class="certificate-template-grid">
      <?php foreach ($certificateTemplates as $templateKind => $templateConfig): $templatePath = __DIR__ . '/../templates/' . $templateConfig['filename']; ?>
      <section class="certificate-template-card">
        <div class="certificate-template-heading">
          <span class="certificate-template-icon" aria-hidden="true">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>
          </span>
          <div class="min-w-0">
            <h3 class="text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($templateConfig['label']) ?></h3>
            <p class="text-xs mt-0.5" style="color:#9B7A82">Word template</p>
          </div>
        </div>
        <div class="certificate-template-current">
          <span class="certificate-template-status-dot" style="background:<?= is_file($templatePath) ? '#059669' : '#DC2626' ?>"></span>
          <span class="certificate-template-current-text">
            <?php if (is_file($templatePath)): ?>
            <strong>Active</strong><span><?= htmlspecialchars($templateConfig['filename']) ?></span>
            <?php else: ?>
            <strong style="color:#B91C1C">Template missing</strong><span>Upload a valid .docx file to enable generation.</span>
            <?php endif; ?>
          </span>
          <?php if (is_file($templatePath)): ?><time class="certificate-template-date" datetime="<?= date(DATE_ATOM, filemtime($templatePath)) ?>"><?= date('M j, Y', filemtime($templatePath)) ?></time><?php endif; ?>
        </div>
        <?php if (is_file($templatePath)): ?>
        <a class="certificate-view-button" href="certificate_template_preview.php?kind=<?= urlencode($templateKind) ?>" target="_blank" rel="noopener">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
          View current template
        </a>
        <?php endif; ?>
        <form method="POST" enctype="multipart/form-data" class="certificate-template-form">
          <input type="hidden" name="certificate_action" value="upload_template">
          <input type="hidden" name="template_kind" value="<?= htmlspecialchars($templateKind) ?>">
          <?= csrfField() ?>
          <label class="certificate-file-label" for="template-file-<?= htmlspecialchars($templateKind) ?>">Choose replacement file</label>
          <input id="template-file-<?= htmlspecialchars($templateKind) ?>" type="file" name="certificate_template" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required class="certificate-file-input">
          <button type="submit" class="btn-primary text-sm certificate-upload-button">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5M12 3v12"/></svg>
            Upload template
          </button>
        </form>
        <details class="certificate-template-placeholders">
          <summary>Required placeholders <span><?= count($templateConfig['macros']) ?></span></summary>
          <div class="certificate-placeholder-list">
            <?php foreach ($templateConfig['macros'] as $macro): ?><code>{{<?= htmlspecialchars($macro) ?>}}</code><?php endforeach; ?>
          </div>
        </details>
      </section>
      <?php endforeach; ?>
    </div>

    <section class="certificate-usage">
      <div class="certificate-usage-heading">
        <span class="certificate-usage-icon" aria-hidden="true">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M9.6 9a2.5 2.5 0 1 1 4.2 1.8c-1.1 1-1.8 1.3-1.8 2.7M12 17h.01"/></svg>
        </span>
        <div><h3 class="text-sm font-semibold" style="color:var(--ink)">How to use</h3><p class="text-xs mt-0.5" style="color:#9B7A82">From template change to finished certificate</p></div>
      </div>
      <ol class="certificate-usage-steps">
        <li><span>1</span><p>In Word, keep each required placeholder exactly as shown, including both braces.</p></li>
        <li><span>2</span><p>Select the matching certificate type, choose a <code>.docx</code>, then upload it. Validation runs before replacement.</p></li>
        <li><span>3</span><p>Choose a <strong>Ready to prepare</strong> request, complete its fields, and select <strong>Generate</strong>.</p></li>
        <li><span>4</span><p>Review and print the certificate. After stamping, select <strong>Mark Completed and Notify Student</strong>.</p></li>
      </ol>
      <p class="certificate-usage-note">Maximum file size: 10 MB. Updating a template does not change certificates already generated.</p>
    </section>
  </div>
    <div class="certificate-settings-footer">
      <span>Only validated Word templates replace the active file.</span>
      <button type="button" class="btn-outline text-sm" onclick="closeModal('certificate-settings-modal')">Done</button>
    </div>
</div>
<div id="certificate-preview-modal" class="modal-overlay hidden">
  <div class="bg-white rounded-2xl shadow-2xl w-full max-w-5xl h-[90vh] flex flex-col overflow-hidden">
    <div class="px-5 py-4 border-b flex items-center justify-between flex-shrink-0" style="border-color:#E8D5B7;background:#FFF8F0">
      <div><h2 class="font-semibold" style="color:var(--ink)">Certificate Preview</h2><p class="text-xs mt-1" style="color:#9B7A82">Review the document before printing.</p></div>
      <div class="flex items-center gap-2"><button type="button" onclick="printCertificatePreview()" class="btn-primary text-sm">Print</button><button type="button" onclick="closeModal('certificate-preview-modal')" class="btn-outline text-sm">Close</button></div>
    </div>
    <iframe id="certificate-preview-frame" title="Certificate preview" class="w-full flex-1 min-h-0 border-0" src="about:blank"></iframe>
  </div>
</div>
<div id="certificate-print-loading" class="fixed inset-0 z-[80] hidden items-center justify-center" style="background:rgba(61,0,16,.35);backdrop-filter:blur(2px)">
  <div class="bg-white rounded-2xl shadow-2xl px-7 py-6 text-center" style="min-width:220px">
    <div class="mx-auto mb-3 w-10 h-10 rounded-full border-4" style="border-color:#F5E6CC;border-top-color:var(--brand);animation:certificate-spin .8s linear infinite"></div>
    <p class="text-sm font-semibold" style="color:var(--ink)">Preparing certificate</p>
    <p class="text-xs mt-1" style="color:#9B7A82">Loading the print-ready document...</p>
  </div>
</div>
<style>
  .certificate-settings-box {
    width:min(50rem, calc(100vw - 2rem)); max-width:calc(100vw - 2rem);
    height:min(48rem, calc(100vh - 2rem)); max-height:calc(100vh - 2rem);
    padding:0; display:flex; flex-direction:column; overflow:hidden;
  }
  .certificate-settings-trigger { flex:0 0 auto; }
  .certificate-settings-head {
    display:flex; align-items:flex-start; justify-content:space-between; gap:1rem;
    padding:1.25rem 1.5rem; border-bottom:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0;
  }
  .certificate-settings-eyebrow { margin:0 0 .25rem; color:var(--brand); font-size:.62rem; font-weight:700; letter-spacing:.08em; }
  .certificate-settings-body { padding:1.25rem 1.5rem; overflow-y:auto; flex:1; min-height:0; }
  .certificate-template-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.85rem; }
  .certificate-template-card { min-width:0; padding:1rem; border:1px solid #E8D5B7; border-radius:.5rem; background:#FFFFFF; }
  .certificate-template-heading { display:flex; align-items:center; gap:.65rem; }
  .certificate-template-icon, .certificate-usage-icon {
    display:inline-flex; align-items:center; justify-content:center; flex:0 0 auto;
    width:2.25rem; height:2.25rem; border-radius:.5rem; color:var(--brand); background:#FFF0F2;
  }
  .certificate-template-current {
    display:flex; align-items:flex-start; gap:.55rem; margin-top:.85rem; padding:.65rem .7rem;
    border:1px solid #F0E4D7; border-radius:.4rem; background:#FFFDFA;
  }
  .certificate-template-status-dot { width:.48rem; height:.48rem; margin-top:.28rem; border-radius:50%; flex:0 0 auto; }
  .certificate-template-current-text { display:grid; gap:.12rem; min-width:0; flex:1; font-size:.68rem; color:#7A5C62; }
  .certificate-template-current-text strong { color:#065F46; font-size:.7rem; }
  .certificate-template-current-text span { overflow-wrap:anywhere; }
  .certificate-template-date { flex:0 0 auto; color:#9B7A82; font-size:.63rem; }
  .certificate-template-form { display:grid; gap:.45rem; margin-top:.85rem; }
  .certificate-file-label { font-size:.68rem; font-weight:600; color:var(--ink); }
  .certificate-file-input {
    display:block; width:100%; min-width:0; padding:.5rem; border:1px dashed #D4B9A0; border-radius:.4rem;
    background:#FFFDFA; color:#7A5C62; font-size:.68rem;
  }
  .certificate-file-input::file-selector-button {
    margin-right:.5rem; padding:.35rem .55rem; border:0; border-radius:.3rem;
    background:#F5E6CC; color:var(--brand); font-size:.66rem; font-weight:600; cursor:pointer;
  }
  .certificate-upload-button { display:flex; align-items:center; justify-content:center; width:100%; margin-top:.1rem; }
  .certificate-template-placeholders { margin-top:.8rem; padding-top:.65rem; border-top:1px solid #F5E6CC; }
  .certificate-view-button { display:inline-flex; align-items:center; gap:.4rem; margin-top:.7rem; color:var(--brand); font-size:.68rem; font-weight:600; text-decoration:none; }
  .certificate-view-button:hover { text-decoration:underline; }
  .certificate-template-placeholders summary { display:flex; align-items:center; gap:.45rem; color:#7A5C62; font-size:.68rem; font-weight:600; cursor:pointer; list-style:none; }
  .certificate-template-placeholders summary::-webkit-details-marker { display:none; }
  .certificate-template-placeholders summary::after { content:""; width:.42rem; height:.42rem; margin-left:auto; border-right:1.5px solid currentColor; border-bottom:1.5px solid currentColor; transform:rotate(45deg) translateY(-2px); transition:transform .16s ease; }
  .certificate-template-placeholders[open] summary::after { transform:rotate(225deg) translateY(-2px); }
  .certificate-template-placeholders summary span { display:inline-flex; align-items:center; justify-content:center; min-width:1.2rem; height:1.2rem; padding:0 .25rem; border-radius:999px; background:#F5E6CC; color:var(--brand); font-size:.6rem; }
  .certificate-placeholder-list { display:flex; flex-wrap:wrap; gap:.3rem; padding-top:.65rem; }
  .certificate-placeholder-list code { padding:.18rem .35rem; border-radius:.25rem; background:#FFF0F2; color:#800020; font-size:.62rem; overflow-wrap:anywhere; }
  .certificate-usage { margin-top:1rem; padding:1rem; border:1px solid #E8D5B7; border-radius:.5rem; background:#FFF8F0; }
  .certificate-usage-heading { display:flex; align-items:center; gap:.65rem; }
  .certificate-usage-icon { background:#F5E6CC; }
  .certificate-usage-steps { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.65rem 1rem; margin:.85rem 0 0; padding:0; list-style:none; }
  .certificate-usage-steps li { display:flex; align-items:flex-start; gap:.55rem; min-width:0; color:#7A5C62; font-size:.68rem; line-height:1.5; }
  .certificate-usage-steps li > span { display:inline-flex; align-items:center; justify-content:center; width:1.25rem; height:1.25rem; flex:0 0 auto; border-radius:50%; background:var(--brand); color:#FFFFFF; font-size:.62rem; font-weight:700; }
  .certificate-usage-steps p { margin:0; }
  .certificate-usage-note { margin:.85rem 0 0; padding-top:.65rem; border-top:1px solid #E8D5B7; color:#9B7A82; font-size:.64rem; }
  .certificate-settings-footer { display:flex; align-items:center; justify-content:space-between; gap:1rem; padding:.85rem 1.5rem; border-top:1px solid #E8D5B7; background:#FFFDFA; color:#9B7A82; font-size:.65rem; flex-shrink:0; }
  @media (max-width:640px) {
    .certificate-desk-head { flex-wrap:wrap; }
    .certificate-settings-trigger { padding:.5rem .75rem; }
    .certificate-settings-head { padding:1rem; }
    .certificate-settings-body { padding:1rem; }
    .certificate-template-grid, .certificate-usage-steps { grid-template-columns:1fr; }
    .certificate-settings-footer { padding:.75rem 1rem; }
    .certificate-template-date { font-size:.58rem; }
  }
  .cert-print {
    display:inline-flex; align-items:center; justify-content:center;
    width:2rem; height:2rem; border-radius:.5rem; color:var(--brand);
    border:1px solid #E8D5B7; background:#FFFFFF;
  }
  .cert-print:hover { background:#F5E6CC; }

  /* ---- Credentials form ---- */
  .cf-form { display:flex; flex-direction:column; gap:.25rem; }
  .cf-section { padding:.85rem 0; }
  .cf-section + .cf-section { border-top:1px solid #F5E6CC; }
  .cf-section:first-child { padding-top:.35rem; }
  .cf-section-title {
    margin:0 0 .5rem; font-size:.63rem; font-weight:700;
    letter-spacing:.06em; text-transform:uppercase; color:#9B7A82;
  }
  /* Short fields sit two to a row so the panel is not one long column. */
  .cf-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.55rem .6rem; }
  .cf-field { display:flex; flex-direction:column; gap:.2rem; min-width:0; }
  .cf-span { grid-column:1 / -1; }
  .cf-label { font-size:.7rem; font-weight:600; color:var(--ink); }
  .cf-label i { color:var(--brand); font-style:normal; }
  .cf-hint { font-size:.66rem; color:#9B7A82; }
  .cf-field .form-input { padding:.45rem .6rem; font-size:.8rem; }
  @media (max-width:520px) { .cf-grid { grid-template-columns:1fr; } }
  @keyframes certificate-spin { to { transform:rotate(360deg); } }
</style>
<script>
let certificateLoadingTimeout;

function showCertificateLoading() {
  const loader = document.getElementById('certificate-print-loading');
  if (loader) loader.classList.remove('hidden');
  if (loader) loader.classList.add('flex');
  clearTimeout(certificateLoadingTimeout);
  certificateLoadingTimeout = setTimeout(hideCertificateLoading, 20000);
}

function hideCertificateLoading() {
  const loader = document.getElementById('certificate-print-loading');
  if (loader) {
    loader.classList.add('hidden');
    loader.classList.remove('flex');
  }
  clearTimeout(certificateLoadingTimeout);
}

function openCertificatePreview(requestId) {
  const frame = document.getElementById('certificate-preview-frame');
  showCertificateLoading();
  frame.onload = hideCertificateLoading;
  frame.src = 'certificate_preview.php?request_id=' + encodeURIComponent(requestId);
  openModal('certificate-preview-modal');
}

function printCertificateDirect(requestId) {
  const frame = document.getElementById('certificate-preview-frame');
  if (!frame) {
    return;
  }
  showCertificateLoading();
  frame.onload = function () {
    hideCertificateLoading();
    setTimeout(function () {
      printCertificatePreview();
    }, 700);
  };
  frame.src = 'certificate_preview.php?request_id=' + encodeURIComponent(requestId);
}

function printCertificatePreview() {
  const frame = document.getElementById('certificate-preview-frame');
  if (frame && frame.contentWindow) {
    frame.contentWindow.focus();
    frame.contentWindow.print();
    return;
  }
}

function selectCertificate(request) {
  document.querySelectorAll('.cert-row').forEach(row => row.style.background = '');
  const selectedRow = Array.from(document.querySelectorAll('.cert-row')).find(row => row.dataset.id === request.id);
  if (selectedRow) selectedRow.style.background = '#FFF0F0';
  const kind = /good moral/i.test(request.type) ? 'gmo' : 'cog';
  document.getElementById('cert-student').textContent = request.student;
  document.getElementById('cert-ref').textContent = request.id + ' \u00b7 ' + (kind === 'cog' ? 'Certificate of Completion' : 'Good Moral Certificate');
  // Stage band, in the same colours as the badge in the table.
  const stage = request.completed_at ? ['Completed', '#D1FAE5', '#065F46', '#10B981']
              : (request.certificate_id ? ['Generated', '#FEF3C7', '#92400E', '#F59E0B']
              : ['Ready to prepare', '#F3F4F6', '#4B5563', '#9CA3AF']);
  document.getElementById('cert-statusbar').style.background = stage[1];
  document.getElementById('cert-status-text').textContent = stage[0];
  document.getElementById('cert-status-text').style.color = stage[2];
  document.getElementById('cert-status-dot').style.background = stage[3];
  document.getElementById('request-id').value = request.id;
  document.getElementById('complete-request-id').value = request.id;
  // A previously generated certificate stored track and strand joined as
  // "Track / Strand"; split it back apart so both fields repopulate.
  const savedPair = (request.cert_track_strand || '').split('/');
  document.getElementById('track').value = (savedPair[0] || '').trim() || request.track || '';
  document.getElementById('strand').value = (savedPair[1] || '').trim() || request.strand || '';
  document.getElementById('batch-rank').value = request.cert_batch_rank || '';
  document.getElementById('gwa').value = request.cert_gwa || '';
  document.getElementById('award').value = request.cert_award || '';
  document.getElementById('student-name').value = request.student || '';
  if (request.cert_issue_date) document.getElementById('issue-date').value = request.cert_issue_date;
  // request.section is populated from a previously generated certificate; it will
  // also pick up a student-supplied section automatically if that is added later.
  document.getElementById('section').value = request.section || '';
  document.getElementById('lrn').value = request.cert_lrn || request.account_student_id || request.studentId || '';
  document.getElementById('academic-year').value = request.cert_academic_year || request.school_year || request.account_academic_year || '';
  document.getElementById('purpose').value = request.cert_purpose || request.purpose || '';
  document.getElementById('grade-level').value = request.cert_grade_level || request.grade_level || request.current_level || request.account_year || '';
  document.getElementById('cog-fields').style.display = kind === 'cog' ? '' : 'none';
  document.getElementById('gmo-fields').style.display = kind === 'gmo' ? '' : 'none';
  // Available for any generated certificate, completed or not.
  document.getElementById('complete-form').classList.toggle('hidden', !request.certificate_id);
  document.getElementById('complete-button').textContent = request.completed_at ? 'Mark Completed Again and Re-notify' : 'Mark Completed and Notify Student';
  document.getElementById('certificate-empty').style.display = 'none';
  document.getElementById('certificate-panel').style.display = '';
  document.getElementById('form-hint').textContent = request.certificate_id ? (request.completed_at ? 'This certificate is completed. You may review its record.' : 'Saved details are loaded below. Generate again to reprint with any edits — this will not undo a completed mark.') : 'Enter the required admin credentials, then generate the Word certificate.';
}

// Same live search as Document Requests: rows narrow as you type, and a date
// heading with nothing left under it hides too.
document.addEventListener('DOMContentLoaded', () => {
  const search = document.getElementById('cert-search');
  if (!search) return;
  search.addEventListener('input', () => {
    const q = search.value.trim().toLowerCase();
    let any = false;
    document.querySelectorAll('.cert-row').forEach(row => {
      const show = row.dataset.search.includes(q);
      row.style.display = show ? '' : 'none';
      if (show) any = true;
    });
    document.querySelectorAll('.cert-group').forEach(head => {
      const populated = Array.from(document.querySelectorAll('.cert-row'))
        .some(r => r.dataset.group === head.dataset.group && r.style.display !== 'none');
      head.style.display = populated ? '' : 'none';
    });
    const none = document.getElementById('cert-no-results');
    if (none) none.style.display = (any || !document.querySelector('.cert-row')) ? 'none' : '';
  });
});

function resetCertificateForm() {
  document.querySelectorAll('.cert-row').forEach(row => row.style.background = '');
  const form = document.getElementById('certificate-form');
  if (form) form.reset();
  document.getElementById('request-id').value = '';
  document.getElementById('complete-request-id').value = '';
  document.getElementById('cog-fields').style.display = '';
  document.getElementById('gmo-fields').style.display = '';
  document.getElementById('complete-form').classList.add('hidden');
  document.getElementById('certificate-panel').style.display = 'none';
  document.getElementById('certificate-empty').style.display = '';
}

document.addEventListener('DOMContentLoaded', () => {
  const message = document.getElementById('toast-message-data');
  if (!message) return;

  const type = message.dataset.type || 'info';
  if (typeof showToast === 'function') showToast(message.textContent.trim(), type);
  if (type === 'success') resetCertificateForm();
  message.remove();
});
</script>
<?php include '../includes/layout_end.php'; ?>
