<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$user = $user ?? currentUser();
$pageTitle = 'Request Document';

// Ensure database schema is up-to-date
$db = getDBConnection();
ensureRequestsDeletedAtColumn($db);

$submitted = false;
$refNo = '';
$selectedDoc = null;

$docTypes = getDocumentTypes($db, 'request');
$certificateOptions = getCertificateOptionLists($db);

// Requests the student already has in progress, keyed by document type name.
// A claimed or invalid request is finished business, so it never blocks a new one.
$existingByType = [];
try {
    $stmt = $db->prepare("SELECT id, type, status, date FROM document_requests WHERE studentId = ? AND deleted_at IS NULL AND status NOT IN ('Claimed', 'Invalid') ORDER BY date DESC");
    $stmt->execute([$user['studentId'] ?? '']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = strtolower(trim((string) $row['type']));
        if (!isset($existingByType[$key])) {
            $existingByType[$key] = $row; // most recent wins
        }
    }
} catch (Exception $e) {
    $existingByType = [];
}

// Same list keyed by document slug, so the browser can look it up from the selected card.
$existingByDoc = [];
foreach ($docTypes as $doc) {
    $key = strtolower(trim($doc['name']));
    if (isset($existingByType[$key])) {
        $existingByDoc[$doc['id']] = [
            'id' => $existingByType[$key]['id'],
            'status' => $existingByType[$key]['status'],
            'date' => date('M d, Y', strtotime((string) $existingByType[$key]['date'])),
        ];
    }
}

$uploadedFileName = '';
$uploadError = '';
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['doc_id'])) {
    $docId = $_POST['doc_id'] ?? '';
    $selectedDoc = getDocumentTypeBySlug($db, $docId);

    $submittedPurpose = trim($_POST['purpose'] ?? '');
    $submittedCopies = 1;
    $submittedUrgency = $_POST['urgency'] ?? 'regular';
    $submittedAddress = trim($_POST['address'] ?? '');
    $submittedRemarks = trim($_POST['remarks'] ?? '');
    $submittedAcademicYear = trim($_POST['academic_year'] ?? ($user['academic_year'] ?? ''));
    $submittedGradeLevel = trim($_POST['grade_level'] ?? '');
    $submittedAdviser = trim($_POST['adviser'] ?? '');
    $submittedTrack = trim($_POST['track'] ?? '');
    $submittedStrand = trim($_POST['strand'] ?? '');

    $uploadFile = null;
    if (!empty($_FILES['uploaded_file']['name'])) {
        $uploadFile = $_FILES['uploaded_file'];
    }

    if ($uploadFile) {
        $stored = storeSafeUpload($uploadFile, __DIR__ . '/uploads', INPUT_UPLOAD_EXTENSIONS, INPUT_MAX_UPLOAD_BYTES);
        if (!$stored['ok']) {
            // A refused attachment must stop the request; it used to save without the file.
            $uploadError = $stored['error'] ?? 'Unable to save the uploaded file.';
            $formError = $uploadError;
        } elseif (empty($stored['skipped'])) {
            $uploadedFileName = $stored['filename'];
        }
    }

    // Only the SF10 must arrive with its request form; every other document may be sent without one.
    if ($selectedDoc && ($selectedDoc['slug'] ?? '') === 'tor' && $uploadedFileName === '' && $formError === '') {
        $formError = 'Please attach the request form given to you by the school asking for your Form 137 / SF10.';
    }

    $isGoodMoralRequest = $selectedDoc && ($selectedDoc['slug'] === 'gmc' || stripos($selectedDoc['name'], 'good moral') !== false);
    $isCompletionRequest = $selectedDoc && ($selectedDoc['slug'] === 'cog' || stripos($selectedDoc['name'], 'certificate of completion') !== false);
    if (($isGoodMoralRequest || $isCompletionRequest) && $submittedAcademicYear === '') {
      $formError = 'Please enter the academic year for your certificate request.';
    }

    if ($isGoodMoralRequest && (!ctype_digit($submittedGradeLevel) || (int) $submittedGradeLevel < 1 || (int) $submittedGradeLevel > 12)) {
      $formError = 'Please enter a valid grade level from 1 to 12 for your Good Moral request.';
    }

    // A second request for a document that is still in progress is only allowed when the
    // student confirmed it should replace the existing one.
    $replaceRequestId = trim($_POST['replace_request_id'] ?? '');
    $existingRequest = $selectedDoc ? ($existingByDoc[$selectedDoc['id']] ?? null) : null;
    if ($existingRequest && $replaceRequestId !== $existingRequest['id']) {
      $formError = 'You already have an active request for this document (' . $existingRequest['id'] . '). Please confirm whether it should be replaced before submitting again.';
    }

    if ($selectedDoc && $formError === '') {
        // Extract processing days from catalog
        $daysNum = (int) ($selectedDoc['processing_days'] ?? 3);
        $claimBy = date('M d, Y', strtotime('+' . $daysNum . ' days'));

        try {
            $db = getDBConnection();
            if (!isset($user)) {
                throw new Exception('User session not found');
            }
            $stmt = $db->prepare('INSERT INTO document_requests (id, student, studentId, type, purpose, date, status, copies, remarks, accountantCleared, uploaded_file, school_year, grade_level, adviser, track, strand) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

            // Two students submitting at the same moment can read the same
            // highest number, so a duplicate is retried with a fresh one.
            $attempt = 0;
            while (true) {
                $refNo = nextRequestReference($db);
                try {
                    $stmt->execute([
                $refNo,
                $user['name'],
                $user['studentId'] ?? '',
                $selectedDoc['name'],
                $submittedPurpose,
                date('Y-m-d'),
                'Pending',
                $submittedCopies,
                $submittedRemarks,
                0,
                $uploadedFileName,
                $submittedAcademicYear,
                $submittedGradeLevel !== '' ? $submittedGradeLevel : null,
                $submittedAdviser,
                $submittedTrack,
                $submittedStrand,
                    ]);
                    break;
                } catch (PDOException $e) {
                    // 23000 is a duplicate key; anything else is a real failure.
                    if ($e->getCode() !== '23000' || ++$attempt >= 5) {
                        throw $e;
                    }
                }
            }
            $submitted = true;

            // The student confirmed this replaces their earlier request, so retire that one.
            $isReplacement = $existingRequest && $replaceRequestId === $existingRequest['id'];
            if ($isReplacement) {
                $replaceStmt = $db->prepare('UPDATE document_requests SET deleted_at = CURRENT_TIMESTAMP WHERE id = ? AND studentId = ? AND deleted_at IS NULL');
                $replaceStmt->execute([$existingRequest['id'], $user['studentId'] ?? '']);
                addLog($db, $user['name'], $user['role'], 'Replaced Document Request', 'request', $existingRequest['id'] . ' replaced by ' . $refNo . ' - ' . $selectedDoc['name']);
            }

            // Create notifications for admin and superadmin
            try {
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
            } catch (Exception $e) {
                // Table already exists
            }

            // A replaced request is a change to work the registrar may already
            // have started, so it is announced differently from a brand new one.
            $staffNotifTitle = $isReplacement ? 'Request Changed by Student' : 'New Document Request';
            $staffNotifType  = $isReplacement ? 'request_update' : 'request_new';
            $staffNotifBody  = $isReplacement
                ? $user['name'] . ' replaced request ' . $existingRequest['id'] . ' with a new ' . $selectedDoc['name'] . ' request (' . $refNo . ').'
                : 'New ' . $selectedDoc['name'] . ' request from ' . $user['name'];

            // Create notification for admin
            $adminNotifStmt = $db->prepare("INSERT INTO admin_notifications (title, message, type, related_id, related_type, is_read, role) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $adminNotifStmt->execute([
                $staffNotifTitle,
                $staffNotifBody,
                $staffNotifType,
                $refNo,
                'request',
                0,
                'admin'
            ]);

            // Create notification for superadmin
            $superadminNotifStmt = $db->prepare("INSERT INTO admin_notifications (title, message, type, related_id, related_type, is_read, role) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $superadminNotifStmt->execute([
                $staffNotifTitle,
                $staffNotifBody,
                $staffNotifType,
                $refNo,
                'request',
                0,
                'superadmin'
            ]);

            // Confirmation notification for the student. Its own type, so the
            // notification toast stays silent for it — the student just made
            // this request and lands on the confirmation slip. It still shows
            // in the notifications tab like everything else.
            insertStudentNotification(
                $db,
                (int) $user['id'],
                $refNo,
                'request_submitted',
                'Document Request Submitted',
                'Your ' . $selectedDoc['name'] . ' request has been successfully submitted and is now pending review.'
            );
            
            // Send email notification to student
            $notifTitle = 'Document Request Submitted';
            $notifMessage = 'Your ' . $selectedDoc['name'] . ' request has been successfully submitted and is now pending review.';
            if (userWantsNotification($db, (int) $user['id'], 'notify_request_updates')
                && isset($user['email']) && !empty($user['email'])) {
                sendNotificationEmail($user['email'], $user['name'], $notifTitle, $notifMessage);
            }

            // Log the document request submission
            if (isset($user)) {
                addLog($db, $user['name'], $user['role'], 'Submitted Document Request', 'request', $refNo . ' - ' . $selectedDoc['name']);
            }

        } catch (Throwable $e) {
            // Previously this was swallowed and the student still got a slip
            // for a request that was never saved. Now it says so.
            error_log('Request save error: ' . $e->getMessage());
            $submitted = false;
            $formError = 'Your request could not be saved. Please try again, or contact the Registrar\'s Office if it keeps happening.';
        }

        // The slip describes a saved request, so it is only built once the
        // row is actually in the database.
        if ($submitted) {
            $slipId = 'SLIP-' . substr($refNo, 4);
            $_SESSION['latest_slip'] = [
                'id' => $slipId,
                'reqId' => $refNo,
                'type' => $selectedDoc['name'],
                'date' => date('M d, Y'),
                'issuedBy' => 'Registrar Office',
                'claimBy' => $claimBy,
                'days' => $daysNum,
                'status' => 'Pending',
                'fee' => $selectedDoc['fee'],
                'purpose' => $submittedPurpose,
                'address' => $submittedAddress,
                'remarks' => $submittedRemarks,
                'uploadedFile' => $uploadedFileName,
                'academicYear' => $submittedAcademicYear,
                'gradeLevel' => $submittedGradeLevel,
                'adviser' => $submittedAdviser,
                'track' => $submittedTrack,
                'strand' => $submittedStrand,
            ];

            if (!isset($_SESSION['student_slips'])) {
                $_SESSION['student_slips'] = [];
            }
            $_SESSION['student_slips'][$slipId] = $_SESSION['latest_slip'];

            // Plain toast on the confirmation page instead of the notification toast.
            $_SESSION['message'] = 'Request submitted. Reference no. ' . $refNo;
            $_SESSION['message_type'] = 'success';

            // Auto-redirect to confirmation slip
            header("Location: confirmation.php?slip=" . urlencode($slipId));
            exit();
        }
    }
}

