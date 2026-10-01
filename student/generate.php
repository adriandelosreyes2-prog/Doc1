<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$pageTitle = 'Generate Request Form';

$generated = false;
$refNo = '';
$selectedDoc = null;
$docId = '';
$purpose = '';
$addressTo = '';
$schoolYear = '';
$gradeLevelYourSchool = '';
$currentLevel = '';
$adviser = '';
// Only these two are mutually exclusive ticks. The Request line is a separate
// blank that takes an ordinal, so it stands on its own.
const GENERATE_REQUEST_TYPE_LABELS = [
    'urgent'         => 'Urgent',
    'entrust_bearer' => 'Please entrust to the bearer, enclosed in a sealed envelop.',
];

/** Ordinals offered for the "__ Request" blank; '' leaves it blank. */
const GENERATE_REQUEST_ORDINALS = ['1st', '2nd', '3rd', '4th', '5th'];

$requestType = '';
$requestNo = '1st';
$urgent = false;
$firstRequest = false;
$entrustBearer = false;
$dateField = '';
$generatedDocx = '';
$generationError = '';
$formError = '';

$db = getDBConnection();
$docTypes = getDocumentTypes($db, 'generate');
$generatePurposes = getGenerateFormPurposeOptions($db);
$generateRequestTypes = getGenerateFormRequestTypeOptions($db);
if (empty($generatePurposes)) {
    $generatePurposes = [
        'Employment',
        'Further Studies',
        'Scholarship',
        'Visa / Travel',
        'Personal Records',
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $generated = true;
    $refNo = 'REQ-FORM-' . substr(time(), -6);
    $docId = $_POST['doc_type'] ?? '';
    $selectedDoc = getDocumentTypeBySlug($db, $docId);
    $purpose   = $_POST['purpose'] ?? '';
    $addressTo = $_POST['addressed_to'] ?? '';
    $schoolYear = $_POST['school_year'] ?? ($user['academic_year'] ?? '');
    $gradeLevelYourSchool = trim($_POST['grade_level_your_school'] ?? '');
    $currentLevel = trim($_POST['current_level'] ?? '');
    $adviser = $_POST['adviser'] ?? '';
    // One option at most, and only one the registrar still has enabled.
    $requestType = (string) ($_POST['request_type'] ?? '');
    if (!array_key_exists($requestType, GENERATE_REQUEST_TYPE_LABELS) || empty($generateRequestTypes[$requestType])) {
        $requestType = '';
    }
    $urgent = $requestType === 'urgent';
    $entrustBearer = $requestType === 'entrust_bearer';
    // The Request blank is independent of the two ticks above; an empty
    // choice simply leaves that line blank on the form.
    $requestNo = (string) ($_POST['request_no'] ?? '1st');
    if ($requestNo !== '' && !in_array($requestNo, GENERATE_REQUEST_ORDINALS, true)) {
        $requestNo = '1st';
    }
    $firstRequest = $requestNo !== '';
    $dateField = date('F j, Y');

    if ($gradeLevelYourSchool === '' && $currentLevel === '') {
        $formError = 'Please enter at least one grade level to continue.';
        $generated = false;
    }

    if ($formError === '') {
      try {
      require_once __DIR__ . '/../vendor/autoload.php';
      $outputDir = __DIR__ . '/generated';
      if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
        throw new RuntimeException('Unable to create the generated forms directory.');
      }

      // requestFormOptionMacros turns the form's printed "_x_" markers into
      // macros, so the chosen option can be ticked and the others left blank.
      $template = openDocxTemplate(__DIR__ . '/../templates/REQUEST FORM.docx', 'requestFormOptionMacros');
      $template->setValue('date', $dateField);
      $template->setValue('addressed_to', $addressTo);
      $template->setValue('document_type', $selectedDoc['name'] ?? '');
      $template->setValue('student_name', $user['name'] ?? '');
      $template->setValue('school_year', $schoolYear);
      $template->setValue('grade_level_your_school', $gradeLevelYourSchool);
      $template->setValue('adviser', $adviser);
      $template->setValue('current_level', $currentLevel);
      // The form's own convention: "_x_" is ticked, a blank rule is not.
      $template->setValue('opt_urgent', $urgent ? '_x_' : '___');
      $template->setValue('opt_entrust', $entrustBearer ? '_x_' : '___');
      // The Request blank takes the ordinal itself, printing "1st Request".
      $template->setValue('opt_request_no', $requestNo !== '' ? $requestNo : '___');

      $generatedDocx = 'generated/request-form-' . $refNo . '.docx';
      $template->saveAs(__DIR__ . '/' . $generatedDocx);
      // The download endpoint reads this rather than taking an id from the
      // URL, so one student can never fetch another's form.
      $_SESSION['request_form'] = ['file' => $generatedDocx, 'ref' => $refNo];
      } catch (Throwable $e) {
        $generationError = 'The request form could not be generated. Please try again, or contact the Registrar\'s Office.';
        error_log('Word template generation error: ' . $e->getMessage());
      }
    }
}

