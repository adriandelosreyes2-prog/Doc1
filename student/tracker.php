<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$pageTitle = 'Document Tracker';

// Log tracker view
$db = getDBConnection();
if (isset($user)) {
    addLog($db, $user['name'], $user['role'], 'Viewed Document Tracker', 'user', 'Checked document tracking status');
}

// Get real requests from database
$myRequests = [];
try {
  ensureCertificateTables($db);
  $stmt = $db->prepare("SELECT dr.*, gc.id AS certificate_id, gc.certificate_type, gc.completed_at AS certificate_completed_at FROM document_requests dr LEFT JOIN generated_certificates gc ON CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND gc.completed_at IS NOT NULL WHERE dr.studentId = ? AND dr.deleted_at IS NULL ORDER BY dr.date DESC");
  $stmt->execute([$user['studentId'] ?? '']);
  $myRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
  $myRequests = [];
}

// The list can be searched and sorted by filing date or by how close each
// request is to being finished (renderStudentListFilter).

$progressMap = [
  'Pending' => 10,
  'Sent to Accountant' => 25,
  'Cleared to Registrar' => 50,
  'Processing' => 75,
  'Ready for Release' => 90,
  'Claimed' => 100,
  'On Hold' => 15,
  'Invalid' => 5
];
$stepsAll = ['Submitted', 'Sent to Accountant', 'Cleared to Registrar', 'Processing', 'Ready for Release', 'Claimed'];
$currentStepMap = [
  'Pending' => 0,
  'Sent to Accountant' => 1,
  'Cleared to Registrar' => 2,
  'Processing' => 3,
  'Ready for Release' => 4,
  'Claimed' => 5,
  'On Hold' => 1,
  'Invalid' => 1
];

include '../includes/layout.php';
?>

