    </main>
  </div><!-- end main content -->
</div><!-- end flex wrapper -->

<!-- Shared logout confirmation -->
<?php
$helpTopics = [];
$helpMyRequests = [];
try {
    if ($dbLayout instanceof PDO) {
        $helpTopics = $dbLayout->query("SELECT id, title, question, answer FROM help_topics WHERE active = 1 ORDER BY title, id")->fetchAll(PDO::FETCH_ASSOC);
        if (($user['role'] ?? '') === 'student' && !empty($user['id'])) {
            $helpMineStmt = $dbLayout->prepare("SELECT id, subject, message, status, response, created_at, updated_at FROM help_requests WHERE student_id = ? ORDER BY created_at DESC LIMIT 5");
            $helpMineStmt->execute([(int) $user['id']]);
            $helpMyRequests = $helpMineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Exception $e) {
    $helpTopics = [];
    $helpMyRequests = [];
}
$helpCategories = array_values(array_unique(array_map(static fn($t) => trim((string) $t['title']) ?: 'General', $helpTopics)));
$tourUser = isset($user) && is_array($user) ? $user : [];
$tourRole = in_array(($tourUser['role'] ?? ''), ['student', 'admin', 'superadmin'], true) ? $tourUser['role'] : 'student';
$isDashboardPage = basename((string) ($_SERVER['PHP_SELF'] ?? '')) === 'dashboard.php';
$tourCompleted = false;
if ($isDashboardPage && !empty($tourUser['id'])) {
  try {
    $tourDb = $dbLayout instanceof PDO ? $dbLayout : getDBConnection();
    ensureOnboardingTable($tourDb);
    $tourStmt = $tourDb->prepare("SELECT tour_version FROM user_onboarding WHERE user_id = ? AND tour_key = ? AND status IN ('completed', 'skipped')");
    $tourStmt->execute([(int) $tourUser['id'], $tourRole . '-dashboard']);
    $tourCompleted = (int) $tourStmt->fetchColumn() === ONBOARDING_TOUR_VERSION;
  } catch (Throwable $e) {
    error_log('Unable to load onboarding status: ' . $e->getMessage());
  }
}
?>
<style>
  /* ── Help modals (shared) ── */
  .hc-modal { width:min(560px, calc(100vw - 2rem)); max-height:min(720px, calc(100vh - 2rem)); display:flex; flex-direction:column; overflow:hidden; background:#FFFFFF; border-radius:1.1rem; box-shadow:0 24px 64px rgba(61,0,16,.28); }
  .hc-modal-sm { width:min(500px, calc(100vw - 2rem)); }
  .hc-head { display:flex; align-items:center; gap:.75rem; padding:1rem 1.25rem; border-bottom:1px solid #F0E2CF; flex-shrink:0; }
  .hc-head-icon { width:2.4rem; height:2.4rem; border-radius:.75rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; background:var(--brand); color:#FFF8F0; }
  .hc-head-icon.is-soft { background:#D1FAE5; color:#065F46; }
  .hc-head-text { flex:1; min-width:0; }
  .hc-eyebrow { font-size:.66rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#B45309; }
  .hc-title { font-size:1.1rem; font-weight:700; line-height:1.25; color:var(--ink); }
  .hc-close { width:2rem; height:2rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; border-radius:.6rem; color:#7A5C62; }
  .hc-close:hover { background:#FFF3E6; color:var(--brand); }
  .hc-body { flex:1 1 auto; min-height:0; overflow-y:auto; padding:1.1rem 1.25rem 1.25rem; scrollbar-width:thin; scrollbar-color:#D4AF8F #FFF8F0; }
  .hc-foot { flex-shrink:0; padding:.85rem 1.25rem; border-top:1px solid #F0E2CF; background:#FFF8F0; }
  .hc-muted { font-size:.85rem; color:#9B7A82; }
  .hc-section { margin-top:1.3rem; }
  .hc-section-title { margin-bottom:.5rem; font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#9B7A82; }

  /* Student: search, topics and guides */
  .hc-search { position:relative; }
  .hc-search svg { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); color:#9B7A82; pointer-events:none; }
  .hc-search input { width:100%; padding:.7rem .9rem .7rem 2.35rem; font-size:.9rem; color:var(--ink); background:#FFF8F0; border:1px solid #E8D5B7; border-radius:.8rem; outline:none; }
  .hc-search input:focus { background:#FFFFFF; border-color:var(--brand); box-shadow:0 0 0 3px var(--brand-ring); }
  .hc-chips { display:flex; gap:.35rem; overflow-x:auto; padding:.75rem 0 .1rem; scrollbar-width:none; }
  .hc-chips::-webkit-scrollbar { display:none; }
  .hc-chip { flex-shrink:0; padding:.3rem .75rem; border:1px solid #E8D5B7; border-radius:999px; background:#FFFFFF; font-size:.75rem; font-weight:600; color:#7A5C62; white-space:nowrap; }
  .hc-chip:hover { border-color:#C4A882; color:var(--brand); }
  .hc-chip.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .help-guide-list { display:flex; flex-direction:column; gap:.5rem; margin-top:.85rem; }
  .help-guide-item { border:1px solid #EFE2D0; border-radius:.8rem; background:#FFFFFF; transition:border-color .15s, box-shadow .15s; }
  .help-guide-item:hover { border-color:#D9C1A3; }
  .help-guide-item[open] { border-color:#E3B9C2; box-shadow:0 4px 14px rgba(61,0,16,.06); }
  .help-guide-item summary { display:flex; align-items:center; gap:.75rem; padding:.8rem .95rem; cursor:pointer; list-style:none; font-size:.87rem; font-weight:600; color:var(--ink); }
  .help-guide-item summary::-webkit-details-marker { display:none; }
  .hc-q { flex:1; min-width:0; }
  .hc-chev { flex-shrink:0; color:#9B7A82; transition:transform .2s; }
  .help-guide-item[open] .hc-chev { transform:rotate(180deg); color:var(--brand); }
  .help-guide-answer { padding:0 .95rem .9rem; font-size:.85rem; line-height:1.65; color:#5A4044; }
  .help-guide-empty { display:none; padding:1rem; border:1px dashed #D8BFA3; border-radius:.8rem; font-size:.85rem; text-align:center; color:#9B7A82; }

  /* Student: their own questions */
  .hc-mine { list-style:none; margin:0; padding:0; overflow:hidden; border:1px solid #EFE2D0; border-radius:.8rem; }
  .hc-mine li + li { border-top:1px solid #F5EADB; }
  .hc-mine-item { width:100%; display:flex; align-items:center; gap:.75rem; padding:.7rem .95rem; text-align:left; background:#FFFFFF; }
  button.hc-mine-item:hover { background:#FFF8F0; }
  .hc-mine-text { flex:1; min-width:0; display:flex; flex-direction:column; }
  .hc-mine-subject { font-size:.85rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hc-mine-date { font-size:.72rem; color:#9B7A82; }
  .hc-pill { flex-shrink:0; padding:.12rem .55rem; border-radius:999px; font-size:.68rem; font-weight:700; white-space:nowrap; }
  .hc-pill-wait { background:#FEF3C7; color:#92400E; }
  .hc-pill-done { background:#D1FAE5; color:#065F46; }

  /* Student: ask the Registrar */
  .hc-ask { margin-top:1.3rem; padding:1rem; border-radius:.9rem; background:#FFF8F0; border:1px solid #EFE2D0; }
  .hc-ask-head { display:flex; gap:.7rem; margin-bottom:.8rem; }
  .hc-ask-icon { width:2.1rem; height:2.1rem; border-radius:.65rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; background:#F5E6CC; color:var(--brand); }
  .hc-ask-head h4 { font-size:.92rem; font-weight:700; color:var(--ink); }
  .hc-ask-head p { margin-top:.1rem; font-size:.78rem; line-height:1.45; color:#7A5C62; }
  .hc-form { display:flex; flex-direction:column; gap:.3rem; }
  .hc-label { font-size:.75rem; font-weight:600; color:var(--ink); }
  .hc-label-row { display:flex; align-items:baseline; justify-content:space-between; margin-top:.4rem; }
  .hc-count { font-size:.7rem; color:#9B7A82; font-variant-numeric:tabular-nums; }
  .hc-form .form-input { background:#FFFFFF; }
  .hc-textarea { min-height:6rem; resize:vertical; line-height:1.5; }
  .hc-form .btn-primary { margin-top:.6rem; }

  /* Staff: help popover inbox */
  .hc-staff-top { display:flex; align-items:center; justify-content:space-between; margin-bottom:.6rem; }
  .hc-count-pill { font-size:.72rem; font-weight:600; color:#92400E; }
  .hc-inbox { display:flex; flex-direction:column; gap:.5rem; }
  .hc-inbox-avatar { width:2.1rem; height:2.1rem; border-radius:999px; display:flex; align-items:center; justify-content:center; flex-shrink:0; color:#FFF8F0; font-size:.7rem; font-weight:700; }
  .hc-inbox-body { flex:1; min-width:0; }
  .hc-inbox-item { position:relative; display:flex; align-items:flex-start; gap:.7rem; padding:.75rem .9rem; border:1px solid #EFE2D0; border-radius:.8rem; background:#FFFFFF; transition:border-color .15s, background .15s; }
  .hc-inbox-item:hover { border-color:#D9C1A3; background:#FFFCF8; }
  .hc-inbox-item.is-new { box-shadow:inset 3px 0 0 var(--brand); }
  .hc-inbox-top { display:flex; align-items:baseline; justify-content:space-between; gap:.75rem; }
  .hc-inbox-subject { font-size:.87rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .hc-inbox-time { flex-shrink:0; font-size:.7rem; color:#9B7A82; }
  .hc-inbox-from { margin-top:.1rem; font-size:.74rem; color:#7A5C62; }
  .hc-inbox-msg { margin-top:.3rem; font-size:.8rem; color:#5A4044; display:-webkit-box; -webkit-line-clamp:2; line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
  .hc-empty { padding:2.25rem 1rem; text-align:center; }
  .hc-empty-icon { width:2.75rem; height:2.75rem; margin:0 auto .6rem; border-radius:.9rem; display:flex; align-items:center; justify-content:center; background:#D1FAE5; color:#065F46; }

  /* Reply: a two-message conversation */
  .hc-thread { display:flex; flex-direction:column; gap:.75rem; }
  .hc-msg { padding:.85rem 1rem; border-radius:.9rem; }
  .hc-msg-you { margin-right:1.5rem; background:#FFF8F0; border:1px solid #EFE2D0; border-bottom-left-radius:.3rem; }
  .hc-msg-staff { margin-left:1.5rem; background:#ECFDF5; border:1px solid #BBF7D0; border-bottom-right-radius:.3rem; }
  .hc-msg-label { margin-bottom:.3rem; font-size:.66rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#9B7A82; }
  .hc-msg-staff .hc-msg-label { color:#047857; }
  .hc-msg-subject { margin-bottom:.2rem; font-size:.9rem; font-weight:700; color:var(--ink); overflow-wrap:anywhere; }
  .hc-msg-text { font-size:.86rem; line-height:1.6; color:#5A4044; white-space:pre-line; overflow-wrap:anywhere; }
  .hc-msg-staff .hc-msg-text { color:#064E3B; }
  .hc-reply-date { margin-top:.75rem; font-size:.74rem; text-align:right; }
  @media (max-width:520px) { .hc-msg-you { margin-right:0; } .hc-msg-staff { margin-left:0; } }
</style>

<div id="global-help-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="global-help-title">
  <div class="hc-modal">
    <div class="hc-head">
      <span class="hc-head-icon"><svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
      <div class="hc-head-text">
        <p class="hc-eyebrow">Documate Support</p>
        <h3 id="global-help-title" class="hc-title">Help Center</h3>
      </div>
      <button type="button" class="hc-close" onclick="closeModal('global-help-modal')" aria-label="Close help">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <?php if (($user['role'] ?? '') === 'student'): ?>
    <div class="hc-body">
      <div class="hc-search">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="search" id="help-guide-search" placeholder="Search for an answer..." aria-label="Search help guides" autocomplete="off">
      </div>

      <?php if (count($helpCategories) > 1): ?>
      <div class="hc-chips" role="group" aria-label="Filter guides by topic">
        <button type="button" class="hc-chip is-on" data-help-cat="" aria-pressed="true">All topics</button>
        <?php foreach ($helpCategories as $category): ?>
        <button type="button" class="hc-chip" data-help-cat="<?= htmlspecialchars($category) ?>" aria-pressed="false"><?= htmlspecialchars($category) ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="help-guide-list">
        <?php if ($helpTopics): foreach ($helpTopics as $topic): ?>
        <details class="help-guide-item" data-help-cat="<?= htmlspecialchars(trim((string) $topic['title']) ?: 'General') ?>" data-help-search="<?= htmlspecialchars(strtolower($topic['title'] . ' ' . $topic['question'] . ' ' . $topic['answer']), ENT_QUOTES, 'UTF-8') ?>">
          <summary>
            <span class="hc-q"><?= htmlspecialchars($topic['question']) ?></span>
            <svg class="hc-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
          </summary>
          <div class="help-guide-answer"><?= nl2br(htmlspecialchars($topic['answer'])) ?></div>
        </details>
        <?php endforeach; else: ?>
        <p class="hc-muted">No guides have been published yet. You can still ask a question below.</p>
        <?php endif; ?>
        <div id="help-guide-empty" class="help-guide-empty">No guide matches that. Ask the Registrar's Office below.</div>
      </div>

      <?php if ($helpMyRequests): ?>
      <section class="hc-section">
        <h4 class="hc-section-title">Your questions</h4>
        <ul class="hc-mine">
          <?php foreach ($helpMyRequests as $mine):
            $answered = $mine['status'] === 'answered' && trim((string) $mine['response']) !== '';
            $askedOn = date('M j, Y', strtotime($mine['created_at']));
          ?>
          <li>
            <?php if ($answered): ?>
            <button type="button" class="hc-mine-item"
                    data-subject="<?= htmlspecialchars($mine['subject']) ?>"
                    data-request="<?= htmlspecialchars($mine['message']) ?>"
                    data-reply="<?= htmlspecialchars($mine['response']) ?>"
                    data-date="<?= htmlspecialchars('Replied ' . date('M j, Y g:i A', strtotime($mine['updated_at']))) ?>">
              <span class="hc-mine-text"><span class="hc-mine-subject"><?= htmlspecialchars($mine['subject']) ?></span><span class="hc-mine-date">Asked <?= htmlspecialchars($askedOn) ?> · tap to read the reply</span></span>
              <span class="hc-pill hc-pill-done">Answered</span>
            </button>
            <?php else: ?>
            <div class="hc-mine-item">
              <span class="hc-mine-text"><span class="hc-mine-subject"><?= htmlspecialchars($mine['subject']) ?></span><span class="hc-mine-date">Asked <?= htmlspecialchars($askedOn) ?></span></span>
              <span class="hc-pill hc-pill-wait">Awaiting reply</span>
            </div>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>

      <section class="hc-ask" id="help-ask">
        <div class="hc-ask-head">
          <span class="hc-ask-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
          <div>
            <h4>Still need help?</h4>
            <p>Send your question to the Registrar's Office. You'll get the reply in your notifications.</p>
          </div>
        </div>
        <form method="post" action="/Doc1/student/help.php" class="hc-form">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="submit_request">
          <input type="hidden" name="return_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '/Doc1/student/dashboard.php', ENT_QUOTES, 'UTF-8') ?>">
          <label class="hc-label" for="help-subject">Subject</label>
          <input id="help-subject" name="subject" required maxlength="255" placeholder="e.g. My request is still pending" class="form-input w-full">
          <div class="hc-label-row">
            <label class="hc-label" for="help-message">Details</label>
            <span class="hc-count" id="help-message-count">0 / 5000</span>
          </div>
          <textarea id="help-message" name="message" required maxlength="5000" rows="4" placeholder="Say what happened and include the request ID or page if you have one." class="form-input w-full hc-textarea help-message-input"></textarea>
          <button class="btn-primary w-full justify-center" type="submit">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            Send question
          </button>
        </form>
      </section>
      <div class="hc-tour-row">
        <p>Want a quick introduction to the portal?</p>
        <button type="button" class="hc-tour-button" onclick="restartOnboardingTour()">Take the tour again</button>
      </div>
    </div>
    <?php else: ?>
    <div class="hc-body">
      <div class="hc-staff-top">
        <h4 class="hc-section-title" style="margin:0">Waiting for a reply</h4>
        <span class="help-modal-count hc-count-pill"></span>
      </div>
      <div id="help-request-list" class="hc-inbox"><p class="hc-muted">Loading questions...</p></div>
      <div class="hc-tour-row">
        <p>Want a quick introduction to the portal?</p>
        <button type="button" class="hc-tour-button" onclick="restartOnboardingTour()">Take the tour again</button>
      </div>
    </div>
    <div class="hc-foot">
      <a href="/Doc1/<?= htmlspecialchars($user['role'] ?? 'admin') ?>/help.php" class="btn-primary w-full justify-center">Open Help Center</a>
    </div>
    <?php endif; ?>
  </div>
</div>

<div id="onboarding-dim" class="onboarding-dim" hidden aria-hidden="true">
  <svg width="100%" height="100%" aria-hidden="true">
    <defs>
      <mask id="onboarding-mask" maskUnits="userSpaceOnUse" x="0" y="0" width="100%" height="100%">
        <rect x="0" y="0" width="100%" height="100%" fill="#fff"></rect>
        <rect id="onboarding-mask-hole" x="0" y="0" width="0" height="0" rx="12" fill="#000"></rect>
      </mask>
    </defs>
    <rect x="0" y="0" width="100%" height="100%" fill="rgba(28, 17, 20, .66)" mask="url(#onboarding-mask)"></rect>
  </svg>
</div>
<div id="onboarding-spotlight" class="onboarding-spotlight" hidden aria-hidden="true"></div>
<section id="onboarding-card" class="onboarding-card" role="dialog" aria-modal="true" aria-labelledby="onboarding-title" aria-describedby="onboarding-copy" hidden>
  <p id="onboarding-progress-label" class="onboarding-kicker" aria-live="polite"></p>
  <h2 id="onboarding-title" class="onboarding-title"></h2>
  <p id="onboarding-copy" class="onboarding-copy" aria-live="polite"></p>
  <div class="onboarding-progress" aria-hidden="true">
    <div class="onboarding-progress-track"><div id="onboarding-progress-fill" class="onboarding-progress-fill"></div></div>
    <span class="onboarding-progress-label">Tour</span>
  </div>
  <p id="onboarding-error" class="onboarding-error" role="alert" hidden></p>
  <div class="onboarding-controls">
    <button id="onboarding-back" type="button" class="onboarding-back" hidden>Back</button>
    <button id="onboarding-skip" type="button" class="onboarding-skip">Skip tour</button>
    <button id="onboarding-next" type="button" class="onboarding-next">Next</button>
  </div>
</section>

<div id="global-help-reply-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="global-help-reply-title">
  <div class="hc-modal hc-modal-sm">
    <div class="hc-head">
      <span class="hc-head-icon is-soft"><svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><polyline points="9 10 11 12 15 8"/></svg></span>
      <div class="hc-head-text">
        <p class="hc-eyebrow">Help Center</p>
        <h3 id="global-help-reply-title" class="hc-title">Reply from the Registrar</h3>
      </div>
      <button type="button" class="hc-close" onclick="closeModal('global-help-reply-modal')" aria-label="Close help reply">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="hc-body">
      <div class="hc-thread">
        <div class="hc-msg hc-msg-you">
          <p class="hc-msg-label">You asked</p>
          <p id="global-help-reply-subject" class="hc-msg-subject"></p>
          <p id="global-help-reply-request" class="hc-msg-text"></p>
        </div>
        <div class="hc-msg hc-msg-staff">
          <p class="hc-msg-label">Registrar's Office replied</p>
          <p id="global-help-reply-message" class="hc-msg-text"></p>
        </div>
      </div>
      <p id="global-help-reply-date" class="hc-muted hc-reply-date"></p>
    </div>
    <div class="hc-foot">
      <button type="button" class="btn-outline w-full justify-center" onclick="closeModal('global-help-reply-modal')">Done</button>
    </div>
  </div>
</div>
<!-- Shared logout confirmation -->
<div id="global-logout-modal" class="modal-overlay hidden">
  <div class="modal-box text-center">
    <div class="w-12 h-12 rounded-full flex items-center justify-center mx-auto mb-4" style="background:#FFE4E6">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
    </div>
    <h3 class="font-bold text-base mb-2" style="color:var(--ink)">Confirm Logout?</h3>
    <p class="text-sm mb-5" style="color:#7A5C62">Are you sure you want to sign out of your account?</p>
    <div class="flex gap-3">
      <button type="button" onclick="closeModal('global-logout-modal')" class="btn-outline flex-1 justify-center">Stay</button>
      <a href="/Doc1/logout.php" class="btn-danger flex-1 justify-center">Sign Out</a>
    </div>
  </div>
</div>

<!-- Toast Message from SESSION -->
<?php
if (isset($_SESSION['message'])) {
    $messageType = $_SESSION['message_type'] ?? 'success';
    $message = $_SESSION['message'];
    echo "<div id='toast-message-data' data-type='{$messageType}' style='display:none'>{$message}</div>";
    unset($_SESSION['message'], $_SESSION['message_type']);
}
?>

<script src="/Doc1/assets/js/main.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/main.js') ?>"></script>
<script>
window.DocumateOnboarding = <?= json_encode([
  'role' => $tourRole,
  'isDashboard' => $isDashboardPage,
  'completed' => $tourCompleted,
  'version' => ONBOARDING_TOUR_VERSION,
  'endpoint' => APP_BASE . '/api/onboarding.php',
  'dashboardUrl' => APP_BASE . '/' . $tourRole . '/dashboard.php',
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="/Doc1/assets/js/onboarding-tour.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/onboarding-tour.js') ?>"></script>
<script>
(function () {
  const search = document.getElementById('help-guide-search');
  const empty = document.getElementById('help-guide-empty');
  const guides = Array.from(document.querySelectorAll('.help-guide-item'));
  const chips = Array.from(document.querySelectorAll('.hc-chip'));
  let category = '';

  function filterGuides() {
    const query = search ? search.value.trim().toLowerCase() : '';
    let visible = 0;
    guides.forEach((guide) => {
      const matches = (!category || guide.dataset.helpCat === category)
        && (!query || (guide.dataset.helpSearch || '').includes(query));
      guide.style.display = matches ? '' : 'none';
      if (matches) visible++; else guide.removeAttribute('open');
    });
    if (empty) empty.style.display = guides.length && !visible ? 'block' : 'none';
  }

  if (search) search.addEventListener('input', filterGuides);
  chips.forEach((chip) => chip.addEventListener('click', () => {
    category = chip.dataset.helpCat || '';
    chips.forEach((other) => {
      const on = other === chip;
      other.classList.toggle('is-on', on);
      other.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    filterGuides();
  }));

  // One guide open at a time keeps the list short.
  guides.forEach((guide) => guide.addEventListener('toggle', () => {
    if (guide.open) guides.forEach((other) => { if (other !== guide) other.removeAttribute('open'); });
  }));

  const message = document.getElementById('help-message');
  const count = document.getElementById('help-message-count');
  if (message && count) {
    const max = Number(message.getAttribute('maxlength')) || 5000;
    const update = () => { count.textContent = message.value.length + ' / ' + max; };
    message.addEventListener('input', update);
    update();
  }

  // An answered question opens the same reply view as its notification.
  document.querySelectorAll('.hc-mine-item[data-reply]').forEach((item) => item.addEventListener('click', () => {
    openHelpReplyNotificationModal('Reply from the Registrar', '', item.dataset.date || '', item.dataset.subject || '', item.dataset.request || '', item.dataset.reply || '');
  }));
})();

(function () {
  const token = window.CSRF_TOKEN || (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  if (!token) return;

  function ensureFormToken(form) {
    if (!form || !form.tagName || form.tagName !== 'FORM') return;
    const method = (form.getAttribute('method') || 'GET').toUpperCase();
    if (method !== 'POST') return;
    if (!form.querySelector('input[name="csrf_token"]')) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'csrf_token';
      input.value = token;
      form.appendChild(input);
    }
  }

  document.querySelectorAll('form').forEach(ensureFormToken);
  const observer = new MutationObserver((mutations) => {
    mutations.forEach((m) => {
      m.addedNodes.forEach((node) => {
        if (node.nodeType !== 1) return;
        if (node.tagName === 'FORM') ensureFormToken(node);
        else if (node.querySelectorAll) node.querySelectorAll('form').forEach(ensureFormToken);
      });
    });
  });
  observer.observe(document.body, { childList: true, subtree: true });

  const origFetch = window.fetch;
  window.fetch = function (url, opts) {
    opts = opts || {};
    const method = String(opts.method || 'GET').toUpperCase();
    if (method !== 'GET' && method !== 'HEAD' && method !== 'OPTIONS') {
      const headers = new Headers(opts.headers || {});
      if (!headers.has('X-CSRF-Token')) headers.set('X-CSRF-Token', token);
      opts.headers = headers;
      if (opts.body instanceof FormData) {
        if (!opts.body.has('csrf_token')) opts.body.append('csrf_token', token);
      } else if (opts.body instanceof URLSearchParams) {
        if (!opts.body.has('csrf_token')) opts.body.append('csrf_token', token);
      }
    }
    return origFetch.call(this, url, opts);
  };
})();

// Real-time Notification System
let notifRefreshInterval;
let lastUnreadCount = 0;
const role = '<?= $user['role'] ?? 'student' ?>';
const notifPageHref = '<?= $notifHref ?? '/Doc1/student/notifications.php' ?>';

// New arrivals are detected by the highest notification id we have already
// seen, not by the unread count. The count resets to 0 on every page load,
// which made every navigation look like a fresh batch.
// Notifications the user triggered themselves. They already got a plain
// toast and a confirmation page, so these land in the notifications tab
// without a second, larger toast on top.
const SILENT_NOTIF_TYPES = ['request_submitted'];

// Kept per account in localStorage. Student and staff notifications come
// from different tables with unrelated ids, so one shared key could let one
// account's higher id silence another's new notifications on the same
// device. localStorage also survives signing in again, so something posted
// while the student was away still pops up on their next visit.
const NOTIF_SEEN_KEY = <?= json_encode('documateLastNotifId:' . ($user['role'] ?? 'guest') . ':' . (int) ($user['id'] ?? 0)) ?>;
let lastSeenNotifId = null;
let notifFetchInFlight = false;
try {
  const stored = parseInt(localStorage.getItem(NOTIF_SEEN_KEY) || '', 10);
  if (!isNaN(stored)) lastSeenNotifId = stored;
  sessionStorage.removeItem('documateLastNotifId');
} catch (e) { /* private mode */ }

function rememberNotifId(id) {
  lastSeenNotifId = id;
  try { localStorage.setItem(NOTIF_SEEN_KEY, String(id)); } catch (e) {}
}

// Check if this is an admin/superadmin user or student
const isAdminUser = ['admin', 'superadmin'].includes(role);
const isStudent = role === 'student';

console.log('Notification system initialized. User role:', role, 'Is admin user:', isAdminUser, 'Is student:', isStudent);

// Fetch notifications from API
async function fetchNotifications() {
  if (!isAdminUser && !isStudent) return;
  // A visibility check and the timer can fire together; one poll at a time
  // keeps the same notification from toasting twice.
  if (notifFetchInFlight) return;
  notifFetchInFlight = true;
  
  try {
    const response = await fetch('/Doc1/api/get_notifications.php', {
      method: 'GET',
      credentials: 'include', // Include cookies for session
      headers: {
        'Accept': 'application/json'
      }
    });
    if (!response.ok) {
      console.error('API error:', response.status);
      return;
    }
    
    const data = await response.json();
    
    if (data.success) {
      // Update badge if unread count changed
      const unreadCount = data.unread_count || 0;
      console.log('Fetched notifications. Unread count:', unreadCount, 'Last count:', lastUnreadCount);
      updateNotificationBadge(unreadCount);
      updateHelpBadge(data.help_unread_count || 0, (data.help_requests || []).length);
      if (isAdminUser) displayHelpRequests(data.help_requests || []);
      const helpModal = document.getElementById('global-help-modal');
      if (isAdminUser && helpModal && !helpModal.classList.contains('hidden')) {
        markHelpRequestsSeen(data.help_requests || []);
      }
      
      // Toast anything that arrived since the last poll.
      const items = data.notifications || [];
      const ids = items.map(n => parseInt(n.id, 10) || 0);
      const newest = ids.length ? Math.max.apply(null, ids) : 0;

      if (lastSeenNotifId === null) {
        // First visit on this device: don't replay old history, but still
        // pop up anything unread from the last half hour, so a notification
        // that arrived just before the page opened is not swallowed.
        const cutoff = Date.now() - 30 * 60 * 1000;
        const recent = items
          .filter(n => !Number(n.is_read) && SILENT_NOTIF_TYPES.indexOf(n.type) === -1)
          .filter(n => {
            const at = Date.parse(String(n.created_at || '').replace(' ', 'T'));
            return !isNaN(at) && at >= cutoff;
          })
          .sort((a, b) => (parseInt(a.id, 10) || 0) - (parseInt(b.id, 10) || 0));
        if (recent.length) {
          recent.slice(-3).forEach((n, i) => setTimeout(() => showNotificationToast(n), i * 350));
          try { if (navigator.vibrate) navigator.vibrate(35); } catch (e) {}
        }
        rememberNotifId(newest);
      } else if (newest > lastSeenNotifId) {
        const fresh = items
          .filter(n => (parseInt(n.id, 10) || 0) > lastSeenNotifId)
          .filter(n => SILENT_NOTIF_TYPES.indexOf(n.type) === -1)
          .sort((a, b) => (parseInt(a.id, 10) || 0) - (parseInt(b.id, 10) || 0));

        if (fresh.length) {
          // Show at most three so a backlog cannot bury the screen.
          fresh.slice(-3).forEach((n, i) => setTimeout(() => showNotificationToast(n), i * 350));
          try { if (navigator.vibrate) navigator.vibrate(35); } catch (e) {}
        }
        rememberNotifId(newest);
      }

      lastUnreadCount = unreadCount;
      
      // Update the notification list if panel is open
      const panel = document.getElementById('notif-panel');
      if (panel && !panel.classList.contains('hidden')) {
        displayNotifications(data.notifications);
      }
    } else {
      console.error('Notification API error:', data);
    }
  } catch (error) {
    console.error('Error fetching notifications:', error);
  } finally {
    notifFetchInFlight = false;
  }
}

// Update the notification badge
function updateNotificationBadge(unreadCount) {
  const badge = document.querySelector('.notif-badge');
  if (badge) {
    if (unreadCount > 0) {
      badge.style.display = 'block';
    } else {
      badge.style.display = 'none';
    }
  }
}

function updateHelpBadge(unreadCount, requestCount = 0) {
  const badge = document.querySelector('.help-badge');
  if (badge) badge.style.display = unreadCount > 0 ? 'block' : 'none';
  document.querySelectorAll('.help-modal-count').forEach((count) => {
    count.textContent = requestCount > 0 ? `${requestCount} waiting` : '';
  });
}

function displayHelpRequests(requests) {
  const list = document.getElementById('help-request-list');
  if (!list) return;
  if (!requests.length) {
    list.innerHTML = `
      <div class="hc-empty">
        <div class="hc-empty-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></div>
        <p class="text-sm font-semibold" style="color:var(--ink)">All caught up</p>
        <p class="hc-muted" style="font-size:.8rem;margin-top:.15rem">No student questions are waiting for a reply.</p>
      </div>`;
    return;
  }
  list.innerHTML = requests.map((request) => `
    <a href="/Doc1/${encodeURIComponent(role)}/help.php?request=${encodeURIComponent(request.id)}" class="hc-inbox-item${Number(request.is_seen) ? '' : ' is-new'}">
      <span class="hc-inbox-avatar" style="background:${/^#[0-9A-Fa-f]{6}$/.test(request.avatar_color || '') ? request.avatar_color : '#800020'}">${escapeHtml(helpInitials(request.student_name))}</span>
      <div class="hc-inbox-body">
        <div class="hc-inbox-top">
          <p class="hc-inbox-subject">${escapeHtml(request.subject || '')}</p>
          <span class="hc-inbox-time">${escapeHtml(helpTimeAgo(request.created_at))}</span>
        </div>
        <p class="hc-inbox-from">${escapeHtml((request.student_name || 'Student').trim())}${request.email ? ' · ' + escapeHtml(request.email) : ''}</p>
        <p class="hc-inbox-msg">${escapeHtml(request.message || '')}</p>
      </div>
    </a>`).join('');
}

// Up to two initials for a student's coloured avatar.
function helpInitials(name) {
  return String(name || 'Student').trim().split(/\s+/).slice(0, 2).map((word) => word.charAt(0).toUpperCase()).join('') || 'S';
}

function helpTimeAgo(value) {
  const at = Date.parse(String(value || '').replace(' ', 'T'));
  if (isNaN(at)) return '';
  const minutes = Math.max(0, Math.round((Date.now() - at) / 60000));
  if (minutes < 1) return 'Just now';
  if (minutes < 60) return minutes + 'm ago';
  const hours = Math.round(minutes / 60);
  if (hours < 24) return hours + 'h ago';
  const days = Math.round(hours / 24);
  return days < 7 ? days + 'd ago' : new Date(at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

async function markHelpRequestsSeen(requests) {
  const unseenIds = requests.filter((request) => !Number(request.is_seen)).map((request) => request.id);
  if (!unseenIds.length) return;
  try {
    const body = new URLSearchParams();
    unseenIds.forEach((id) => body.append('request_ids[]', id));
    const response = await fetch('/Doc1/api/mark_help_seen.php', { method: 'POST', body });
    if (response.ok) updateHelpBadge(0, requests.length);
  } catch (error) {
    console.error('Unable to mark help requests as seen:', error);
  }
}

// Toast for a newly arrived notification. Sits top-right on desktop and
// across the bottom on phones, clear of the header and inside the safe area.
function ensureNotifToastStack() {
  let stack = document.getElementById('notif-toast-stack');
  if (stack) return stack;

  const style = document.createElement('style');
  style.setAttribute('data-notif-toast', 'true');
  style.textContent = `
    #notif-toast-stack {
      position: fixed; z-index: 10000;
      display: flex; flex-direction: column; gap: .5rem;
      top: 4.5rem; right: 1.25rem; width: 21rem;
      pointer-events: none;
    }
    .notif-toast {
      pointer-events: auto;
      display: flex; align-items: flex-start; gap: .65rem;
      background: #FFFFFF; color: var(--ink);
      border: 1px solid #E8D5B7; border-left: 4px solid var(--brand);
      border-radius: .85rem; padding: .8rem .9rem;
      box-shadow: 0 10px 28px rgba(61,0,16,.16);
      cursor: pointer; text-align: left;
      animation: notifToastIn .28s cubic-bezier(.22,1,.36,1);
    }
    .notif-toast.is-leaving { animation: notifToastOut .25s ease-in forwards; }
    .notif-toast-icon {
      flex-shrink: 0; width: 2rem; height: 2rem; border-radius: .6rem;
      background: #F5E6CC; color: var(--brand);
      display: flex; align-items: center; justify-content: center;
    }
    .notif-toast-body { flex: 1; min-width: 0; }
    .notif-toast-title {
      font-size: .8125rem; font-weight: 700; line-height: 1.35;
      overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    }
    .notif-toast-msg {
      font-size: .75rem; line-height: 1.45; color: #7A5C62; margin-top: .15rem;
      display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
      overflow: hidden;
    }
    .notif-toast-close {
      flex-shrink: 0; border: 0; background: transparent; cursor: pointer;
      color: #B9A08A; font-size: 1.1rem; line-height: 1; padding: .1rem .2rem;
    }
    @keyframes notifToastIn  { from { transform: translateX(120%); opacity: 0 } to { transform: none; opacity: 1 } }
    @keyframes notifToastOut { to   { transform: translateX(120%); opacity: 0 } }

    @media (max-width: 639px) {
      #notif-toast-stack {
        top: auto; right: .75rem; left: .75rem; width: auto;
        bottom: calc(.75rem + env(safe-area-inset-bottom, 0px));
        flex-direction: column-reverse;
      }
      .notif-toast { box-shadow: 0 12px 30px rgba(61,0,16,.22); }
      @keyframes notifToastIn  { from { transform: translateY(130%); opacity: 0 } to { transform: none; opacity: 1 } }
      @keyframes notifToastOut { to   { transform: translateY(130%); opacity: 0 } }
    }
    @media (prefers-reduced-motion: reduce) {
      .notif-toast, .notif-toast.is-leaving { animation: none; }
    }
  `;
  document.head.appendChild(style);

  stack = document.createElement('div');
  stack.id = 'notif-toast-stack';
  document.body.appendChild(stack);
  return stack;
}

function showNotificationToast(notif) {
  const stack = ensureNotifToastStack();

  const card = document.createElement('div');
  card.className = 'notif-toast';
  card.setAttribute('role', 'status');

  const icon = document.createElement('div');
  icon.className = 'notif-toast-icon';
  icon.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>';

  const body = document.createElement('div');
  body.className = 'notif-toast-body';
  const title = document.createElement('div');
  title.className = 'notif-toast-title';
  title.textContent = notif.title || 'New notification';
  const msg = document.createElement('div');
  msg.className = 'notif-toast-msg';
  msg.textContent = (notif.message || '').trim();
  body.appendChild(title);
  if (msg.textContent) body.appendChild(msg);

  const close = document.createElement('button');
  close.className = 'notif-toast-close';
  close.type = 'button';
  close.setAttribute('aria-label', 'Dismiss notification');
  close.textContent = '×';

  card.appendChild(icon);
  card.appendChild(body);
  card.appendChild(close);

  let timer = null;
  function dismiss() {
    if (timer) clearTimeout(timer);
    card.classList.add('is-leaving');
    setTimeout(() => card.remove(), 260);
  }

  close.addEventListener('click', function (event) {
    event.stopPropagation();
    dismiss();
  });
  card.addEventListener('click', function () {
    window.location.href = notifPageHref;
  });

  stack.appendChild(card);
  timer = setTimeout(dismiss, 7000);

  // Never let a burst stack past four cards.
  while (stack.children.length > 4) {
    stack.removeChild(stack.firstElementChild);
  }
}

// Display notifications in dropdown
function displayNotifications(notifications) {
  const list = document.getElementById('notif-list');
  if (!list) return;
  
  if (notifications.length === 0) {
    list.innerHTML = '<div class="p-4 text-center text-sm" style="color:#9B7A82">No notifications</div>';
    return;
  }
  
  let content = '';
  notifications.forEach(notif => {
    const isRead = notif.is_read;
    const backgroundColor = isRead ? '#FFFFFF' : '#FFF8F0';
    const borderColor = isRead ? '#E8D5B7' : 'var(--brand)';
    const borderWidth = isRead ? '1px' : '2px';
    const badge = !isRead ? '<span class="flex-shrink-0 mt-0.5 px-1.5 py-0.5 rounded-full text-xs font-semibold leading-none" style="background:var(--brand);color:#FFF8F0">New</span>' : '';
    
    // Format time
    const notifTime = new Date(notif.created_at);
    const now = new Date();
    const diffMinutes = Math.floor((now - notifTime) / 60000);
    let timeStr = '';
    
    if (diffMinutes < 1) timeStr = 'Just now';
    else if (diffMinutes < 60) timeStr = `${diffMinutes}m ago`;
    else if (diffMinutes < 1440) timeStr = `${Math.floor(diffMinutes / 60)}h ago`;
    else timeStr = notifTime.toLocaleDateString();
    
    content += `
      <div class="notif-dropdown-item px-4 py-3 border-b hover:shadow-md cursor-pointer transition-all" 
           data-notif-id="${notif.id}"
           data-read="${isRead ? '1' : '0'}"
           data-related-id="${notif.related_id || ''}"
           data-related-type="${notif.related_type || ''}"
           data-notif-title="${escapeHtml(notif.title || '')}"
           data-notif-message="${escapeHtml(notif.message || '')}"
           data-help-subject="${escapeHtml(notif.help_subject || '')}"
           data-help-request="${escapeHtml(notif.help_request || '')}"
           data-help-reply="${escapeHtml(notif.help_reply || '')}"
           data-notif-time="${escapeHtml(timeStr)}"
           style="border-color:#E8D5B7; background-color: ${backgroundColor}; border-left: ${borderWidth} solid ${borderColor};">
        <div class="flex gap-2">
          <div class="flex-1 min-w-0">
            <div class="flex items-start justify-between gap-2">
              <p class="font-medium text-sm min-w-0" style="color:var(--ink)">${escapeHtml(notif.title)}</p>
              ${badge}
            </div>
            <p class="text-xs mt-0.5 line-clamp-2" style="color:#7A5C62">${escapeHtml(notif.message)}</p>
            ${notif.related_id && notif.related_type === 'request' ? `<p class="text-xs mt-1" style="color:var(--brand)">ID: ${escapeHtml(notif.related_id)}</p>` : ''}
            <p class="text-xs mt-1" style="color:#9B7A82">${timeStr}</p>
          </div>
        </div>
      </div>
    `;
  });
  
  list.innerHTML = content;
  
  // Add click handlers
  document.querySelectorAll('.notif-dropdown-item').forEach(item => {
    item.addEventListener('click', async function() {
      const notifId = this.dataset.notifId;
      const isRead = this.dataset.read === '1';
      const relatedType = this.dataset.relatedType;
      const relatedId = this.dataset.relatedId;

      if (!isRead) {
        // Mark as read
        try {
          await fetch('/Doc1/api/mark_notification_read.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ notification_id: notifId })
          });
          
          // Refresh notifications
          fetchNotifications();
        } catch (error) {
          console.error('Error marking notification as read:', error);
        }
      }

      if (relatedType === 'help') {
        openHelpReplyNotificationModal(this.dataset.notifTitle, this.dataset.notifMessage, this.dataset.notifTime, this.dataset.helpSubject, this.dataset.helpRequest, this.dataset.helpReply);
        return;
      }

      // Announcements live on the student dashboard.
      if (relatedType === 'announcement') {
        window.location.href = '/Doc1/student/dashboard.php#announcements';
        return;
      }
      
      // Open the request in the table if it's a request notification
      if (relatedType === 'request' && relatedId) {
        setTimeout(() => {
          // For students: navigate to tracker
          if (role === 'student') {
            window.location.href = '/Doc1/student/tracker.php?request_id=' + encodeURIComponent(relatedId);
            return;
          }
          
          // For admin: navigate to requests page with ID parameter
          if (role === 'admin') {
            window.location.href = '/Doc1/admin/requests.php?id=' + encodeURIComponent(relatedId);
            return;
          }
          
          // For superadmin: navigate to superadmin requests page with ID parameter
          if (role === 'superadmin') {
            window.location.href = '/Doc1/superadmin/requests.php?id=' + encodeURIComponent(relatedId);
            return;
          }
          
          // Close the notification panel after a brief delay
          const panel = document.getElementById('notif-panel');
          if (panel) {
            setTimeout(() => panel.classList.add('hidden'), 300);
          }
        }, 100);
      }
    });
  });
}

function openHelpReplyNotificationModal(title, message, date, subject, request, storedReply) {
  const modal = document.getElementById('global-help-reply-modal');
  if (!modal) return;
  const titleElement = document.getElementById('global-help-reply-title');
  const subjectElement = document.getElementById('global-help-reply-subject');
  const requestElement = document.getElementById('global-help-reply-request');
  const messageElement = document.getElementById('global-help-reply-message');
  const dateElement = document.getElementById('global-help-reply-date');
  if (titleElement) titleElement.textContent = title || 'Reply from the Registrar';
  const parsed = parseHelpReply(subject, request, storedReply || '', message || '');
  if (subjectElement) subjectElement.textContent = parsed.subject;
  if (requestElement) requestElement.textContent = parsed.request;
  if (messageElement) messageElement.textContent = parsed.reply;
  if (dateElement) dateElement.textContent = date || '';
  modal.classList.remove('hidden');
}

function parseHelpReply(subject, request, storedReply, message) {
  if (request) return { subject: subject || 'Help request', request, reply: storedReply || message || 'No reply content available.' };
  const match = message.match(/^Your question:\n([\s\S]*?)\n\n([\s\S]*?)\n\nRegistrar reply:\n([\s\S]*)$/);
  if (match) return { subject: match[1], request: match[2], reply: match[3] };
  const legacyMatch = message.match(/^Staff replied to\s+["']?(.+?)["']?:\s*([\s\S]+)$/i);
  if (legacyMatch) return { subject: subject || legacyMatch[1], request: 'Original request unavailable.', reply: legacyMatch[2] };
  return { subject: subject || 'Help request', request: 'Original request unavailable.', reply: message || 'No reply content available.' };
}

function escapeHtml(text) {
  const div = document.createElement('div');
  div.textContent = text;
  return div.innerHTML;
}

function toggleNotificationPanel() {
  const panel = document.getElementById('notif-panel');
  if (panel) {
    const isHidden = panel.classList.contains('hidden');
    panel.classList.toggle('hidden');
    if (isHidden) {
      fetchNotifications();
    }
  }
}

// Close panel when clicking outside
document.addEventListener('click', function(event) {
  const panel = document.getElementById('notif-panel');
  const bellBtn = event.target.closest('button[onclick*="toggleNotificationPanel"]');
  
  if (panel && !panel.contains(event.target) && !bellBtn) {
    panel.classList.add('hidden');
  }
});

// Close panel on ESC key
document.addEventListener('keydown', function(event) {
  if (event.key === 'Escape') {
    const panel = document.getElementById('notif-panel');
    if (panel && !panel.classList.contains('hidden')) {
      panel.classList.add('hidden');
    }
  }
});

// Initialize real-time polling
document.addEventListener('DOMContentLoaded', function() {
  if (isAdminUser || isStudent) {
    // Fetch immediately
    fetchNotifications();
    
    // Poll every 3-5 seconds
    notifRefreshInterval = setInterval(() => {
      fetchNotifications();
    }, 4000);

    // Phones pause timers while the browser is in the background, so check
    // straight away when the page comes back instead of waiting.
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') fetchNotifications();
    });
    window.addEventListener('pageshow', (event) => {
      if (event.persisted) fetchNotifications();
    });
  }
});

// Clean up on page unload
window.addEventListener('beforeunload', function() {
  if (notifRefreshInterval) {
    clearInterval(notifRefreshInterval);
  }
});
</script>
</body>
</html>
