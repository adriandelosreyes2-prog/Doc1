<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$user = $user ?? currentUser();
$pageTitle = 'Confirmation Slips';
$studentSlips = [];

// Document types with days for deadline calculation
$docTypesDeadlines = [
    'Transcript of Records / SF10' => 7,
    'Certificate of Enrollment' => 3,
    'Good Moral Certificate' => 3,
    'Education Service Contracting' => 3,
    'Recommendation Letter' => 3,
    'Assessment' => 3,
    'Transcript of Records' => 7,
    'Diploma' => 7,
    'Certificate of Graduation' => 7,
    'Honesty Pledge' => 1,
];

/** Catalog amounts win; these lists only cover documents renamed or retired long ago. */
function formatSlipFee(float $amount): string {
    return '₱' . number_format($amount, 2);
}

function getDocumentFee(string $type): string {
    $fees = [
        'Form 137 / SF10' => '₱200.00',
        'Certificate of Ranking' => '₱70.00',
        'Transcript of Records / SF10' => '₱200.00',
        'Certificate of Enrollment' => '₱70.00',
        'Good Moral Certificate' => '₱70.00',
        'Education Service Contracting' => '₱70.00',
        'Recommendation Letter' => '₱70.00',
        'Assessment' => '₱70.00',
    ];
    return $fees[$type] ?? '₱0.00';
}

function getDocumentDays(string $type): int {
    $days = [
        'Form 137 / SF10' => 7,
        'Certificate of Ranking' => 3,
        'Transcript of Records / SF10' => 7,
        'Certificate of Enrollment' => 3,
        'Good Moral Certificate' => 3,
        'Education Service Contracting' => 3,
        'Recommendation Letter' => 3,
        'Assessment' => 3,
        'Transcript of Records' => 7,
        'Diploma' => 7,
        'Certificate of Graduation' => 7,
        'Honesty Pledge' => 1,
    ];
    return $days[$type] ?? 7;
}

/** What the slip says about claiming; it follows the request's status. Returns [state, text]. */
function slipClaimStatus(string $status, string $claimBy, ?string $readyAt, ?string $claimedAt): array {
    $on = static fn(?string $at): ?string => $at ? date('M d, Y', strtotime($at)) : null;
    switch ($status) {
        case 'Claimed':
            return ['claimed', $on($claimedAt) ? 'Claimed on ' . $on($claimedAt) : 'Claimed'];
        case 'Ready for Release':
            return ['ready', $on($readyAt) ? 'Ready to claim since ' . $on($readyAt) : 'Ready to claim now'];
        case 'On Hold':
            return ['hold', 'Claim date on hold'];
        case 'Invalid':
            return ['invalid', 'Not available to claim'];
        default:
            return ['pending', 'Claim by: ' . $claimBy];
    }
}

function buildSlipFromRequest(array $req, array $catalogDays = [], array $catalogFees = []): array {
    // A request with no date on file still has to render, so fall back to today.
    $timestamp = strtotime((string) ($req['date'] ?? ''));
    if ($timestamp === false) {
        $timestamp = time();
    }
    // The document catalog's processing days win; the built-in list covers older document types.
    $daysToAdd = isset($catalogDays[$req['type']]) && (int) $catalogDays[$req['type']] > 0
        ? (int) $catalogDays[$req['type']]
        : getDocumentDays($req['type']);
    $claimBy = date('M d, Y', strtotime('+' . $daysToAdd . ' days', $timestamp));
    [$claimState, $claimText] = slipClaimStatus((string) $req['status'], $claimBy, $req['ready_at'] ?? null, $req['claimed_at'] ?? null);
    return [
        'id' => 'SLIP-' . substr($req['id'], 4),
        'reqId' => $req['id'],
        'type' => $req['type'],
        'date' => date('M d, Y', $timestamp),
        'issuedBy' => 'Registrar Office',
        'claimBy' => $claimBy,
        'claimState' => $claimState,
        'claimText' => $claimText,
        'days' => $daysToAdd,
        'status' => $req['status'],
        'fee' => isset($catalogFees[$req['type']]) ? formatSlipFee((float) $catalogFees[$req['type']]) : getDocumentFee($req['type']),
        'uploadedFile' => $req['uploaded_file'] ?? null,
    ];
}