// The form fields keep their values only while something still needs fixing. Once the
// request form is generated the student is done with them, so the inputs start over blank.
$fieldDocType      = $generated ? '' : $docId;
$fieldPurpose      = $generated ? '' : $purpose;
$fieldAddressTo    = $generated ? '' : $addressTo;
$fieldAdviser      = $generated ? '' : $adviser;
$fieldGradeLevel   = $generated ? '' : $gradeLevelYourSchool;
$fieldCurrentLevel = $generated ? '' : $currentLevel;
$fieldSchoolYear   = $generated ? ($user['academic_year'] ?? '') : ($schoolYear ?: ($user['academic_year'] ?? ''));
$fieldRequestType  = $generated ? '' : $requestType;
$fieldRequestNo    = $generated ? '1st' : $requestNo;

include '../includes/layout.php';
?>

<style>
  .generated-result-modal {
    position: fixed;
    inset: 0;
    z-index: 40;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 1rem;
    overflow: auto;
    background: rgba(0, 0, 0, .62);
  }
  .generated-result-dialog {
    position: relative;
    width: min(100%, 620px);
    max-height: calc(100vh - 2rem);
    overflow-y: auto;
    padding: 1.5rem;
    border-radius: 1rem;
    background: #FFF8F0;
    box-shadow: 0 20px 60px rgba(0, 0, 0, .25);
  }
  .generated-result-close {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2.25rem;
    height: 2.25rem;
    border-radius: 999px;
    color: var(--brand);
    background: #F5E6CC;
  }
  .generated-result-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-bottom: 1rem;
  }
  body.generated-result-open { overflow: hidden; }

  /* Request options — checkbox-shaped, but only one can be ticked, so the
     inputs are radios. A radio cannot normally be unticked, so a small
     script below lets a second click clear the choice. */
  /* One row: the Request ordinal first, then the optional ticks. */
  .request-option-row { display: flex; flex-wrap: wrap; align-items: stretch; gap: .5rem; }
  .request-ordinal-field {
    display: flex; align-items: center; gap: .5rem;
    padding: .7rem .85rem; border: 1px solid #E8D5B7; border-radius: .75rem;
    background: #FFFFFF; flex: 0 0 auto;
  }
  .request-option {
    display: flex; align-items: center; gap: .75rem;
    padding: .7rem .85rem; border: 1px solid #E8D5B7; border-radius: .75rem;
    background: #FFFFFF; cursor: pointer; flex: 1 1 auto; min-width: 0;
    transition: border-color .15s ease, background .15s ease;
  }
  .request-option:hover { border-color: #D4AF8F; background: #FFFDFA; }
  .request-option input { position: absolute; opacity: 0; width: 0; height: 0; }
  .request-option-box {
    flex: 0 0 auto; width: 1.15rem; height: 1.15rem;
    border: 2px solid #C9AE96; border-radius: .3rem; background: #FFFFFF;
    display: inline-flex; align-items: center; justify-content: center;
    color: #FFF8F0; transition: background .15s ease, border-color .15s ease;
  }
  .request-option-box svg { opacity: 0; transition: opacity .12s ease; }
  .request-option input:checked ~ .request-option-box { background: var(--brand); border-color: var(--brand); }
  .request-option input:checked ~ .request-option-box svg { opacity: 1; }
  .request-option input:focus-visible ~ .request-option-box { outline: 2px solid var(--brand); outline-offset: 2px; }
  .request-option:has(input:checked) { border-color: var(--brand); background: #FFF8F0; }
  .request-option-label { font-size: .875rem; line-height: 1.35; color: var(--ink); }
  .request-ordinal {
    margin-right: .4rem;
    padding: .25rem 1.7rem .25rem .55rem;
    border: 1px solid #C9AE96;
    border-radius: .35rem;
    background: #FFFFFF;
    font-size: .8rem;
    font-weight: 600;
    color: var(--brand);
    cursor: pointer;
  }
  .request-ordinal:focus-visible { outline: 2px solid var(--brand); outline-offset: 1px; }

</style>

<div class="student-page-shell">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Generate Request Form</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Fill in the details below to generate and download your official request form</p>
  </div>

  <?php if ($generationError !== ''): ?>
  <div class="mb-5 rounded-xl border p-3 text-sm" style="border-color:#F2B8C4;background:#FFF0F2;color:#9F1239">
    <?= htmlspecialchars($generationError) ?>
  </div>
  <?php endif; ?>

  <?php if (empty($docTypes)): ?>
  <div class="bg-white rounded-2xl border p-8 text-center" style="border-color:#E8D5B7">
    <p class="text-sm font-medium" style="color:var(--ink)">No document types available</p>
    <p class="text-xs mt-2" style="color:#9B7A82">The registrar has not enabled any documents for Generate Form yet. Please check back later or use Request Document instead.</p>
  </div>
  <?php else: ?>
  <div class="grid lg:grid-cols-3 gap-5">
    <div class="lg:col-span-2 bg-white rounded-2xl border p-6" style="border-color:#E8D5B7">
      <form method="POST" action="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>" class="space-y-5">
        <!-- Row 1: Document Type & Purpose -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Document Type <span style="color:var(--brand)">*</span></label>
            <select name="doc_type" required class="form-input w-full">
              <option value="">Select document type...</option>
              <?php foreach ($docTypes as $d): ?>
              <option value="<?= htmlspecialchars($d['id']) ?>" <?= ((string) $fieldDocType === (string) $d['id']) ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (!empty($docTypes[0]['desc'])): ?>
            <?php endif; ?>
          </div>
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Purpose <span style="color:var(--brand)">*</span></label>
            <select name="purpose" required class="form-input w-full">
              <option value="">Select purpose...</option>
              <?php foreach ($generatePurposes as $generatePurpose): ?><option <?= ($fieldPurpose === $generatePurpose) ? 'selected' : '' ?>><?= htmlspecialchars($generatePurpose) ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>

        <!-- Row 2: Addressed To -->
        <div>
          <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Addressed To <span style="color:var(--brand)">*</span></label>
          <input type="text" name="addressed_to" value="<?= htmlspecialchars($fieldAddressTo) ?>" placeholder="Enter School Name" required class="form-input w-full">
        </div>

        <!-- Row 3: Academic Year and Adviser -->
        <div class="grid sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Academic Year</label>
            <input type="text" name="school_year" value="<?= htmlspecialchars($fieldSchoolYear) ?>" placeholder="e.g. 2023-2024" class="form-input w-full">
          </div>
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Adviser</label>
            <input type="text" name="adviser" value="<?= htmlspecialchars($fieldAdviser) ?>" placeholder="Adviser Name" class="form-input w-full">
          </div>
        </div>

        <!-- Row 4: Grade levels -->
        <div class="grid sm:grid-cols-2 gap-4">
          <p class="text-xs sm:col-span-2" style="color:#7A5C62">Enter the grade level from your school or your current level here.</p>
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Grade Level in Your School</label>
            <input type="text" name="grade_level_your_school" value="<?= htmlspecialchars($fieldGradeLevel) ?>" placeholder="" class="form-input w-full">
          </div>
          <div>
            <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Current Level in Our School</label>
            <input type="text" name="current_level" value="<?= htmlspecialchars($fieldCurrentLevel) ?>" placeholder="" class="form-input w-full">
          </div>
          <?php if ($formError !== ''): ?>
          <p class="text-xs sm:col-span-2" style="color:#B4234D"><?= htmlspecialchars($formError) ?></p>
          <?php endif; ?>
        </div>

        <!-- Row 5: the Request ordinal, then the two mutually exclusive ticks -->
        <?php
        $showRequestNo = !empty($generateRequestTypes['first_request']);
        $enabledRequestTypes = array_filter(GENERATE_REQUEST_TYPE_LABELS, fn($k) => !empty($generateRequestTypes[$k]), ARRAY_FILTER_USE_KEY);
        ?>
        <?php if ($showRequestNo || $enabledRequestTypes): ?>
        <div>
          <label class="block text-sm font-medium mb-1" style="color:var(--ink)">Request options</label>
          <div class="request-option-row">
            <?php if ($showRequestNo): ?>
            <div class="request-ordinal-field">
              <select name="request_no" id="request-no" class="request-ordinal">
                <option value="">&mdash;</option>
                <?php foreach (GENERATE_REQUEST_ORDINALS as $ordinal): ?>
                <option value="<?= $ordinal ?>" <?= $fieldRequestNo === $ordinal ? 'selected' : '' ?>><?= $ordinal ?></option>
                <?php endforeach; ?>
              </select>
              <span class="request-option-label">Request</span>
            </div>
            <?php endif; ?>

            <?php foreach ($enabledRequestTypes as $value => $label): ?>
            <label class="request-option">
              <input type="radio" name="request_type" value="<?= htmlspecialchars($value) ?>"
                     <?= $fieldRequestType === $value ? 'checked' : '' ?>>
              <span class="request-option-box" aria-hidden="true">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
              </span>
              <span class="request-option-label"><?= htmlspecialchars($label) ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <!-- Submit Button -->
        <button type="submit" class="btn-primary w-full justify-center py-3" style="background:var(--brand);color:white;border:none;border-radius:8px;font-weight:600">Generate Request Form</button>
      </form>
    </div>
    <div class="lg:col-span-1 space-y-4">
      <div class="bg-white rounded-2xl border p-4" style="border-color:#E8D5B7">
        <h3 class="text-sm font-semibold mb-3" style="color:var(--ink)">How it works</h3>
        <?php foreach ([1=>'Select document type & fill details',2=>'Generate your request form',3=>'Download the Word file',4=>"Submit to the Registrar's Office"] as $n => $l): ?>
        <div class="flex items-center gap-3 mb-3">
          <span class="w-6 h-6 rounded-full flex-shrink-0 flex items-center justify-center text-xs font-bold" style="background:#F5E6CC;color:var(--brand)"><?= $n ?></span>
          <span class="text-xs" style="color:#7A5C62"><?= htmlspecialchars($l) ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="rounded-2xl p-4" style="background:#F5E6CC">
        <p class="text-xs font-semibold mb-1" style="color:var(--ink)">Note</p>
        <p class="text-xs leading-relaxed" style="color:#7A5C62">The generated form must be presented personally to the Registrar's Office along with the required supporting documents.</p>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($generated): ?>
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      showToast('Form generated successfully!', 'success');
    });
    
    function showToast(message, type = 'info') {
      const toast = document.createElement('div');
      toast.style.cssText = 'position:fixed;bottom:20px;right:20px;padding:16px 20px;background:#D1FAE5;color:#065F46;border-radius:8px;box-shadow:0 4px 12px rgba(0,0,0,0.1);z-index:9999;';
      toast.textContent = message;
      document.body.appendChild(toast);
      setTimeout(() => toast.remove(), 4000);
    }
  </script>

  <div id="generated-result-modal" class="generated-result-modal" role="dialog" aria-modal="true" aria-label="Generated request form">
    <div class="generated-result-dialog">
      <div class="generated-result-header">
        <h2 class="text-base font-bold" style="color:var(--ink)">Generated Request Form</h2>
        <button type="button" class="generated-result-close" onclick="closeGeneratedResult(event)" aria-label="Close generated request form" title="Close">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>

      <!-- Request Details -->
      <div id="request-details" class="bg-gray-50 rounded-2xl border p-4 mb-5" style="border-color:#E8D5B7">
        <h3 class="text-sm font-bold mb-3" style="color:var(--ink)">Request Details</h3>
        <div class="grid grid-cols-2 gap-4 text-sm" style="color:#666">
          <div>
            <strong style="color:var(--ink)">Reference No:</strong><br>
            <span><?= htmlspecialchars($refNo) ?></span>
          </div>
          <div>
            <strong style="color:var(--ink)">Purpose:</strong><br>
            <span><?= htmlspecialchars($purpose) ?></span>
          </div>
          <div>
            <strong style="color:var(--ink)">Document Type:</strong><br>
            <span><?= htmlspecialchars($selectedDoc['name'] ?? '') ?></span>
          </div>
          <div>
            <strong style="color:var(--ink)">Addressed To:</strong><br>
            <span><?= htmlspecialchars($addressTo !== '' ? $addressTo : '—') ?></span>
          </div>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <a href="request_form_download.php" class="btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg> Download Word File
        </a>
        <button type="button" onclick="closeGeneratedResult()" class="btn-outline">Close</button>
      </div>
    </div>
  </div>
  <script>
    function closeGeneratedResult(event) {
      if (event && event.target !== document.getElementById('generated-result-modal') && !event.currentTarget.classList.contains('generated-result-close')) return;
      const modal = document.getElementById('generated-result-modal');
      modal.style.display = 'none';
      document.body.classList.remove('generated-result-open');
    }

    document.addEventListener('keydown', function(event) {
      if (event.key === 'Escape') closeGeneratedResult();
    });

    document.body.classList.add('generated-result-open');
    document.getElementById('generated-result-modal').style.display = 'flex';
  </script>
  <?php endif; ?>
</div>


<script>
// A radio group gives us "only one selected" for free, but no way back to
// none. Track the checked one so clicking it again unticks it.
document.querySelectorAll('.request-option input[type="radio"]').forEach(function (radio) {
  radio.addEventListener('click', function () {
    if (radio.dataset.wasChecked === '1') {
      radio.checked = false;
      radio.dataset.wasChecked = '0';
    } else {
      radio.closest('.request-option-list')
        .querySelectorAll('input[type="radio"]')
        .forEach(function (other) { other.dataset.wasChecked = other === radio ? '1' : '0'; });
    }
  });
  if (radio.checked) radio.dataset.wasChecked = '1';
});
</script>
<?php include '../includes/layout_end.php'; ?>
