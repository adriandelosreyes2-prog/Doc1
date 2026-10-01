<?php
require_once '../includes/config.php';
$requiredRoles = ['student'];
require_once '../includes/auth.php';
$pageTitle = 'Certificate Preview';
$db = getDBConnection();
ensureCertificateTables($db);
$requestId = trim($_GET['request_id'] ?? '');
$stmt = $db->prepare("SELECT gc.*, dr.id AS request_id, dr.type, dr.student, dr.studentId, dr.grade_level AS request_grade_level, dr.current_level AS request_current_level, dr.school_year AS request_academic_year, dr.purpose AS request_purpose, dr.date AS request_date, u.first_name, u.middle_name, u.last_name, u.academic_year AS account_academic_year FROM generated_certificates gc JOIN document_requests dr ON CONVERT(dr.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(gc.request_id USING utf8mb4) COLLATE utf8mb4_unicode_ci LEFT JOIN users u ON u.studentId = dr.studentId WHERE gc.request_id = ? AND gc.completed_at IS NOT NULL AND dr.studentId = ? AND dr.deleted_at IS NULL");
$stmt->execute([$requestId, $user['studentId'] ?? '']);
$certificate = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$certificate) {
    http_response_code(404);
    $certificate = null;
}
$studentName = $certificate ? trim(($certificate['first_name'] ?? '') . ' ' . ($certificate['middle_name'] ?? '') . ' ' . ($certificate['last_name'] ?? '')) : '';
if ($studentName === '' && $certificate) $studentName = $certificate['student'];
$certificateLrn = trim((string) ($certificate['lrn'] ?? '')) !== '' ? $certificate['lrn'] : ($certificate['studentId'] ?? '');
$certificateAcademicYear = trim((string) ($certificate['academic_year'] ?? '')) !== '' ? $certificate['academic_year'] : ($certificate['request_academic_year'] ?? $certificate['account_academic_year'] ?? '');
$certificateGradeLevel = trim((string) ($certificate['grade_level'] ?? '')) !== '' ? $certificate['grade_level'] : ($certificate['request_grade_level'] ?? $certificate['request_current_level'] ?? '');
$certificatePurpose = trim((string) ($certificate['purpose'] ?? '')) !== '' ? $certificate['purpose'] : ($certificate['request_purpose'] ?? '');
$certificateIssueDate = trim((string) ($certificate['issue_date'] ?? '')) !== '' ? $certificate['issue_date'] : ($certificate['request_date'] ?? date('Y-m-d'));
include '../includes/layout.php';
?>
<style>
  .certificate-preview { max-width:60rem; margin:0 auto; padding:0 1rem 2rem; }
  .certificate-paper { background:#fff; border:1px solid #E8D5B7; box-shadow:0 12px 30px rgba(61,0,16,.08); padding:clamp(2rem,6vw,5rem); min-height:38rem; font-family:Georgia, 'Times New Roman', serif; color:#292929; }
  .certificate-paper h2 { color:#800020; letter-spacing:.12em; }
  .certificate-line { display:inline-block; min-width:8rem; border-bottom:1px solid #6B7280; padding:0 .25rem; font-weight:600; }
  .certificate-stamp-note { border:1px dashed #C4A882; background:#FFF8F0; color:#7A5C62; }
  .certificate-preview-header { display:flex; align-items:flex-start; justify-content:space-between; gap:1rem; margin-bottom:1.25rem; }
  .certificate-preview-header .btn-outline { white-space:nowrap; flex-shrink:0; }
  @media (max-width:640px) {
    .certificate-preview-header { flex-direction:column; gap:.75rem; }
    .certificate-preview-header .btn-outline { align-self:flex-start; }
  }
</style>
<div class="certificate-preview">
  <div class="certificate-preview-header"><div><h1 class="text-xl font-bold" style="color:#3D0010">Certificate Preview</h1><p class="text-sm mt-1" style="color:#7A5C62">Preview only. This screen shows the information recorded for your certificate; it is not the official certificate.</p></div><a href="tracker.php?request_id=<?= urlencode($requestId) ?>" class="btn-outline text-sm">Back to Tracker</a></div>
  <?php if (!$certificate): ?><div class="bg-white rounded-2xl border p-8 text-center" style="border-color:#E8D5B7"><h2 class="text-base font-semibold" style="color:#3D0010">Preview unavailable</h2><p class="text-sm mt-2" style="color:#7A5C62">This certificate has not been completed or does not belong to your account.</p></div>
  <?php else: ?>
  <div class="certificate-paper">
    <div class="text-center mb-10"><p class="text-sm font-bold uppercase" style="color:#3D0010">South City Homes Academy Inc.</p><p class="text-xs mt-1" style="color:#7A5C62">Registrar's Office</p><h2 class="text-2xl font-bold mt-10"><?= $certificate['certificate_type'] === 'cog' ? 'CERTIFICATE OF COMPLETION' : 'CERTIFICATE OF GOOD MORAL CHARACTER' ?></h2></div>
    <?php if ($certificate['certificate_type'] === 'cog'): ?>
      <p class="leading-8">This is to certify that learner <span class="certificate-line"><?= htmlspecialchars($studentName) ?></span> with LRN <span class="certificate-line"><?= htmlspecialchars($certificateLrn) ?></span> was officially enrolled under the <span class="certificate-line"><?= htmlspecialchars($certificate['track_strand'] ?? '') ?></span> track / strand during the academic year <span class="certificate-line"><?= htmlspecialchars($certificateAcademicYear) ?></span>.</p>
      <p class="leading-8 mt-4">This further certifies that he/she was ranked <span class="certificate-line"><?= htmlspecialchars($certificate['batch_rank']) ?></span> of the students in his/her batch with a General Weighted Average of <span class="certificate-line"><?= htmlspecialchars($certificate['gwa']) ?></span>% and is therefore awarded <span class="certificate-line"><?= htmlspecialchars($certificate['award']) ?></span>.</p>
    <?php else: ?>
      <p class="leading-8">This is to certify that <span class="certificate-line"><?= htmlspecialchars($studentName) ?></span> with LRN <span class="certificate-line"><?= htmlspecialchars($certificateLrn) ?></span> is a bona fide Grade <span class="certificate-line"><?= htmlspecialchars($certificateGradeLevel) ?></span> student of this institution, for the academic year <span class="certificate-line"><?= htmlspecialchars($certificateAcademicYear) ?></span>.</p>
      <p class="leading-8 mt-4">He / She manifested good behavior and had no record of any disciplinary sanctions arising from violations of school rules and regulations. The undersigned knows him/her as a person of good moral character.</p>
    <?php endif; ?>
    <p class="leading-8 mt-4">This certification is issued upon the bearer's request on <span class="certificate-line"><?= htmlspecialchars(date('F j, Y', strtotime($certificateIssueDate))) ?></span>, for <span class="certificate-line"><?= htmlspecialchars($certificatePurpose) ?></span> purposes only.</p>
    <div class="certificate-stamp-note text-center rounded-xl p-4 mt-12 text-sm">Preview only. This is not the official certificate; it only displays the information recorded for your certificate and cannot be used as an official document.</div>
  </div>
  <?php endif; ?>
</div>
<?php include '../includes/layout_end.php'; ?>