<style>
  .tracker-shell { width:100%; min-height:calc(100vh - 7rem); }
  .tracker-heading { margin-bottom:1rem; }
  /* Request list scales with the screen instead of being pinned to a cramped 300px */
  .tracker-desktop { display:grid; grid-template-columns:clamp(300px, 26vw, 440px) minmax(0,1fr); gap:1rem; align-items:stretch; min-height:calc(100vh - 12rem); }
  .tracker-list-panel, .tracker-detail-panel { min-width:0; background:#fff; border:1px solid #E8D5B7; border-radius:1rem; box-shadow:0 4px 16px rgba(61,0,16,.04); }
  .tracker-list-panel { padding:.75rem; }
  .tracker-list-title { display:flex; align-items:center; justify-content:space-between; padding:.35rem .25rem .75rem; }
  .tracker-row { display:flex; width:100%; height:8.5rem; box-sizing:border-box; flex-direction:column; justify-content:space-between; border:1px solid #E8D5B7; border-left:3px solid var(--brand); background:#FFF8F0; border-radius:.75rem; padding:.8rem; transition:box-shadow .15s, border-color .15s, background .15s; }
  .tracker-row + .tracker-row { margin-top:.65rem; }
  .tracker-row:hover { box-shadow:0 4px 12px rgba(128,0,32,.1); }
  .tracker-row[data-status="Pending"] { border-left-color:#D99000; background:#FFFBF0; }
  .tracker-detail-panel { min-height:100%; }
  .tracker-detail-panel #detail-panel { height:100%; }
  .tracker-detail-panel .tracker-generated-detail { min-height:100%; }
  .tracker-remarks { display:flex; align-items:flex-start; gap:.75rem; }
  .tracker-remarks-icon { width:2rem; height:2rem; display:inline-flex; align-items:center; justify-content:center; flex:0 0 2rem; border-radius:50%; background:#F5E6CC; }
  .tracker-detail-panel #detail-empty { height:100% !important; min-height:100%; border:0 !important; border-radius:0 !important; }
  .tracker-mobile-list { display:none; width:100%; }
  .tracker-mobile-list > .tracker-mobile-card { display:flex; width:100%; max-width:100%; min-width:0; height:8.5rem; box-sizing:border-box; align-self:stretch; align-items:stretch; flex-direction:column; justify-content:space-between; overflow:hidden; text-align:left; padding:1rem; cursor:pointer; border:1px solid #C4A882; border-left:3px solid var(--brand); border-radius:.85rem; background:#FFF8F0; }
  .tracker-mobile-list > .tracker-mobile-card:active { background:#FFF0F0; border-color:var(--brand); transform:scale(.99); }
  .tracker-mobile-list > .tracker-mobile-card.selected { background:#FFF0F0; border-color:var(--brand) !important; }
  .tracker-card-title { display:-webkit-box; min-width:0; min-height:2.5rem; overflow:hidden; text-align:left; line-clamp:2; -webkit-box-orient:vertical; -webkit-line-clamp:2; }
  .tracker-mobile-card + .tracker-mobile-card { margin-top:.75rem; }
  .tracker-certificate-modal { display:none; position:fixed; inset:0; z-index:50; align-items:flex-start; justify-content:center; overflow-y:auto; padding:1rem; background:rgba(0,0,0,.62); }
  .tracker-certificate-modal.is-open { display:flex; }
  .tracker-certificate-dialog { width:min(100%, 44rem); margin:auto; border:1px solid #E8D5B7; border-radius:1rem; background:#FFF8F0; box-shadow:0 20px 60px rgba(0,0,0,.25); }
  .tracker-certificate-header { display:flex; align-items:center; justify-content:space-between; gap:1rem; padding:1rem 1.25rem; border-bottom:1px solid #E8D5B7; }
  .tracker-certificate-close { display:inline-flex; align-items:center; justify-content:center; width:2.25rem; height:2.25rem; flex-shrink:0; border-radius:999px; color:var(--brand); background:#F5E6CC; }
  .tracker-certificate-paper { margin:1.25rem; padding:clamp(1.5rem,5vw,3rem); border:1px solid #E8D5B7; background:#fff; font-family:Georgia,'Times New Roman',serif; color:#292929; }
  .tracker-certificate-paper h3 { color:var(--brand); letter-spacing:.1em; }
  .tracker-certificate-line { display:inline-block; min-width:7rem; border-bottom:1px solid #6B7280; padding:0 .2rem; font-weight:600; }
  .tracker-certificate-note { margin-top:2rem; padding:1rem; border:1px dashed #C4A882; border-radius:.75rem; background:#FFF8F0; color:#7A5C62; font:inherit; font-size:.75rem; text-align:center; }
  body.tracker-certificate-open { overflow:hidden; }
  @media (max-width:640px) {
    .tracker-certificate-modal { padding:.5rem; }
    .tracker-certificate-paper { margin:.75rem; padding:1.25rem; }
  }
  @media (max-width:1023px) {
    .tracker-desktop { display:none; }
    .tracker-mobile-list { display:block; }
  }
  /* Desktop: the page fills the viewport and never scrolls as a whole —
     the request list is the scrolling region. (This <style> only renders on the tracker.) */
  @media (min-width:1024px) {
    /* !important beats the layout's .overflow-y-auto utility on <main> */
    main { overflow:hidden !important; }
    .tracker-shell { display:flex; flex-direction:column; height:100%; min-height:0; }
    .tracker-heading, .tracker-shell > .mb-6 { flex:0 0 auto; }
    .tracker-desktop { flex:1 1 auto; min-height:0; }
    .tracker-list-panel { display:flex; flex-direction:column; min-height:0; }
    .tracker-list-title, .filter-bar { flex:0 0 auto; }
    .tracker-list-scroll { flex:1 1 auto; min-height:0; overflow-y:auto; padding-right:.25rem; scrollbar-width:thin; scrollbar-color:#D4AF8F #FFF8F0; }
    .tracker-detail-panel { min-height:0; overflow-y:auto; }
  }
  @media (max-width:520px) {
    .tracker-detail-panel { position:static; height:auto; min-height:0; }
    .tracker-heading h1 { font-size:1.15rem; }
  }
</style>

<div class="student-page-shell tracker-shell">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Document Tracker</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">Monitor the status of all your document requests</p>
  </div>

  <!-- Mobile Modal for Detail View -->
  <div id="mobile-detail-modal" class="hidden fixed inset-0 z-40 bg-white lg:hidden flex flex-col" style="max-height:100vh">
    <!-- Mobile Header -->
    <div class="flex items-center gap-3 px-5 py-4 border-b flex-shrink-0" style="background:#FFF8F0;border-color:#E8D5B7">
      <button onclick="closeMobileDetail()" class="p-2 rounded-lg hover:bg-[#F5E6CC] transition-colors" style="color:var(--brand)">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
      </button>
      <h2 id="mobile-detail-title" class="text-lg font-semibold flex-1" style="color:var(--ink)">Document Details</h2>
    </div>
    <!-- Mobile Detail Content -->
    <div id="mobile-detail-content" class="flex-1 overflow-y-auto p-5"></div>
  </div>

  <!-- Desktop Layout -->
  <div class="tracker-desktop">
    <!-- List -->
    <div class="tracker-list-panel">
      <div class="tracker-list-title">
        <p class="text-sm font-semibold" style="color:var(--ink)">Your Requests</p>
      </div>
      <?php if (!empty($myRequests)) renderStudentListFilter('tracker', 'Search requests'); ?>
      <div class="tracker-list-scroll" data-filter-list>
      <p data-filter-empty class="filter-no-match hidden">No requests match your search.</p>
      <?php if (empty($myRequests)): ?>
      <!-- Placeholder for empty state -->
      <div class="bg-white rounded-2xl border p-4 text-center" style="border-color:#E8D5B7;min-height:200px;display:flex;align-items:center;justify-content:center">
        <div>
          <svg class="mx-auto mb-2 opacity-30" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/></svg>
          <p class="text-sm" style="color:#9B7A82">No requests yet</p>
        </div>
      </div>
      <?php else: ?>
      <?php foreach ($myRequests as $req):
        $prog = $progressMap[$req['status']] ?? 10;
        $cfgColor = [
          'Pending' => ['#FEF3C7','#92400E'],
          'Sent to Accountant' => ['#FFF3CD','#856404'],
          'Cleared to Registrar' => ['#D1ECF1','#0C5460'],
          'Processing' => ['#DBEAFE','#1E40AF'],
          'Ready for Release' => ['#D1FAE5','#065F46'],
          'Claimed' => ['#F3F4F6','#374151'],
          'On Hold' => ['#FFE4E6','#9F1239'],
          'Invalid' => ['#FEE2E2','#7F1D1D']
        ];
        [$cbg,$ctxt] = $cfgColor[$req['status']] ?? $cfgColor['Pending'];
        $barColor = $req['status']==='On Hold' ? '#F43F5E' : 'var(--brand)';
      ?>
      <button type="button" onclick="selectRequest('<?= htmlspecialchars($req['id']) ?>')"
              class="tracker-row" data-filter-item
              data-status="<?= htmlspecialchars($req['status']) ?>"
              data-progress="<?= (int) ($progressMap[$req['status']] ?? 10) ?>"
              data-date="<?= htmlspecialchars($req['date'] . '|' . $req['id']) ?>"
              data-search="<?= htmlspecialchars(strtolower($req['id'].' '.$req['type'].' '.$req['status'])) ?>"
              id="row-<?= htmlspecialchars($req['id']) ?>"
              style="border-color:#E8D5B7;background:#FFFFFF">
        <div class="flex items-start justify-between gap-2 mb-2">
          <p class="tracker-card-title text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($req['type']) ?></p>
          <span class="badge flex-shrink-0" style="background:<?= $cbg ?>;color:<?= $ctxt ?>"><?= htmlspecialchars($req['status']) ?></span>
        </div>
        <p class="text-xs mb-2" style="color:#9B7A82"><?= htmlspecialchars($req['id']) ?> • Filed: <?= htmlspecialchars((string) ($req['date'] ?? '—')) ?></p>
        <div class="progress-bar"><div class="progress-fill" style="width:<?= $prog ?>%;background:<?= $barColor ?>"></div></div>
        <p class="text-xs mt-1 text-right" style="color:<?= $barColor ?>"><?= $prog ?>%</p>
      </button>
      <?php endforeach; ?>
      <?php endif; ?>
      </div>

    </div>

    <!-- Detail panel -->
    <div class="tracker-detail-panel">
      <div id="detail-empty" class="h-full flex items-center justify-center bg-white rounded-2xl border p-8 text-center" style="border-color:#E8D5B7; height: 528px;">
        <div>
          <svg class="mx-auto mb-3 opacity-20" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
          <p class="text-sm font-medium" style="color:#9B7A82">Select a request to view details</p>
        </div>
      </div>
      <div id="detail-panel" style="display:none"></div>
    </div>
  </div>

  <!-- Mobile List View -->
  <div class="tracker-mobile-list" data-filter-list>
    <div class="tracker-list-title">
      <p class="text-sm font-semibold" style="color:var(--ink)">Your Requests</p>
    </div>
    <?php if (!empty($myRequests)) renderStudentListFilter('tracker-mobile', 'Search requests'); ?>
    <p data-filter-empty class="filter-no-match hidden">No requests match your search.</p>
    <?php if (empty($myRequests)): ?>
    <div class="bg-white rounded-2xl border p-6 text-center" style="border-color:#E8D5B7">
      <p class="text-sm" style="color:#9B7A82">No requests yet</p>
    </div>
    <?php else: ?>
    <?php foreach ($myRequests as $req):
      $prog = $progressMap[$req['status']] ?? 10;
      $barColor = $req['status'] === 'On Hold' ? '#F43F5E' : 'var(--brand)';
      $cfgColor = ['Pending'=>['#FEF3C7','#92400E'],'On Hold'=>['#FFE4E6','#9F1239'],'Ready for Release'=>['#D1FAE5','#065F46']];
      [$cbg,$ctxt] = $cfgColor[$req['status']] ?? ['#F3F4F6','#374151'];
    ?>
    <div role="button" tabindex="0" id="mobile-row-<?= htmlspecialchars($req['id']) ?>" onclick="selectRequestMobile('<?= htmlspecialchars($req['id']) ?>')" onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); selectRequestMobile('<?= htmlspecialchars($req['id']) ?>'); }" class="tracker-mobile-card" data-filter-item
         data-status="<?= htmlspecialchars($req['status']) ?>"
              data-progress="<?= (int) ($progressMap[$req['status']] ?? 10) ?>"
              data-date="<?= htmlspecialchars($req['date'] . '|' . $req['id']) ?>"
         data-search="<?= htmlspecialchars(strtolower($req['id'].' '.$req['type'].' '.$req['status'])) ?>">
      <div class="flex items-start justify-between gap-2 mb-2">
        <p class="tracker-card-title text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($req['type']) ?></p>
        <span class="badge flex-shrink-0" style="background:<?= $cbg ?>;color:<?= $ctxt ?>"><?= htmlspecialchars($req['status']) ?></span>
      </div>
      <p class="text-xs mb-2" style="color:#9B7A82"><?= htmlspecialchars($req['id']) ?> • Filed: <?= htmlspecialchars((string) ($req['date'] ?? '—')) ?></p>
      <div class="progress-bar"><div class="progress-fill" style="width:<?= $prog ?>%;background:<?= $barColor ?>"></div></div>
      <p class="text-xs mt-1 text-right" style="color:<?= $barColor ?>"><?= $prog ?>%</p>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</div>

<div id="tracker-certificate-modal" class="tracker-certificate-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Certificate preview">
  <div class="tracker-certificate-dialog">
    <div class="tracker-certificate-header">
      <h2 id="tracker-certificate-title" class="text-base font-bold" style="color:var(--ink)">Certificate Preview</h2>
      <button type="button" class="tracker-certificate-close" onclick="closeCertificatePreview()" aria-label="Close certificate preview" title="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div id="tracker-certificate-content"></div>
  </div>
</div>

<script>
const requestData = <?= json_encode(array_map(function($r) use ($progressMap,$currentStepMap,$stepsAll) {
    return array_merge($r, [
        'progress'    => $progressMap[$r['status']] ?? 10,
        'currentStep' => $currentStepMap[$r['status']] ?? 0,
        'steps'       => $stepsAll,
    ]);
}, $myRequests)) ?>;

function generateDetailHTML(req, isMobile = false) {
  const isCertificateRequest = ['cog', 'gmc', 'coe'].includes(req.certificate_type)
    || /good moral|certificate of completion|certificate of enrollment/i.test(req.type || '');
    const showDownload = ['Ready for Release'].includes(req.status) && !isCertificateRequest;
  const showCertificatePreview = Boolean(req.certificate_id && req.certificate_completed_at);
  const statusColors = {
    'Pending': ['#FEF3C7', '#92400E'],
    'On Hold': ['#FFE4E6', '#9F1239'],
    'Ready for Release': ['#D1FAE5', '#065F46'],
  };
  const [statusBg, statusColor] = statusColors[req.status] || ['#F3F4F6', '#374151'];
    const stepsHTML = req.steps.map((step, i) => {
        const done = i < req.currentStep;
        const curr = i === req.currentStep;
        const bg = done ? 'var(--brand)' : curr ? '#F5C6A0' : '#F5E6CC';
        const col = done ? '#FFF8F0' : curr ? 'var(--brand-dark)' : '#C4A882';
        const border = curr ? '2px solid var(--brand)' : 'none';
        const connector = i < req.steps.length-1 ? `<div style="width:2px;height:20px;margin-top:4px;background:${done?'var(--brand)':'#F5E6CC'}"></div>` : '';
        const checkIcon = done ? `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>` : (i+1);
        return `<div class="flex items-center gap-3"><div class="flex flex-col items-center"><div style="width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700;background:${bg};color:${col};border:${border}">${checkIcon}</div>${connector}</div><div class="pb-4"><p class="text-sm font-medium" style="color:${done||curr?'var(--ink)':'#C4A882'}">${step}${curr?'<span class="block text-xs mt-0.5" style="color:var(--brand)">Current step</span>':''}</p></div></div>`;
    }).join('');

    return `
    <div class="tracker-generated-detail bg-white ${!isMobile ? 'rounded-2xl border overflow-hidden' : ''}" style="${!isMobile ? 'border-color:#E8D5B7' : ''}">
      <div class="p-5 ${!isMobile ? 'border-b' : 'mb-4'}" style="${!isMobile ? 'border-color:#E8D5B7;background:#FFF8F0' : ''}">
        <div class="flex items-start justify-between gap-3">
          <div>
            <h3 class="font-semibold" style="color:var(--ink)">${req.type}</h3>
            <p class="text-xs mt-0.5" style="color:#9B7A82">${req.id} • Filed: ${req.date}</p>
          </div>
          <div class="flex items-center gap-2 flex-shrink-0">
            <span class="badge" style="background:${statusBg};color:${statusColor}">${req.status}</span>
            ${showDownload ? `<button onclick="showToast('Download started!','success')" class="btn-primary text-xs py-1.5 px-3 gap-1"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg> Download</button>` : ''}
            ${showCertificatePreview ? `<button type="button" onclick="openCertificatePreview('${encodeURIComponent(req.id)}')" class="btn-outline text-xs py-1.5 px-3">View Certificate</button>` : ''}
          </div>
        </div>
      </div>
      <div class="p-5">
        <h4 class="text-xs font-semibold uppercase tracking-wide mb-4" style="color:#9B7A82">Processing Steps</h4>
        ${stepsHTML}
        <div class="tracker-remarks p-3 rounded-xl mt-2" style="background:#FFF8F0;border:1px solid #E8D5B7">
          <span class="tracker-remarks-icon" aria-hidden="true"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="1.8"><path d="M21 11.5a8.38 8.38 0 0 1-9 8.5 8.6 8.6 0 0 1-3.8-.9L3 20l1.1-4.2A8.2 8.2 0 0 1 3 11.5 8.38 8.38 0 0 1 12 3a8.38 8.38 0 0 1 9 8.5Z"/><path d="M8 11h.01M12 11h.01M16 11h.01"/></svg></span>
          <div><p class="text-xs font-semibold mb-1" style="color:var(--ink)">Remarks</p>
          <p class="text-xs leading-relaxed" style="color:#7A5C62">${req.remarks || 'No remarks.'}</p></div>
        </div>
      </div>
    </div>`;
}

function escapeCertificateText(value) {
  const div = document.createElement('div');
  div.textContent = value ?? '';
  return div.innerHTML;
}

function openCertificatePreview(requestId) {
  const req = requestData.find(item => item.id === decodeURIComponent(requestId));
  if (!req) return;

  const isCompletion = req.certificate_type === 'cog';
  const studentName = [req.first_name, req.middle_name, req.last_name].filter(Boolean).join(' ') || req.student || '';
  const certificateLrn = req.lrn || req.studentId || '';
  const certificateAcademicYear = req.academic_year || req.school_year || '';
  const certificateGradeLevel = req.grade_level || req.current_level || '';
  const certificateIssueDate = req.issue_date || req.date || '';
  const title = isCompletion ? 'CERTIFICATE OF COMPLETION' : 'CERTIFICATE OF GOOD MORAL CHARACTER';
  const body = isCompletion
    ? `This is to certify that learner <span class="tracker-certificate-line">${escapeCertificateText(studentName)}</span> with LRN <span class="tracker-certificate-line">${escapeCertificateText(certificateLrn)}</span> was officially enrolled under the <span class="tracker-certificate-line">${escapeCertificateText(req.track_strand)}</span> track / strand during the academic year <span class="tracker-certificate-line">${escapeCertificateText(certificateAcademicYear)}</span>.<p class="leading-8 mt-4">This further certifies that he/she was ranked <span class="tracker-certificate-line">${escapeCertificateText(req.batch_rank)}</span> of the students in his/her batch with a General Weighted Average of <span class="tracker-certificate-line">${escapeCertificateText(req.gwa)}</span>% and is therefore awarded <span class="tracker-certificate-line">${escapeCertificateText(req.award)}</span>.</p>`
    : `This is to certify that <span class="tracker-certificate-line">${escapeCertificateText(studentName)}</span> with LRN <span class="tracker-certificate-line">${escapeCertificateText(certificateLrn)}</span> is a bona fide Grade <span class="tracker-certificate-line">${escapeCertificateText(certificateGradeLevel)}</span> student of this institution, for the academic year <span class="tracker-certificate-line">${escapeCertificateText(certificateAcademicYear)}</span>.<p class="leading-8 mt-4">He / She manifested good behavior and had no record of any disciplinary sanctions arising from violations of school rules and regulations. The undersigned knows him/her as a person of good moral character.</p>`;
  const issueDate = certificateIssueDate ? new Date(certificateIssueDate).toLocaleDateString('en-US', {month:'long', day:'numeric', year:'numeric'}) : '';
  document.getElementById('tracker-certificate-title').textContent = isCompletion ? 'Certificate of Completion' : 'Good Moral Certificate';
  document.getElementById('tracker-certificate-content').innerHTML = `<div class="tracker-certificate-paper"><div class="text-center mb-8"><p class="text-sm font-bold uppercase" style="color:var(--ink)">South City Homes Academy Inc.</p><p class="text-xs mt-1" style="color:#7A5C62">Registrar's Office</p><h3 class="text-xl font-bold mt-8">${title}</h3></div><p class="leading-8">${body}</p><p class="leading-8 mt-4">This certification is issued upon the bearer's request on <span class="tracker-certificate-line">${escapeCertificateText(issueDate)}</span>, for <span class="tracker-certificate-line">${escapeCertificateText(req.purpose)}</span> purposes only.</p><div class="tracker-certificate-note">Preview only. This displays the information recorded for your certificate and is not the official certificate.</div></div>`;
  const modal = document.getElementById('tracker-certificate-modal');
  modal.classList.add('is-open');
  modal.setAttribute('aria-hidden', 'false');
  document.body.classList.add('tracker-certificate-open');
}

function closeCertificatePreview() {
  const modal = document.getElementById('tracker-certificate-modal');
  modal.classList.remove('is-open');
  modal.setAttribute('aria-hidden', 'true');
  document.body.classList.remove('tracker-certificate-open');
}

function selectRequest(id) {
    document.querySelectorAll('.tracker-row').forEach(r => {
        r.style.borderColor = '#E8D5B7'; r.style.background = '#FFFFFF';
    });
    const row = document.getElementById('row-' + id);
    if (row) { row.style.borderColor = 'var(--brand)'; row.style.background = '#FFF0F0'; }

    const req = requestData.find(r => r.id === id);
    if (!req) return;

    document.getElementById('detail-empty').style.display = 'none';
    const panel = document.getElementById('detail-panel');
    panel.style.display = '';
    panel.innerHTML = generateDetailHTML(req, false);
}

function selectRequestMobile(id) {
    const req = requestData.find(r => r.id === id);
    if (!req) return;

  document.querySelectorAll('.tracker-mobile-card').forEach(card => card.classList.remove('selected'));
  document.getElementById('mobile-row-' + id)?.classList.add('selected');

    document.getElementById('mobile-detail-title').textContent = req.type;
    const mobileContent = document.getElementById('mobile-detail-content');
    mobileContent.innerHTML = generateDetailHTML(req, true);
    
    const modal = document.getElementById('mobile-detail-modal');
    modal.classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeMobileDetail() {
    const modal = document.getElementById('mobile-detail-modal');
    modal.classList.add('hidden');
  document.querySelectorAll('.tracker-mobile-card').forEach(card => card.classList.remove('selected'));
    document.body.style.overflow = '';
}

// Search + category filtering is handled by the shared helpers in main.js
// (setFilterCategory / onFilterSearch / applyFilters).

// Auto-select request from notification
document.addEventListener('DOMContentLoaded', function() {
    const params = new URLSearchParams(window.location.search);
    const requestId = params.get('request_id');
    if (requestId) {
        // Check if mobile or desktop view
        const isMobileView = window.innerWidth < 1024;
        
        if (isMobileView) {
            const mobileBtn = document.getElementById('mobile-row-' + requestId);
            if (mobileBtn) {
                setTimeout(() => {
                    mobileBtn.click();
                }, 100);
            }
        } else {
            const desktopBtn = document.getElementById('row-' + requestId);
            if (desktopBtn) {
                setTimeout(() => {
                    desktopBtn.click();
                    desktopBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }, 100);
            }
        }
        // Clean up URL
        window.history.replaceState({}, document.title, window.location.pathname);
    }
});

// Desktop/mobile switching is handled by the .tracker-desktop / .tracker-mobile-list
// media queries — no resize handler needed.

// Close mobile modal on back button press
window.addEventListener('popstate', function() {
    const modal = document.getElementById('mobile-detail-modal');
    if (modal && !modal.classList.contains('hidden')) {
        closeMobileDetail();
    }
});
</script>

<?php include '../includes/layout_end.php'; ?>