try {
    $db = getDBConnection();
    ensureRequestMilestoneColumns($db);
    $catalogDays = $db->query('SELECT name, processing_days FROM document_types')->fetchAll(PDO::FETCH_KEY_PAIR);
    $catalogFees = $db->query('SELECT name, fee FROM document_types')->fetchAll(PDO::FETCH_KEY_PAIR);
    $stmt = $db->prepare('SELECT * FROM document_requests WHERE studentId = ? AND deleted_at IS NULL ORDER BY date DESC');
    $stmt->execute([$user['studentId'] ?? '']);
    $requests = $stmt->fetchAll();
    foreach ($requests as $req) {
        $studentSlips[] = buildSlipFromRequest($req, $catalogDays, $catalogFees);
    }
} catch (Exception $e) {
    $studentSlips = [];
}

if (!empty($_SESSION['student_slips']) && is_array($_SESSION['student_slips'])) {
    $existingIds = array_column($studentSlips, 'id');
    foreach ($_SESSION['student_slips'] as $slip) {
        if (!in_array($slip['id'], $existingIds, true)) {
            $studentSlips[] = $slip;
        }
    }
}

// A ?slip= in the URL (e.g. straight after submitting a request) is handled in the
// browser — it opens that slip's modal on load.

$slipClaimIcons = [
    'pending' => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
    'ready'   => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
    'claimed' => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>',
    'hold'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>',
    'invalid' => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
];

include '../includes/layout.php';
?>