include '../includes/layout.php';
?>

<style>
  .request-page { width:100%; }
  .request-page-header { margin-bottom:1.25rem; }
  .request-stepper { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); align-items:center; gap:0; padding:1rem 1.25rem; margin-bottom:1.5rem; border:1px solid #E8D5B7; border-radius:.75rem; background:#fff; }
  .request-step-item { display:flex; justify-content:center; min-width:0; }
  .request-step-label { display:flex; flex-direction:column; align-items:center; text-align:center; }
  .request-stepper .step-line { width:100%; margin:0 .75rem; }
  .request-doc-heading { display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:.75rem; }
  .request-doc-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.75rem; margin-bottom:1.25rem; }
  .request-doc-card { min-height:7.25rem; display:flex; flex-direction:column; justify-content:space-between; }
  .request-doc-card > div:first-child { min-height:3rem; }
  .request-doc-card p { overflow-wrap:anywhere; }
  .request-form { display:flex; flex-direction:column; gap:1.25rem; }
  .request-form-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; }
  .request-field { min-width:0; }
  .request-field label { display:block; min-height:1.25rem; }
  .request-field .form-input { min-height:2.75rem; }
  .request-field-span-2 { grid-column:1 / -1; }
  .request-certificate-panel { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; padding:1.25rem; border:1px solid #E8D5B7; border-radius:.875rem; background:#FFF8F0; }
  .request-certificate-panel > .request-field { min-width:0; }
  .request-panel-heading { grid-column:1 / -1; margin:0; color:var(--ink); font-size:.8rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
  .request-upload-panel { padding:1.25rem; border:1px solid #E8D5B7; border-radius:1rem; background:#FFF8F0; }
  /* Requirements step: checklist and upload sit side by side inside the one card */
  .request-requirements-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1.5rem; align-items:stretch; }
  .request-requirements-grid > * { min-width:0; }
  /* The upload box grows to fill whatever height the requirements list needs */
  .request-upload-col { display:flex; flex-direction:column; }
  .request-upload-col #upload-container { flex:1 1 auto; display:flex; flex-direction:column; justify-content:center; min-height:11rem; }
  .request-form-actions { display:flex; align-items:center; justify-content:space-between; gap:1rem; padding-top:.25rem; }
  .request-step-actions { display:flex; align-items:center; justify-content:space-between; gap:1rem; }
  .request-step-actions .btn-primary { min-width:7.25rem; justify-content:center; }
  @media (max-width:900px) {
    .request-requirements-grid { grid-template-columns:1fr; }
  }
  @media (max-width:640px) {
    .request-stepper { padding:.75rem .5rem; }
    .request-stepper .step-line { margin-left:.35rem; margin-right:.35rem; }
    .request-doc-grid { grid-template-columns:1fr; }
    .request-doc-heading { align-items:flex-start; flex-direction:column; }
    .request-form-grid, .request-certificate-panel { grid-template-columns:1fr; }
    .request-panel-heading, .request-field-span-2 { grid-column:auto; }
    .request-form-actions { flex-wrap:wrap; }
    .request-step-actions { flex-wrap:wrap; }
    .request-step-actions .btn-primary { margin-left:auto; }
  }
</style>

<div class="student-page-shell request-page">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Request Document</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Submit an official document request through the Registrar's Office</p>
  </div>

  <?php if ($formError !== ''): ?><div class="mb-4 rounded-xl border px-4 py-3 text-sm" style="border-color:#FCA5A5;background:#FEF2F2;color:#991B1B"><?= htmlspecialchars($formError) ?></div><?php endif; ?>

  <?php if ($submitted): ?>
  <!-- Success state -->
  <div class="max-w-lg mx-auto text-center py-12">
    <div class="w-20 h-20 rounded-full flex items-center justify-center mx-auto mb-5" style="background:#D1FAE5">
      <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#065F46" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
    </div>
    <h2 class="text-xl font-bold mb-2" style="color:var(--ink)">Request Submitted!</h2>
    <p class="text-sm mb-2" style="color:#7A5C62">Your request for <strong><?= htmlspecialchars($selectedDoc['name'] ?? '') ?></strong> has been submitted.</p>
    <p class="text-sm mb-6" style="color:#7A5C62">Reference No: <strong class="font-mono" style="color:var(--brand)"><?= $refNo ?></strong></p>
    <div class="p-4 rounded-2xl text-sm text-left mb-6" style="background:#FFF8F0;border:1px solid #E8D5B7">
      <p class="font-semibold mb-2" style="color:var(--ink)">What happens next?</p>
      <?php foreach (['Your request is being reviewed by the Registrar','The Accountant will verify your clearance',"You'll receive a notification when your document is ready",'Present your Confirmation Slip upon claiming'] as $i => $step): ?>
      <div class="flex items-start gap-2 mb-2">
        <span class="w-5 h-5 rounded-full flex-shrink-0 flex items-center justify-center text-xs font-bold" style="background:var(--brand);color:#FFF8F0"><?= $i+1 ?></span>
        <span style="color:#7A5C62"><?= htmlspecialchars($step) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="flex flex-wrap gap-3">
      <a href="request.php" class="btn-primary">Submit Another Request</a>
      <?php if (!empty($_SESSION['latest_slip'])): ?>
      <a href="confirmation.php?slip=<?= urlencode($_SESSION['latest_slip']['id']) ?>" class="btn-outline">View Confirmation Slip</a>
      <?php endif; ?>
    </div>
  </div>

  <?php elseif (empty($docTypes)): ?>
  <div class="bg-white rounded-2xl border p-8 text-center" style="border-color:#E8D5B7">
    <p class="text-sm font-medium" style="color:var(--ink)">No document types available</p>
    <p class="text-xs mt-2" style="color:#9B7A82">The registrar has not published any requestable documents yet. Please check announcements or visit the office.</p>
  </div>

  <?php else: ?>
  <!-- Stepper (visual only) -->
  <div class="request-stepper" id="stepper">
    <?php foreach (['Select Document','Requirements','Fill in Form','Submit & Confirm'] as $i => $step): ?>
    <div class="request-step-item">
      <div class="request-step-label">
        <div class="w-8 h-8 rounded-full flex items-center justify-center text-sm font-bold step-circle-<?= $i ?>"
             style="background:<?= $i===0 ? 'var(--brand)' : '#E8D5B7' ?>;color:<?= $i===0 ? '#FFF8F0' : '#9B7A82' ?>">
          <?= $i+1 ?>
        </div>
        <span class="text-xs mt-1.5 font-medium hidden sm:block" style="color:<?= $i===0 ? 'var(--brand)' : '#9B7A82' ?>"><?= $step ?></span>
      </div>
    </div>
    <?php if ($i < 3): ?><div class="h-0.5 step-line" style="background:#E8D5B7"></div><?php endif; ?>
    <?php endforeach; ?>
  </div>

  <!-- Step 0: Select document (shown by default) -->
  <div id="step-0">
    <div class="request-doc-heading">
      <div>
        <h2 class="text-base font-semibold" style="color:var(--ink)">Select Document Type</h2>
        <p class="text-xs mt-1" style="color:#9B7A82">Choose the document you need to request.</p>
      </div>
    </div>
    <div class="request-doc-grid">
      <?php foreach ($docTypes as $doc): ?>
      <button type="button" onclick="selectDoc('<?= $doc['id'] ?>')"
              id="doc-btn-<?= $doc['id'] ?>"
              class="request-doc-card text-left p-4 rounded-xl border-2 transition-all hover:shadow-md"
              style="border-color:#E8D5B7;background:#FFFFFF">
        <div class="flex items-start justify-between gap-2">
          <div class="flex items-start gap-3">
            <div class="w-8 h-8 rounded-lg flex items-center justify-center mt-0.5 flex-shrink-0 doc-icon-<?= $doc['id'] ?>" style="background:#F5E6CC;color:var(--brand)">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/></svg>
            </div>
            <div>
              <p class="text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($doc['name']) ?></p>
              <p class="text-xs mt-0.5" style="color:#9B7A82"><?= htmlspecialchars($doc['desc']) ?></p>
            </div>
          </div>
          <svg class="doc-check-<?= $doc['id'] ?> hidden flex-shrink-0 mt-1" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="flex items-center gap-3 mt-3 pt-3 border-t" style="border-color:#F5E6CC">
          <span class="text-xs font-semibold" style="color:var(--brand)"><?= htmlspecialchars($doc['fee']) ?></span>
          <span class="text-xs" style="color:#9B7A82">•</span>
          <span class="text-xs" style="color:#9B7A82"><?= htmlspecialchars($doc['days']) ?></span>
        </div>
      </button>
      <?php endforeach; ?>
    </div>
    <div class="request-step-actions">
      <div></div>
      <button type="button" id="step0-next" disabled onclick="proceedFromStep0()"
              class="btn-primary opacity-40" style="pointer-events:none">
        Continue <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
      </button>
    </div>
  </div>

  <!-- Steps 1-3 share one form so the uploaded file survives until submit -->
  <form method="POST" id="final-form" enctype="multipart/form-data">

  <!-- Step 1: Requirements -->
  <div id="step-1" style="display:none">
    <div class="flex items-center gap-3 p-4 rounded-2xl mb-5" style="background:#F5E6CC">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
      <div>
        <p class="text-sm font-semibold" style="color:var(--ink)" id="s1-docname">—</p>
        <p class="text-xs" style="color:#9B7A82" id="s1-docmeta">—</p>
      </div>
    </div>
    <div class="rounded-2xl border p-5 mb-5" style="border-color:#E8D5B7;background:#FFF8F0">
      <div class="request-requirements-grid">
      <div>
        <p class="text-sm font-semibold mb-4" style="color:var(--ink)">Required Documents</p>
        <div class="space-y-3" id="requirements-list"></div>
      </div>

      <div class="request-upload-col">
      <label class="flex items-center gap-2 text-sm font-semibold mb-4" style="color:var(--ink)">
        <span>Upload Photo or Document <span id="upload-required-mark" style="color:var(--brand)">*</span></span>
        <span id="upload-done-mark" class="hidden">
          <span class="w-5 h-5 rounded-md flex items-center justify-center" style="background:var(--brand)">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#FFF8F0" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
          </span>
        </span>
      </label>
      <div class="rounded-2xl border border-[#E8D5B7] bg-white p-4" id="upload-container">
        <div class="flex flex-wrap items-center justify-center gap-4 mb-4">
          <div class="text-center">
            <button type="button" onclick="triggerUpload()" class="inline-flex items-center gap-2 rounded-full bg-[#F5F5F5] px-4 py-2 text-sm font-semibold text-[var(--ink)] mb-1">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 5 17 10"/><line x1="12" y1="5" x2="12" y2="19"/></svg>
              Upload
            </button>
            <p class="text-xs" style="color:#9B7A82">Attach file</p>
          </div>
          <div class="text-center">
            <button type="button" onclick="triggerCapture()" class="inline-flex items-center gap-2 rounded-full bg-[#F5F5F5] px-4 py-2 text-sm font-semibold text-[var(--ink)] mb-1">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="7" width="18" height="14" rx="2"/><circle cx="12" cy="14" r="3"/><path d="M16 7l-1.5-3h-5L8 7"/></svg>
              Capture
            </button>
            <p class="text-xs" style="color:#9B7A82">Take photo</p>
          </div>
        </div>
        <p class="text-xs text-[#7A5C62] text-center">Tap Capture to use your camera; Upload opens file picker. <?= inputUploadHint() ?></p>
        <input type="file" id="f-upload" name="uploaded_file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" onchange="handleUploadChange(event)">
        <div id="upload-preview-card" class="mt-4 hidden rounded-3xl bg-white border border-[#E8D5B7] p-3 shadow-sm">
          <div class="flex items-center gap-3">
            <div class="h-16 w-16 overflow-hidden rounded-2xl bg-[#F5F5F5] flex items-center justify-center">
              <img id="upload-thumb" class="h-full w-full object-cover hidden" alt="Preview thumbnail">
              <div id="upload-thumb-icon" class="text-[var(--brand)]">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 15.5l4-4 2.5 2.5L16 9l4 6.5"/><path d="M12 3v10"/><path d="M5 21h14"/></svg>
              </div>
            </div>
            <div class="min-w-0 flex-1">
              <p id="upload-name" class="text-sm font-semibold text-[var(--ink)] filename-text">Filename.jpg</p>
              <p id="upload-desc" class="text-xs text-[#7A5C62]">Description</p>
            </div>
            <button type="button" onclick="removeUpload()" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-[#F5F5F5] text-[var(--brand)]">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
            </button>
          </div>
        </div>
      </div>
      <p class="text-xs mt-1 hidden error-msg" style="color:#DC2626">Please upload a photo or document</p>
      <p class="text-xs mt-3" id="other-school-msg" style="color:#7A5C62">If your request is from another school, upload their request form here.</p>
      <p class="text-xs mt-1 hidden" id="certificate-upload-msg" style="color:#7A5C62">Attaching a file is optional for this document. Upload your letter of request if you have one.</p>
      </div>
      </div>

      <div class="border-t mt-5 pt-3" style="border-color:#E8D5B7">
        <div class="flex items-center justify-between gap-4">
          <p class="text-xs font-semibold uppercase tracking-wide" style="color:#9B7A82">Progress</p>
          <p class="text-sm font-bold" id="progress-percent" style="color:var(--brand)">0%</p>
        </div>
        <div class="w-full h-2 bg-[#E8D5B7] rounded-full overflow-hidden mt-2">
          <div id="progress-bar" class="h-full rounded-full transition-all" style="background:var(--brand);width:0%"></div>
        </div>
        <p class="text-xs mt-1.5" id="progress-caption" style="color:#7A5C62">requirements completed</p>
      </div>
    </div>

    <div class="flex items-center gap-3">
      <button type="button" onclick="goToStep(0)" class="btn-outline">Back</button>
      <button type="button" id="step1-next" disabled onclick="goToStep(2)" class="btn-primary opacity-40" style="pointer-events:none">Proceed to Request Form</button>
    </div>
  </div>

  <!-- Step 2: Fill form -->
  <div id="step-2" style="display:none">
    <div class="flex items-center gap-3 p-4 rounded-2xl mb-5" style="background:#F5E6CC">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/></svg>
      <div>
        <p class="text-sm font-semibold" style="color:var(--ink)" id="s2-docname">—</p>
        <p class="text-xs" style="color:#9B7A82" id="s2-docmeta">—</p>
      </div>
    </div>
    <div class="request-form">
      <div class="request-form-grid">
        <div class="request-field">
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Purpose of Request <span style="color:var(--brand)">*</span></label>
          <select id="f-purpose" name="purpose" class="form-input w-full" required>
            <option value="">Select purpose...</option>
            <option>Further Studies</option>
            <option>Transfer</option>
            <option>Employment</option>
            <option>Scholarship Application</option>
            <option>Personal Records</option>
            <option>Other</option>
          </select>
          <p class="text-xs mt-1 hidden error-msg" style="color:#DC2626">This field is required</p>
        </div>
        <div class="request-field">
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Adviser <span style="color:#9B7A82">(optional)</span></label>
          <input type="text" id="f-adviser" name="adviser" placeholder="Adviser Name" class="form-input w-full">
          <p class="text-xs mt-1 hidden error-msg" style="color:#DC2626">This field is required</p>
        </div>
      </div>
      <div id="certificate-academic-fields" class="request-certificate-panel" style="display:none">
        <p class="request-panel-heading">Certificate details</p>
        <div id="certificate-academic-year-field" class="request-field"><label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Academic Year <span style="color:var(--brand)">*</span></label><input type="text" id="f-academic-year" name="academic_year" value="<?= htmlspecialchars($user['academic_year'] ?? '') ?>" placeholder="e.g. 2025-2026" class="form-input w-full"></div>
        <div id="good-moral-grade-field" class="request-field"><label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Grade Level <span style="color:var(--brand)">*</span></label><input type="number" id="f-grade-level" name="grade_level" min="1" max="12" step="1" inputmode="numeric" placeholder="1-12" class="form-input w-full"></div>
        <div id="certificate-track-field" class="request-field"><label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Track <span style="color:var(--brand)">*</span></label><select id="f-track" name="track" class="form-input w-full"><option value="">Select track...</option><?php foreach ($certificateOptions['tracks'] as $track): ?><option value="<?= htmlspecialchars($track) ?>"><?= htmlspecialchars($track) ?></option><?php endforeach; ?></select></div>
        <div id="certificate-strand-field" class="request-field"><label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Strand <span style="color:var(--brand)">*</span></label><select id="f-strand" name="strand" class="form-input w-full"><option value="">Select strand...</option><?php foreach ($certificateOptions['strands'] as $strand): ?><option value="<?= htmlspecialchars($strand) ?>"><?= htmlspecialchars($strand) ?></option><?php endforeach; ?></select></div>
      </div>
      <!-- <div class="grid sm:grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Processing Type</label>
          <select id="f-urgency" class="form-input">
            <option value="regular">Regular Processing</option>
            <option value="rush">Rush Processing (+₱50)</option>
          </select>
        </div>
      </div> -->
      <div id="address-field">
        <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Addressed From<span style="color:var(--brand)"></span></label>
        <input type="text" id="f-address" name="address" placeholder="Principal/Registrar" class="form-input w-full" required>
        <p class="text-xs mt-1 hidden error-msg" style="color:#DC2626">This field is required</p>
      </div>
      <div>
        <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Additional Remarks <span class="font-normal opacity-60">(optional)</span></label>
        <textarea id="f-remarks" name="remarks" rows="3" placeholder="Any special instructions or notes..." class="form-input resize-none"></textarea>
      </div>
      <div class="request-form-actions">
        <button type="button" onclick="goToStep(1)" class="btn-outline">Back</button>
        <button type="button" onclick="goToStep(3)" class="btn-primary">Review Request</button>
      </div>
    </div>
  </div>

  <!-- Step 3: Review & submit -->
  <div id="step-3" style="display:none">
    <h2 class="text-base font-semibold mb-4" style="color:var(--ink)">Review & Submit</h2>
    <div class="rounded-2xl border overflow-hidden mb-5" style="border-color:#E8D5B7">
      <div class="px-5 py-3 border-b" style="background:#F5E6CC;border-color:#E8D5B7">
        <span class="text-sm font-semibold" style="color:var(--ink)">Request Summary</span>
      </div>
      <div class="p-5 space-y-3" id="summary-content"></div>
    </div>
    <div class="flex items-start gap-3 p-4 rounded-xl mb-5" style="background:#FEF3C7">
      <svg class="flex-shrink-0 mt-0.5" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#92400E" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <p class="text-xs" style="color:#92400E">By submitting this request, you confirm that all information provided is accurate.</p>
    </div>
      <!-- form wrapper opened above -->
      <input type="hidden" name="doc_id" id="hidden-doc-id">
      <input type="hidden" name="purpose" id="hidden-purpose">
      <input type="hidden" name="academic_year" id="hidden-academic-year">
      <input type="hidden" name="urgency" id="hidden-urgency">
      <input type="hidden" name="uploaded_filename" id="hidden-uploaded-filename">
      <input type="hidden" name="adviser" id="hidden-adviser">
      <input type="hidden" name="address" id="hidden-address">
      <input type="hidden" name="track" id="hidden-track">
      <input type="hidden" name="strand" id="hidden-strand">
      <input type="hidden" name="replace_request_id" id="hidden-replace-request-id">
      <div class="flex items-center gap-3">
        <button type="button" onclick="goToStep(2)" class="btn-outline">Back</button>
        <button type="submit" class="btn-primary">Submit Request <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></button>
      </div>
    </div>
  </form>
  </div>
  <?php endif; ?>
</div>

<!-- Replace existing request confirmation -->
<div id="replace-request-modal" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FEF3C7">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#92400E" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
    </div>
    <h3 class="text-base font-bold mb-2" style="color:var(--ink)">Replace existing request?</h3>
    <p class="text-sm mb-4" style="color:#7A5C62">You already have an active request for <strong id="replace-doc-name" style="color:var(--ink)">this document</strong>.</p>
    <div class="rounded-xl border px-4 py-3 mb-5 text-left" style="border-color:#E8D5B7;background:#FFF8F0">
      <div class="flex items-center justify-between gap-3">
        <span class="text-xs" style="color:#9B7A82">Reference No.</span>
        <span class="text-xs font-mono font-semibold" id="replace-req-id" style="color:var(--brand)">—</span>
      </div>
      <div class="flex items-center justify-between gap-3 mt-1.5">
        <span class="text-xs" style="color:#9B7A82">Status</span>
        <span class="text-xs font-medium" id="replace-req-status" style="color:var(--ink)">—</span>
      </div>
      <div class="flex items-center justify-between gap-3 mt-1.5">
        <span class="text-xs" style="color:#9B7A82">Date filed</span>
        <span class="text-xs font-medium" id="replace-req-date" style="color:var(--ink)">—</span>
      </div>
    </div>
    <p class="text-xs mb-5" style="color:#7A5C62">Choosing <strong>Replace</strong> cancels the request above and files this new one in its place.</p>
    <div class="flex gap-3">
      <button type="button" onclick="cancelReplaceRequest()" class="btn-outline flex-1 justify-center">No, keep it</button>
      <button type="button" onclick="confirmReplaceRequest()" class="btn-primary flex-1 justify-center">Yes, replace</button>
    </div>
  </div>
</div>

<script>
const docData = <?= json_encode($docTypes) ?>;
const certificateOptions = <?= json_encode($certificateOptions) ?>;
const existingRequests = <?= json_encode((object) $existingByDoc) ?>;
let currentDoc = null;
let currentStep = 0;
let replaceRequestId = '';

// Hide screen reader only content visually
const style = document.createElement('style');
style.textContent = `
  .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0,0,0,0);
    white-space: nowrap;
    border-width: 0;
  }
  
  .req-checkbox:checked + div {
    background-color: var(--brand) !important;
    border-color: var(--brand) !important;
  }
`;
document.head.appendChild(style);

function selectDoc(id) {
    docData.forEach(d => {
        const btn = document.getElementById('doc-btn-' + d.id);
        const icon = document.querySelector('.doc-icon-' + d.id);
        const check = document.querySelector('.doc-check-' + d.id);
        const active = d.id === id;
        btn.style.borderColor = active ? 'var(--brand)' : '#E8D5B7';
        btn.style.background  = active ? '#FFF0F0' : '#FFFFFF';
        if (icon) { icon.style.background = active ? 'var(--brand)' : '#F5E6CC'; icon.style.color = active ? '#FFF8F0' : 'var(--brand)'; }
        if (check) check.classList.toggle('hidden', !active);
    });
    currentDoc = docData.find(d => d.id === id);
    replaceRequestId = ''; // a replace confirmation only applies to the document it was given for
    const btn = document.getElementById('step0-next');
    btn.disabled = false; btn.classList.remove('opacity-40'); btn.style.pointerEvents = '';
}

// Continue from step 1: ask before filing a second request for a document already in progress.
function proceedFromStep0() {
    if (!currentDoc) return;
    const existing = existingRequests[currentDoc.id];
    if (existing && replaceRequestId !== existing.id) {
        document.getElementById('replace-doc-name').textContent = currentDoc.name;
        document.getElementById('replace-req-id').textContent = existing.id;
        document.getElementById('replace-req-status').textContent = existing.status;
        document.getElementById('replace-req-date').textContent = existing.date;
        openModal('replace-request-modal');
        return;
    }
    goToStep(1);
}

function confirmReplaceRequest() {
    const existing = currentDoc ? existingRequests[currentDoc.id] : null;
    replaceRequestId = existing ? existing.id : '';
    closeModal('replace-request-modal');
    goToStep(1);
}

function cancelReplaceRequest() {
    replaceRequestId = '';
    closeModal('replace-request-modal');
}

function goToStep(n) {
    // Validate the step being left before proceeding
    if (n === 2 && currentStep === 1) {
        if (!validateStep1()) {
            return;
        }
    }
    if (n === 3 && currentStep === 2) {
        if (!validateStep2()) {
            return;
        }
    }

    [0,1,2,3].forEach(i => document.getElementById('step-'+i).style.display = i===n ? '' : 'none');
    currentStep = n;
    updateStepIndicator();
    if (n === 1 && currentDoc) {
        document.getElementById('s1-docname').textContent = currentDoc.name;
        document.getElementById('s1-docmeta').textContent = 'Fee: ' + currentDoc.fee + ' • Processing: ' + currentDoc.days;
        populateRequirements();
        clearFieldErrors();

        // Only the SF10 needs its request form attached.
        const attachmentRequired = uploadIsRequired();
        document.getElementById('upload-required-mark').style.display = attachmentRequired ? '' : 'none';
        document.getElementById('certificate-upload-msg').classList.toggle('hidden', attachmentRequired);

        // Show/hide other school message based on document type
        const otherSchoolMsg = document.getElementById('other-school-msg');
        const docTypesNeedingOtherSchoolForm = docData.filter(d => d.needs_external_form).map(d => d.id);
        otherSchoolMsg.style.display = docTypesNeedingOtherSchoolForm.includes(currentDoc.id) ? '' : 'none';

        checkAllRequirements(); // sync the bar with the freshly rendered checklist and any attached file
    }
    if (n === 2 && currentDoc) {
        document.getElementById('s2-docname').textContent = currentDoc.name;
        document.getElementById('s2-docmeta').textContent = 'Fee: ' + currentDoc.fee + ' • Processing: ' + currentDoc.days;
        clearFieldErrors();

        const isCompletionRequest = currentDoc.id === 'cog' || /certificate of completion/i.test(currentDoc.name);
        const isGoodMoralRequest = currentDoc.id === 'gmc' || /good moral/i.test(currentDoc.name);
        document.getElementById('certificate-academic-fields').style.display = (isCompletionRequest || isGoodMoralRequest) ? 'grid' : 'none';
        document.getElementById('certificate-academic-year-field').style.display = (isCompletionRequest || isGoodMoralRequest) ? '' : 'none';
        document.getElementById('good-moral-grade-field').style.display = isGoodMoralRequest ? '' : 'none';
        document.getElementById('certificate-track-field').style.display = isCompletionRequest ? '' : 'none';
        document.getElementById('certificate-strand-field').style.display = isCompletionRequest ? '' : 'none';
        const isCertificate = isCompletionRequest || isGoodMoralRequest;
        // A certificate is issued by this school, so it has no other school's
        // Principal or Registrar to be addressed from.
        document.getElementById('address-field').style.display = isCertificate ? 'none' : '';
        document.getElementById('f-address').required = !isCertificate;
        if (isCertificate) document.getElementById('f-address').value = '';
        document.getElementById('f-academic-year').required = isCompletionRequest || isGoodMoralRequest;
        document.getElementById('f-grade-level').required = isGoodMoralRequest;
        document.getElementById('f-track').required = isCompletionRequest;
        document.getElementById('f-strand').required = isCompletionRequest;
    }
    if (n === 3) buildSummary();
}

// Step 2 (Requirements) — only the SF10 may not continue without its request form.
function validateStep1() {
    const uploadInput = document.getElementById('f-upload');
    if (uploadIsRequired() && (!uploadInput.files || !uploadInput.files.length)) {
        showFieldError(document.getElementById('upload-container'));
        return false;
    }
    return true;
}

function validateStep2() {
    clearFieldErrors();
    let isValid = true;
    
    // Check Purpose of Request
    const purpose = document.getElementById('f-purpose');
    if (!purpose.value.trim()) {
        showFieldError(purpose);
        isValid = false;
    }

    const isCompletionRequest = currentDoc && (currentDoc.id === 'cog' || /certificate of completion/i.test(currentDoc.name));
    if (isCompletionRequest) {
      ['f-track', 'f-strand'].forEach(id => {
        const field = document.getElementById(id);
        if (!field.value.trim()) { showFieldError(field); isValid = false; }
      });
    }

    const isGoodMoralRequest = currentDoc && (currentDoc.id === 'gmc' || /good moral/i.test(currentDoc.name));
    const academicYear = document.getElementById('f-academic-year');
    if ((isCompletionRequest || isGoodMoralRequest) && !academicYear.value.trim()) {
      showFieldError(academicYear);
      isValid = false;
    }
    const gradeLevel = document.getElementById('f-grade-level');
    if (isGoodMoralRequest && (!gradeLevel.value || Number(gradeLevel.value) < 1 || Number(gradeLevel.value) > 12 || !Number.isInteger(Number(gradeLevel.value)))) {
      showFieldError(gradeLevel);
      isValid = false;
    }
    
    // Addressed From — only when the field applies to this document.
    const address = document.getElementById('f-address');
    if (address.required && !address.value.trim()) {
        showFieldError(address);
        isValid = false;
    }
    
    return isValid;
}

function showFieldError(element) {
    if (element.classList && element.classList.contains('form-input')) {
        element.style.borderColor = '#DC2626';
        element.style.backgroundColor = '#FEE2E2';
    } else if (element.id === 'upload-container') {
        element.style.borderColor = '#DC2626';
        element.style.backgroundColor = '#FEE2E2';
    }
    
    // Show error message if it exists
    const errorMsg = element.parentElement?.querySelector('.error-msg');
    if (errorMsg) {
        errorMsg.classList.remove('hidden');
    }
}

function clearFieldErrors() {
    document.querySelectorAll('.form-input, #upload-container').forEach(el => {
        if (el.classList && el.classList.contains('form-input')) {
            el.style.borderColor = '';
            el.style.backgroundColor = '';
        } else if (el.id === 'upload-container') {
            el.style.borderColor = '';
            el.style.backgroundColor = '';
        }
    });
    document.querySelectorAll('.error-msg').forEach(msg => msg.classList.add('hidden'));
}

function updateStepIndicator() {
    [0,1,2,3].forEach(i => {
        const circle = document.querySelector('.step-circle-' + i);
        if (!circle) return;
        if (i === currentStep) {
            circle.style.background = 'var(--brand)';
            circle.style.color = '#FFF8F0';
        } else {
            circle.style.background = '#E8D5B7';
            circle.style.color = '#9B7A82';
        }
    });
}

function populateRequirements() {
    const list = document.getElementById('requirements-list');
    if (!currentDoc || !list) return;
    list.innerHTML = currentDoc.requirements.map((req, idx) => {
        // Try to parse requirement as "Title - Description" or just use as title
        const parts = req.split(' - ');
        const title = parts[0].trim();
        const desc = parts[1]?.trim() || '';
        // "Optional", "Only if…" and "If you…" are nice to have, so they are not
        // counted before the student may continue.
        const optional = /^(optional|only if|if )/i.test(desc) || /optional/i.test(title);
        // The tag beside the title already says "Optional", so the word is not
        // repeated at the start of the sentence below it.
        const shownDesc = desc.replace(/^optional\s*[.:;,–—-]?\s*/i, '');
        return `
        <label class="flex items-start gap-3 p-4 rounded-xl cursor-pointer transition-all hover:shadow-md" style="background:#FFFFFF;border:1.5px solid #E8D5B7">
            <div class="relative flex-shrink-0 mt-0.5">
                <input type="checkbox" class="req-checkbox sr-only" data-req-idx="${idx}" data-optional="${optional ? '1' : '0'}" onchange="checkAllRequirements()">
                <div class="w-6 h-6 rounded-lg border-2 flex items-center justify-center transition-all" style="border-color:var(--brand);background:#FFFFFF">
                    <svg class="req-check-icon hidden" width="16" height="16" viewBox="0 0 24 24" fill="#FFF8F0" stroke="#FFF8F0" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                </div>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold" style="color:var(--ink)">${title}${optional ? ' <span style="margin-left:.3rem;padding:0 .35rem;border-radius:.3rem;background:#F5E6CC;color:#7A5C62;font-size:.62rem;font-weight:600;vertical-align:middle">Optional</span>' : ''}</p>
                ${shownDesc ? `<p class="text-xs mt-0.5" style="color:#9B7A82">${shownDesc}</p>` : ''}
            </div>
        </label>
    `}).join('');
}

// Only the SF10 must come with its request form. Everything else may be sent
// without an attachment; a letter of request is welcome but not required.
function uploadIsRequired() {
    if (!currentDoc) return false;
    return currentDoc.id === 'tor' || /form 137|sf10/i.test(currentDoc.name);
}

function hasUploadedFile() {
    const input = document.getElementById('f-upload');
    return !!(input && input.files && input.files.length);
}

function checkAllRequirements() {
    const checkboxes = document.querySelectorAll('.req-checkbox');
    const required = document.querySelectorAll('.req-checkbox[data-optional="0"]');
    let checkedCount = Array.from(required).filter(cb => cb.checked).length;
    let totalCount = required.length;

    // A required upload is one more item to complete before the step is done.
    const uploadCounts = uploadIsRequired();
    const uploadDone = uploadCounts && hasUploadedFile();
    if (uploadCounts) {
        totalCount += 1;
        if (uploadDone) checkedCount += 1;
    }

    // Some documents ask for nothing at all — every line is optional. That step
    // is already complete, so the student can move on.
    const allComplete = checkedCount === totalCount;

    // Update progress
    const percent = totalCount > 0 ? Math.round((checkedCount / totalCount) * 100) : 100;
    document.getElementById('progress-percent').textContent = percent + '%';
    document.getElementById('progress-bar').style.width = percent + '%';
    const caption = document.getElementById('progress-caption');
    if (caption) {
        caption.textContent = totalCount > 0
            ? checkedCount + ' of ' + totalCount + ' completed'
            : 'Nothing is required for this document — you can continue';
    }

    // Update check icons visibility
    checkboxes.forEach((checkbox) => {
        const label = checkbox.closest('label');
        const checkIcon = label?.querySelector('.req-check-icon');

        if (checkbox.checked) {
            checkIcon?.classList.remove('hidden');
        } else {
            checkIcon?.classList.add('hidden');
        }
    });

    // Tick the upload heading once a file is attached
    document.getElementById('upload-done-mark')?.classList.toggle('hidden', !uploadDone);

    // Enable/disable button
    const btn = document.getElementById('step1-next');
    btn.disabled = !allComplete;
    btn.classList.toggle('opacity-40', !allComplete);
    btn.style.pointerEvents = allComplete ? '' : 'none';
}

function triggerUpload() {
    const input = document.getElementById('f-upload');
    input.accept = 'application/pdf,image/*';
    input.removeAttribute('capture');
    input.click();
}

function triggerCapture() {
    const input = document.getElementById('f-upload');
    input.accept = 'image/*';
    input.setAttribute('capture', 'environment');
    input.click();
}

function handleUploadChange(event) {
    const input = document.getElementById('f-upload');
    const file = input.files?.[0];
    const previewCard = document.getElementById('upload-preview-card');
    const thumb = document.getElementById('upload-thumb');
    const thumbIcon = document.getElementById('upload-thumb-icon');
    const name = document.getElementById('upload-name');
    const desc = document.getElementById('upload-desc');

    if (!file) {
        removeUpload();
        return;
    }

    // Same limits as the server: PDF, JPG or PNG up to 5 MB.
    const allowedTypes = ['application/pdf', 'image/jpeg', 'image/png'];
    const allowedEndings = ['.pdf', '.jpg', '.jpeg', '.png'];
    const nameOk = allowedEndings.some(ending => file.name.toLowerCase().endsWith(ending));
    if (!nameOk || (file.type && !allowedTypes.includes(file.type))) {
        removeUpload();
        showToast('Only PDF, JPG or PNG files can be attached.', 'error');
        return;
    }
    if (file.size > 5 * 1024 * 1024) {
        removeUpload();
        showToast('That file is ' + (file.size / 1048576).toFixed(1) + ' MB. Please attach a file under 5 MB.', 'error');
        return;
    }

    name.textContent = file.name;
    name.title = file.name;
    desc.textContent = file.type.startsWith('image/') ? 'Photo preview' : 'Uploaded document';
    previewCard.classList.remove('hidden');
    clearUploadError();

    if (file.type.startsWith('image/')) {
        thumb.src = URL.createObjectURL(file);
        thumb.classList.remove('hidden');
        thumbIcon.classList.add('hidden');
    } else {
        thumb.classList.add('hidden');
        thumbIcon.classList.remove('hidden');
    }

    checkAllRequirements(); // the attached file counts toward completion
}

function clearUploadError() {
    const container = document.getElementById('upload-container');
    if (!container) return;
    container.style.borderColor = '';
    container.style.backgroundColor = '';
    container.parentElement?.querySelector('.error-msg')?.classList.add('hidden');
}

function removeUpload() {
    const fileInput = document.getElementById('f-upload');
    const previewCard = document.getElementById('upload-preview-card');
    const thumb = document.getElementById('upload-thumb');
    const thumbIcon = document.getElementById('upload-thumb-icon');
    const name = document.getElementById('upload-name');
    const desc = document.getElementById('upload-desc');

    fileInput.value = '';
    previewCard.classList.add('hidden');
    thumb.classList.add('hidden');
    thumbIcon.classList.remove('hidden');
    name.textContent = 'No file selected';
    desc.textContent = '';

    checkAllRequirements(); // removing the file rolls completion back
}

function buildSummary() {
    const purpose = document.getElementById('f-purpose').value || '—';
    const urgencyInput = document.getElementById('f-urgency');
    const urgency = urgencyInput ? urgencyInput.value : 'regular';
    const uploadFile = document.getElementById('f-upload').files[0];
    const upload  = uploadFile?.name || 'None';
    const address = document.getElementById('f-address').value || '—';
    const remarks = document.getElementById('f-remarks').value || '—';
    const adviser = document.getElementById('f-adviser').value || '—';
    const track = document.getElementById('f-track').value || '—';
    const strand = document.getElementById('f-strand').value || '—';
    
    const rows = [
        ['Document Type', currentDoc?.name || '—'],
        ['Purpose', purpose],
        ...(['cog', 'gmc'].includes(currentDoc?.id) ? [['Academic Year', document.getElementById('f-academic-year').value || '—']] : []),
        ...(currentDoc?.id === 'gmc' ? [['Grade Level', document.getElementById('f-grade-level').value || '—']] : []),
        ...(currentDoc?.id === 'cog' ? [['Track', track], ['Strand', strand]] : []),
        ['Processing Type', urgency === 'rush' ? 'Rush Processing (+₱50)' : 'Regular Processing'],
        ['Adviser', adviser],
        ['Uploaded File', upload],
        ...(document.getElementById('f-address').required ? [['Addressed From', address]] : []),
        ['Remarks', remarks],
        ['Fee', currentDoc?.fee || '—'],
        ['Estimated Time', currentDoc?.days || '—'],
        ...(replaceRequestId ? [['Replaces Request', replaceRequestId]] : []),
    ];
    const html = rows.map(([l,v]) => `<div class="flex items-start justify-between gap-4"><span class="text-sm" style="flex-shrink:0;color:#9B7A82">${l}</span><span class="text-sm font-medium text-right filename-text" style="color:var(--ink)">${v}</span></div>`).join('');
    document.getElementById('summary-content').innerHTML = html;
    document.getElementById('hidden-doc-id').value   = currentDoc?.id || '';
    document.getElementById('hidden-purpose').value  = purpose;
    document.getElementById('hidden-academic-year').value = document.getElementById('f-academic-year').value;
    document.getElementById('hidden-urgency').value  = urgency;
    document.getElementById('hidden-uploaded-filename').value = uploadFile?.name || '';
    document.getElementById('hidden-adviser').value = adviser;
    document.getElementById('hidden-address').value = address;
    document.getElementById('hidden-track').value = document.getElementById('f-track').value;
    document.getElementById('hidden-strand').value = document.getElementById('f-strand').value;
    document.getElementById('hidden-replace-request-id').value = replaceRequestId;
}
</script>

<?php include '../includes/layout_end.php'; ?>