<style>
  .slips-panel { background:#fff; border:1px solid #E8D5B7; border-radius:1rem; box-shadow:0 4px 16px rgba(61,0,16,.04); padding:.75rem; }
  .slips-title { display:flex; align-items:center; justify-content:space-between; padding:.35rem .25rem .75rem; }
  .slips-scroll > * + * { margin-top:1rem; }
  /* The page fills the viewport; only the slips scroll. */
  @media (min-width:1024px) {
    /* !important beats the layout's .overflow-y-auto utility on <main> */
    main { overflow:hidden !important; }
    .slips-shell { display:flex; flex-direction:column; height:100%; min-height:0; }
    .slips-shell > .mb-6 { flex:0 0 auto; }
    .slips-panel { flex:1 1 auto; min-height:0; display:flex; flex-direction:column; }
    .slips-title, .filter-bar { flex:0 0 auto; }
    .slips-scroll { flex:1 1 auto; min-height:0; overflow-y:auto; padding-right:.25rem; scrollbar-width:thin; scrollbar-color:#D4AF8F #FFF8F0; }
  }
  /* Slip modal */
  .slip-modal { position:fixed; inset:0; z-index:50; display:none; align-items:flex-start; justify-content:center; padding:1rem; overflow-y:auto; background:rgba(0,0,0,.62); }
  .slip-modal.is-open { display:flex; }
  /* Narrowing the dialog keeps the slip gutter-free while making it thinner */
  .slip-modal-dialog { width:min(100%, 28rem); margin:auto; padding:1.25rem; border-radius:1rem; background:#FFF8F0; box-shadow:0 20px 60px rgba(0,0,0,.25); }
  .slip-modal-header { display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:1rem; }
  .slip-modal-close { display:inline-flex; align-items:center; justify-content:center; width:2.25rem; height:2.25rem; flex-shrink:0; border-radius:999px; color:var(--brand); background:#F5E6CC; }
  /* The slip fills the dialog — no leftover gutters beside it */
  .confirmation-slip { width:100%; margin-inline:auto; }
  /* Claim line: follows the request from "claim by" to ready to claimed */
  .slip-claim { display:inline-flex; align-items:center; gap:.3rem; margin-top:.2rem; font-size:.75rem; font-weight:500; }
  .slip-claim svg { flex-shrink:0; }
  .slip-claim.is-pending { color:var(--brand); }
  .slip-claim.is-ready { color:#065F46; font-weight:600; }
  .slip-claim.is-claimed { color:#4B5563; }
  .slip-claim.is-hold { color:#92400E; }
  .slip-claim.is-invalid { color:#9F1239; }
  body.slip-modal-open { overflow:hidden; }
</style>

<div class="student-page-shell slips-shell">
  <div class="mb-6">
    <h1 class="text-xl font-bold" style="color:var(--ink)">Confirmation Slips</h1>
    <p class="text-sm mt-1" style="color:#7A5C62">View and download your document confirmation slips</p>
  </div>

  <div class="slips-panel">
    <div class="slips-title">
      <p class="text-sm font-semibold" style="color:var(--ink)">Your Slips</p>
    </div>
    <?php if (!empty($studentSlips)) renderStudentListFilter('slips', 'Search slips'); ?>
    <div class="slips-scroll" data-filter-list>
    <p data-filter-empty class="filter-no-match hidden">No slips match your search.</p>
    <?php if (empty($studentSlips)): ?>
    <div class="text-center py-16 bg-white rounded-2xl border" style="border-color:#E8D5B7">
      <p class="text-sm" style="color:#9B7A82">No confirmation slips available yet</p>
    </div>
    <?php endif; ?>
    <?php foreach ($studentSlips as $slip): ?>
    <div class="bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7"
         data-filter-item
         data-progress="<?= requestProgressPercent($slip['status']) ?>"
         data-date="<?= htmlspecialchars(date('Y-m-d', strtotime($slip['date']) ?: time()) . '|' . $slip['reqId']) ?>"
         data-search="<?= htmlspecialchars(strtolower($slip['id'] . ' ' . $slip['reqId'] . ' ' . $slip['type'] . ' ' . $slip['status'])) ?>">
      <div class="flex items-center gap-3 px-4 py-2 border-b" style="border-color:#E8D5B7;background:#FFF8F0">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="2"><polyline points="6 2 3 6 3 20 6 18 9 20 12 18 15 20 18 18 21 20 21 6 18 2"/></svg>
        <span class="text-xs font-semibold" style="color:var(--brand)"><?= htmlspecialchars($slip['id']) ?></span>
        <span class="ml-auto"><?= statusBadge($slip['status']) ?></span>
      </div>
      <div class="p-4 flex items-center justify-between gap-4 flex-wrap">
        <div>
          <p class="text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($slip['type']) ?></p>
          <p class="text-xs mt-0.5" style="color:#9B7A82">
            <?= htmlspecialchars($slip['fee']) ?> • Issued: <?= htmlspecialchars($slip['date']) ?>
          </p>
          <?php
            $claimState = $slip['claimState'] ?? 'pending';
            $claimText = $slip['claimText'] ?? (!empty($slip['claimBy']) && $slip['claimBy'] !== '—' ? 'Claim by: ' . $slip['claimBy'] : '');
          ?>
          <?php if ($claimText !== ''): ?>
          <p class="slip-claim is-<?= htmlspecialchars($claimState) ?>"><?= $slipClaimIcons[$claimState] ?? $slipClaimIcons['pending'] ?><?= htmlspecialchars($claimText) ?></p>
          <?php endif; ?>
        </div>
        <div class="flex items-center gap-2">
          <button type="button" onclick="openSlip('<?= htmlspecialchars($slip['id'], ENT_QUOTES) ?>')" class="btn-outline text-xs py-2 px-3">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg> View
          </button>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Slip viewer -->
<div id="slip-modal" class="slip-modal" role="dialog" aria-modal="true" aria-label="Confirmation slip" onclick="closeSlip(event)">
  <div class="slip-modal-dialog">
    <div class="slip-modal-header">
      <h2 class="text-base font-bold" style="color:var(--ink)">Confirmation Slip</h2>
      <button type="button" class="slip-modal-close" onclick="closeSlip(event)" aria-label="Close" title="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div id="slip-modal-body"></div>
    <div class="flex flex-wrap items-center gap-3 mt-4">
      <button type="button" id="slip-download" onclick="downloadImage('slip-print', 'Confirmation_Slip_' + (openSlipId || ''))" class="btn-primary" style="background:var(--brand);color:white;border:none;border-radius:8px;font-weight:600">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg> Download Image
      </button>
    </div>
  </div>
</div>

<script>
const slipData = <?= json_encode($studentSlips) ?>;
const slipStudent = <?= json_encode([
  'name' => $user['name'] ?? '',
  'lrn' => $user['studentId'] ?? '—',
  'year' => $user['academic_year'] ?? '—',
]) ?>;

function esc(v) {
  const d = document.createElement('div');
  d.textContent = v ?? '';
  return d.innerHTML;
}

// While the document is being prepared the slip shows the timeline; once it is ready or
// claimed (or held back) it shows that status instead.
function claimDetail(s) {
  if (s.claimState && s.claimState !== 'pending') return ['Claim Status', s.claimText];
  return ['Claim Timeline', s.days + ' Working Days' + (s.claimBy ? ' (by ' + s.claimBy + ')' : '')];
}

function slipHTML(s) {
  const pair = (l, v) => `<div><p class="text-xs font-semibold uppercase tracking-wide" style="color:#C4A882">${l}</p><p class="text-sm font-bold" style="color:var(--ink)">${esc(v)}</p></div>`;
  const detail = (l, v) => `<div><p class="text-xs font-semibold uppercase tracking-wide mb-0.5" style="color:#C4A882">${l}</p><p class="text-sm" style="color:var(--ink)">${esc(v)}</p></div>`;
  return `
  <div class="confirmation-slip bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7" id="slip-print">
    <div class="p-1" style="background:var(--brand)">
      <p class="text-center text-xs font-semibold py-1" style="color:#FFF8F0">OFFICIAL CONFIRMATION SLIP</p>
    </div>
    <div class="p-8">
      <div class="text-center mb-6 pb-4 border-b" style="border-color:#E8D5B7">
        <img src="<?= htmlspecialchars(brandLogoUrl(getBrandSettings(getDBConnection()))) ?>" alt="" style="width:48px;height:48px;object-fit:contain;margin:0 auto 8px">
        <p class="font-bold uppercase tracking-widest text-sm" style="color:var(--brand)">South City Homes Academy Inc.</p>
        <p class="text-xs" style="color:#9B7A82">Office of the Registrar</p>
      </div>
      <div class="grid grid-cols-2 gap-6 mb-6">
        <div class="space-y-3">
          ${pair('Slip Number', s.id)}${pair('Request Reference', s.reqId)}${pair('Date Issued', s.date)}
        </div>
        <div class="space-y-3">
          ${pair('Student Name', slipStudent.name)}${pair('LRN', slipStudent.lrn)}${pair('Academic Year', slipStudent.year)}
        </div>
      </div>
      <div class="p-4 rounded-xl mb-5" style="background:#FFF8F0;border:1px solid #E8D5B7">
        <div class="grid grid-cols-2 gap-4">
          ${detail('Document Requested', s.type)}${detail('Fee to Pay', s.fee)}${detail(...claimDetail(s))}${detail('Issued By', s.issuedBy)}
        </div>
      </div>
      <div class="flex items-start gap-3 p-4 rounded-xl" style="background:#FEF3C7">
        <svg class="flex-shrink-0 mt-0.5" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#92400E" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
        <p class="text-xs" style="color:#92400E"><strong>Important:</strong> Please keep a copy of this confirmation slip and present it when claiming your document. This serves as your official confirmation of request.</p>
      </div>
    </div>
  </div>`;
}

let openSlipId = '';

function openSlip(id) {
  const slip = slipData.find(s => s.id === id);
  if (!slip) return;
  openSlipId = slip.id;
  document.getElementById('slip-modal-body').innerHTML = slipHTML(slip);
  const modal = document.getElementById('slip-modal');
  modal.classList.add('is-open');
  document.body.classList.add('slip-modal-open');
}

function closeSlip(event) {
  if (event && event.target !== document.getElementById('slip-modal') && !event.currentTarget.classList.contains('slip-modal-close')) return;
  document.getElementById('slip-modal').classList.remove('is-open');
  document.body.classList.remove('slip-modal-open');
}

document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSlip(); });

// Opened straight from a new request (confirmation.php?slip=…)
document.addEventListener('DOMContentLoaded', () => {
  const wanted = new URLSearchParams(window.location.search).get('slip');
  if (wanted && slipData.some(s => s.id === wanted)) {
    openSlip(wanted);
    window.history.replaceState({}, document.title, window.location.pathname);
  }
});
</script>

<?php include '../includes/layout_end.php'; ?>
