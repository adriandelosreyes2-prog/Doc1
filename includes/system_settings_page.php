<?php
/**
 * System settings — document types (admin & superadmin).
 * Expects: $user, $settingsSelfPath (e.g. settings.php)
 */
$pageTitle = 'System Settings';
$user = $user ?? currentUser();
$db = getDBConnection();
ensureHelpTables($db);

// Saving returns to the section the change was made in, instead of dropping
// the user back on the first tab.
$settingsSectionFor = [
    'save_login_landing'     => 'login-landing',
    'save_doc_type'          => 'doc-types',
    'toggle_doc_active'      => 'doc-types',
    'save_help_topic'        => 'help-topics',
    'remove_help_topic'      => 'help-topics',
    'save_generate_settings' => 'generate-form',
    'save_branding'          => 'branding',
];
$settingsReturn = static function (string $action) use ($settingsSelfPath, $settingsSectionFor): void {
    $section = $settingsSectionFor[$action] ?? '';
    header('Location: ' . $settingsSelfPath . ($section !== '' ? '?section=' . $section : ''));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['settings_action'])) {
    $action = $_POST['settings_action'];

    if ($action === 'save_help_topic') {
      $title = trim((string) ($_POST['help_title'] ?? ''));
      $question = trim((string) ($_POST['help_question'] ?? ''));
      $answer = trim((string) ($_POST['help_answer'] ?? ''));
      if ($title !== '' && $question !== '' && $answer !== '') {
        $stmt = $db->prepare('INSERT INTO help_topics (title, question, answer, created_by) VALUES (?, ?, ?, ?)');
        $stmt->execute([$title, $question, $answer, (int) $user['id']]);
        $_SESSION['message'] = 'Help guide topic published.';
        $_SESSION['message_type'] = 'success';
      } else {
        $_SESSION['message'] = 'Complete the guide topic title, question, and answer.';
        $_SESSION['message_type'] = 'error';
      }
      $settingsReturn($action);
    }

    if ($action === 'remove_help_topic') {
      $stmt = $db->prepare('UPDATE help_topics SET active = 0 WHERE id = ?');
      $stmt->execute([(int) ($_POST['help_topic_id'] ?? 0)]);
      $_SESSION['message'] = 'Help guide topic unpublished.';
      $_SESSION['message_type'] = 'success';
      $settingsReturn($action);
    }

    if ($action === 'save_doc_type') {
        $existingId = !empty($_POST['doc_id']) ? (int) $_POST['doc_id'] : null;
        $result = saveDocumentTypeFromPost($db, $_POST, $existingId);
        if ($result['ok']) {
            addLog($db, $user['name'], $user['role'], $existingId ? 'Updated Document Type' : 'Added Document Type', 'admin', $_POST['name'] ?? '');
            $_SESSION['message'] = $existingId ? 'Document type updated.' : 'Document type added.';
            $_SESSION['message_type'] = 'success';
        } else {
            $_SESSION['message'] = $result['error'] ?? 'Could not save document type.';
            $_SESSION['message_type'] = 'error';
        }
        $settingsReturn($action);
    }

    if ($action === 'toggle_doc_active') {
        $id = (int) ($_POST['doc_id'] ?? 0);
        $active = !empty($_POST['set_active']);
        if ($id > 0 && setDocumentTypeActive($db, $id, $active)) {
            addLog($db, $user['name'], $user['role'], $active ? 'Reactivated Document Type' : 'Deactivated Document Type', 'admin', 'ID ' . $id);
            $_SESSION['message'] = $active ? 'Document type is active again.' : 'Document type deactivated.';
            $_SESSION['message_type'] = 'success';
        } else {
            $_SESSION['message'] = 'Could not update document type status.';
            $_SESSION['message_type'] = 'error';
        }
        $settingsReturn($action);
    }

    if ($action === 'save_generate_settings') {
        $updated = 0;
        if (!empty($_POST['gen_docs']) && is_array($_POST['gen_docs'])) {
            foreach ($_POST['gen_docs'] as $docId => $config) {
                $id = (int) $docId;
                if ($id <= 0) {
                    continue;
                }
                $showOnGenerate = true;
                $active = !empty($config['is_active']);
                if (updateDocumentTypeGenerateSettings($db, $id, $showOnGenerate, $active)) {
                    $updated++;
                }
            }
        }

        $purposes = preg_split('/\r\n|\r|\n/', trim($_POST['generate_purposes'] ?? '')) ?: [];
        saveGenerateFormPurposeOptions($db, $purposes);

        $tracks = preg_split('/\r\n|\r|\n/', trim($_POST['certificate_tracks'] ?? '')) ?: [];
        $strands = preg_split('/\r\n|\r|\n/', trim($_POST['certificate_strands'] ?? '')) ?: [];
        saveCertificateOptionLists($db, $tracks, $strands);

        $typeOptions = [
            'urgent' => !empty($_POST['request_types']['urgent']),
            'first_request' => !empty($_POST['request_types']['first_request']),
            'entrust_bearer' => !empty($_POST['request_types']['entrust_bearer']),
        ];
        saveGenerateFormRequestTypeOptions($db, $typeOptions);

        addLog($db, $user['name'], $user['role'], 'Saved Generate Form Settings', 'admin', 'Updated ' . $updated . ' document types');
        $_SESSION['message'] = 'Generate form settings saved.';
        $_SESSION['message_type'] = 'success';
        $settingsReturn($action);
    }

    if ($action === 'save_login_landing') {
        $heading = trim($_POST['login_heading'] ?? '');
        $description = trim($_POST['login_description'] ?? '');
        $features = preg_split('/\r\n|\r|\n/', trim($_POST['login_features'] ?? '')) ?: [];
        if (saveLoginLandingContent($db, $heading, $description, $features)) {
            addLog($db, $user['name'], $user['role'], 'Saved Login Landing Content', 'admin', 'Updated login page landing text');
            $_SESSION['message'] = 'Login page landing content saved.';
            $_SESSION['message_type'] = 'success';
        } else {
            $_SESSION['message'] = 'Could not save login landing content.';
            $_SESSION['message_type'] = 'error';
        }
        $settingsReturn($action);
    }

    if ($action === 'save_branding') {
        $problem = '';
        $logoName = null;

        if (!empty($_POST['remove_logo'])) {
            clearBrandLogo($db);
        } elseif (!empty($_FILES['brand_logo']['name'])) {
            $result = storeBrandLogo($db, $_FILES['brand_logo']);
            if (!$result['ok']) {
                $problem = $result['error'];
            } else {
                $logoName = $result['filename'];
            }
        }

        if ($problem === '') {
            saveBrandSettings($db, (string) ($_POST['brand_theme'] ?? 'maroon'), (string) ($_POST['brand_custom_color'] ?? BRAND_DEFAULT_COLOR), $logoName);
            addLog($db, $user['name'], $user['role'], 'Saved Branding Settings', 'admin',
                'Theme: ' . ($_POST['brand_theme'] ?? 'maroon') . ($logoName ? ' · new logo uploaded' : '') . (!empty($_POST['remove_logo']) ? ' · logo reset' : ''));
            $_SESSION['message'] = 'Branding saved.';
            $_SESSION['message_type'] = 'success';
        } else {
            $_SESSION['message'] = $problem;
            $_SESSION['message_type'] = 'error';
        }
        $settingsReturn($action);
    }
}

$docTypesAdmin = getAllDocumentTypesForAdmin($db);
$generateDocTypes = array_values(array_filter($docTypesAdmin, fn($doc) => $doc['show_on_generate'] && !in_array($doc['slug'], ['esc', 'rec', 'ass'], true)));
$generatePurposes = getGenerateFormPurposeOptions($db);
$generateRequestTypes = getGenerateFormRequestTypeOptions($db);
$certificateOptions = getCertificateOptionLists($db);
$loginLandingContent = getLoginLandingContent($db);
$brandSettings = getBrandSettings($db, true);
$brandThemeList = brandThemes();
$brandLogoPreview = brandLogoUrl($brandSettings);
$helpTopics = $db->query('SELECT id, title, question, answer FROM help_topics WHERE active = 1 ORDER BY updated_at DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/layout.php';
?>
 
<!-- Full width like the other pages, and a fixed frame: the page never
     scrolls, only the panel contents do. -->
<div class="w-full h-full flex flex-col min-h-0">
  <div class="mb-6 flex items-start justify-between gap-4 flex-shrink-0">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">System Settings</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">What the school can change for itself — pick a section on the left. Each one saves on its own.</p>
    </div>

  </div>

  <div class="bg-white rounded-2xl border overflow-hidden flex flex-1 min-h-0" style="border-color:#E8D5B7">
    <!-- Sidebar sections -->
    <aside class="set-aside border-r flex-shrink-0 overflow-y-auto" style="border-color:#E8D5B7;background:#FFF8F0">
      <?php
      // One list drives the nav: name, what it changes, and its icon path.
      $settingsNav = [
        'login-landing'  => ['Login Landing', 'Headline and features on the sign-in page',
                             '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18"/>'],
        'doc-types'      => ['Document Types', 'Fees, processing days and requirements',
                             '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/>'],
        'help-topics'    => ['Help Guide Topics', 'Questions students read in the Help Center',
                             '<circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12" y2="17"/>'],
        'generate-form'  => ['Generate Form', 'Purposes, tracks and strands for printed forms',
                             '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>'],
        'branding'       => ['Branding &amp; Theme', 'School colour and logo across the system',
                             '<circle cx="13.5" cy="6.5" r=".5"/><circle cx="17.5" cy="10.5" r=".5"/><circle cx="8.5" cy="7.5" r=".5"/><circle cx="6.5" cy="12.5" r=".5"/><path d="M12 2a10 10 0 0 0 0 20 2 2 0 0 0 2-2v-1a2 2 0 0 1 2-2h1a4 4 0 0 0 4-4 10 10 0 0 0-9-11Z"/>'],
      ];
      ?>
      <p class="set-nav-title">Sections</p>
      <nav class="set-nav">
        <?php foreach ($settingsNav as $key => [$label, $hint, $icon]): ?>
        <button id="tab-<?= $key ?>" type="button" class="set-tab<?= $key === 'login-landing' ? ' is-on' : '' ?>" onclick="activateSection('<?= $key ?>')">
          <span class="set-tab-icon" aria-hidden="true">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $icon ?></svg>
          </span>
          <span class="set-tab-text">
            <span class="set-tab-label"><?= $label ?></span>
            <span class="set-tab-hint"><?= $hint ?></span>
          </span>
          <span class="set-tab-dot" data-unsaved-for="<?= $key ?>" hidden title="This section has unsaved changes"></span>
        </button>
        <?php endforeach; ?>
      </nav>
    </aside>

    <!-- Content area — the only scroller on this page -->
    <div class="flex-1 p-5 min-w-0 overflow-y-auto">
      <div id="config-content">
        <div id="section-login-landing" class="mb-6 bg-white rounded-2xl border p-6" style="border-color:#E8D5B7; display:block;">
          <div class="mb-4">
            <h2 class="font-semibold text-sm" style="color:var(--ink)">Login Page Landing Content</h2>
            <p class="text-xs mt-1" style="color:#7A5C62">Edit the landing headline, subtitle, and feature list shown on the login page.</p>
          </div>
          <form method="POST" class="space-y-4">
            <input type="hidden" name="settings_action" value="save_login_landing">
            <div>
              <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Headline</label>
              <input type="text" name="login_heading" value="<?= htmlspecialchars($loginLandingContent['heading']) ?>" class="form-input w-full" placeholder="Request School Documents Made Easy">
            </div>
            <div>
              <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Subtitle</label>
              <textarea name="login_description" rows="3" class="form-input w-full" placeholder="Allow students to easily request academic records and school documents anytime & anywhere."><?= htmlspecialchars($loginLandingContent['description']) ?></textarea>
            </div>
            <div>
              <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Feature items</label>
              <textarea name="login_features" rows="4" class="form-input w-full" placeholder="Request official documents anytime\nTrack your document status in real-time\nReceive instant notifications & confirmation slips"><?= htmlspecialchars(implode("\n", $loginLandingContent['features'])) ?></textarea>
              <p class="text-xs mt-2" style="color:#9B7A82">Enter one feature per line. These items appear as the checklist on the login page.</p>
            </div>
            <div class="set-dirty" id="dirty-login-landing" hidden>
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12" y2="16"/></svg>
              <span class="set-dirty-note">Unsaved changes in this section.</span>
            </div>
            <div class="set-dirty" id="dirty-branding" hidden>
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12" y2="16"/></svg>
              <span class="set-dirty-note">Unsaved changes in this section.</span>
            </div>
            <div class="flex justify-end">
              <button type="submit" class="btn-primary">Save Login Landing Content</button>
            </div>
          </form>
        </div>

        <style>
          /* ---- Section navigation ----
             Each section names what it changes, so the list can be scanned
             without opening every panel. */
          .set-aside { width:17.5rem; padding:1rem .85rem; }
          .set-nav-title { margin:.1rem .35rem .5rem; font-size:.63rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#9B7A82; }
          .set-nav { display:flex; flex-direction:column; gap:.2rem; }
          .set-tab {
            display:flex; align-items:flex-start; gap:.6rem; width:100%; text-align:left;
            padding:.6rem .7rem; border:1px solid transparent; border-radius:.8rem;
            background:transparent; color:#5A4044; transition:background .15s, color .15s;
          }
          .set-tab:hover { background:#F5E6CC; }
          .set-tab.is-on { background:var(--brand); color:#FFF8F0; }
          .set-tab.is-on:hover { background:var(--brand-hover); }
          .set-tab-icon { display:flex; flex-shrink:0; margin-top:.1rem; opacity:.85; }
          .set-tab-text { display:flex; flex-direction:column; min-width:0; }
          .set-tab-label { font-size:.82rem; font-weight:600; }
          .set-tab-hint { font-size:.68rem; line-height:1.3; color:#8A6B71; }
          .set-tab.is-on .set-tab-hint { color:rgba(255,248,240,.78); }
          /* A dot marks a section whose form has been edited but not saved. */
          .set-tab-dot { width:.45rem; height:.45rem; margin:.35rem 0 0 auto; flex-shrink:0; border-radius:999px; background:#D97706; }
          .set-tab.is-on .set-tab-dot { background:#FFF8F0; }
          .set-tab-dot[hidden] { display:none; }

          /* ---- Unsaved-changes bar ----
             Sits at the bottom of a section that has been edited, so nothing is
             lost by clicking away. */
          .set-dirty {
            position:sticky; bottom:0; z-index:5;
            display:flex; align-items:center; gap:.65rem; margin-top:1rem;
            padding:.6rem .85rem; border:1px solid #F5E0A3; border-radius:.75rem;
            background:#FEF3C7; color:#92400E; font-size:.75rem; font-weight:600;
          }
          .set-dirty[hidden] { display:none; }
          .set-dirty-note { min-width:0; }

          @media (max-width:900px) {
            .set-aside { width:13rem; }
            .set-tab-hint { display:none; }
          }

          /* ---- Branding & Theme ----
             Full-width cards stacked in the order the work happens: the logo,
             then the colour, then what both look like together. */
          .bd-stack { display:flex; flex-direction:column; gap:1rem; }
          .bd-card { border:1px solid #E8D5B7; border-radius:1rem; padding:1.1rem 1.15rem; background:#FFFCF8; }
          /* The logo needs one line, so its heading and controls sit side by side. */
          .bd-card-logo { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:1rem 2rem; }
          .bd-card-logo .bd-card-head { flex:1 1 15rem; min-width:0; }
          .bd-card-logo .bd-logo-row { margin-top:0; }
          .bd-card-head h3 { font-size:.85rem; font-weight:700; color:var(--ink); }
          .bd-card-head p { margin-top:.15rem; font-size:.72rem; color:#7A5C62; }

          .bd-logo-row { display:flex; align-items:center; gap:1rem; margin-top:.9rem; }
          .bd-logo-tile { width:4.5rem; height:4.5rem; flex-shrink:0; display:flex; align-items:center; justify-content:center; padding:.55rem;
            background:#FFFFFF; border:1px solid #E8D5B7; border-radius:999px; }
          .bd-logo-tile img { max-width:100%; max-height:100%; object-fit:contain; }
          .bd-logo-actions { min-width:0; flex:1; }
          .bd-upload-btn { display:inline-flex; align-items:center; gap:.45rem; padding:.45rem .85rem; border-radius:.65rem;
            border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.78rem; font-weight:600; }
          .bd-upload-btn:hover { background:#F5E6CC; border-color:#D4AF8F; }
          .bd-file-name { margin-top:.4rem; font-size:.7rem; color:#9B7A82; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
          .bd-check { display:inline-flex; align-items:center; gap:.4rem; margin-top:.5rem; font-size:.72rem; color:#7A5C62; cursor:pointer; }

          /* Colours read as a set, so they sit in a grid rather than a long list. */
          .bd-swatches { display:grid; grid-template-columns:repeat(auto-fit, minmax(10rem, 1fr)); gap:.55rem; margin-top:.9rem; }
          .bd-swatch { position:relative; display:flex; align-items:center; gap:.6rem; padding:.6rem .7rem; border:1px solid #E8D5B7; border-radius:.8rem;
            background:#FFFFFF; font-size:.78rem; color:#5A4044; cursor:pointer; transition:border-color .15s, box-shadow .15s; }
          .bd-swatch:hover { border-color:#D4AF8F; }
          .bd-swatch.is-on { border-color:var(--brand); box-shadow:inset 0 0 0 1px var(--brand); color:var(--ink); font-weight:600; }
          .bd-swatch input { position:absolute; opacity:0; width:1px; height:1px; }
          .bd-swatch-name { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
          .bd-chip { width:1.6rem; height:1.6rem; border-radius:999px; flex-shrink:0; box-shadow:inset 0 0 0 1px rgba(61,0,16,.12); }
          .bd-tick { margin-left:auto; flex-shrink:0; color:var(--brand); opacity:0; }
          .bd-swatch.is-on .bd-tick { opacity:1; }
          .bd-custom { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; margin-top:.75rem; padding-top:.75rem; border-top:1px solid #F0E2CF; }
          .bd-custom-label { font-size:.72rem; color:#7A5C62; margin-right:.1rem; }
          .bd-custom input[type="color"] { width:2.2rem; height:2.2rem; padding:0; border:1px solid #E8D5B7; border-radius:.55rem; background:none; cursor:pointer; }
          .bd-hex { width:6.5rem; padding:.4rem .55rem; border:1px solid #E8D5B7; border-radius:.55rem; background:#FFFFFF;
            font-size:.76rem; font-family:ui-monospace, monospace; color:var(--ink); text-transform:uppercase; }

          /* A small stand-in for the app, so the colour is judged in context */
          .bd-preview { display:flex; border:1px solid #E8D5B7; border-radius:.9rem; overflow:hidden; margin-top:.9rem; background:#FFFFFF; }
          .bd-preview-side { width:11rem; flex-shrink:0; padding:.85rem .7rem; display:flex; flex-direction:column; gap:.4rem; color:#FFF8F0;
            background:linear-gradient(180deg,var(--brand-dark) 0%,var(--brand-mid) 50%,var(--brand) 100%); }
          .bd-preview-brand { display:flex; align-items:center; gap:.5rem; margin-bottom:.35rem; font-size:.8rem; font-weight:700; }
          .bd-preview-logo { width:1.75rem; height:1.75rem; flex-shrink:0; display:flex; align-items:center; justify-content:center;
            background:#FFF8F0; border-radius:999px; padding:.2rem; }
          .bd-preview-logo img { max-width:100%; max-height:100%; object-fit:contain; }
          .bd-preview-nav { padding:.3rem .5rem; border-radius:.5rem; font-size:.72rem; color:rgba(255,248,240,.72); }
          .bd-preview-nav.is-on { background:rgba(255,248,240,.16); color:#FFF8F0; font-weight:600; }
          .bd-preview-main { flex:1; min-width:0; padding:.9rem 1rem; display:flex; flex-direction:column; gap:.55rem; background:#FFF8F0; }
          .bd-preview-title { font-size:.85rem; font-weight:700; color:var(--ink); }
          .bd-preview-row { display:flex; align-items:center; gap:.5rem; }
          .bd-preview-btn { padding:.4rem .8rem; border-radius:.6rem; background:var(--brand); color:#FFF8F0; font-size:.74rem; font-weight:600; }
          .bd-preview-ghost { padding:.4rem .8rem; border-radius:.6rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.74rem; font-weight:600; }
          .bd-preview-link { font-size:.74rem; font-weight:600; color:var(--brand); }

          .bd-actions { display:flex; flex-wrap:wrap; align-items:center; gap:.75rem; margin-top:1rem; }
          .bd-note { font-size:.72rem; color:#9B7A82; }
          @media (max-width:900px) {
            .bd-card-logo { align-items:flex-start; }
            .bd-preview { flex-direction:column; }
            .bd-preview-side { width:100%; }
          }
        </style>

        <div id="section-branding" class="bg-white rounded-2xl border p-6" style="display:none;border-color:#E8D5B7">
          <div class="mb-5">
            <h2 class="font-semibold text-sm" style="color:var(--ink)">Branding &amp; Theme</h2>
            <p class="text-xs mt-1" style="color:#7A5C62">The school logo and the colour used across Documate. Changes apply to everyone.</p>
          </div>

          <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="settings_action" value="save_branding">

            <div class="bd-stack">
              <section class="bd-card bd-card-logo">
                <div class="bd-card-head">
                  <h3>School logo</h3>
                  <p>Shown in the menu, login page, confirmation slips and reports.</p>
                </div>
                <div class="bd-logo-row">
                  <span class="bd-logo-tile">
                    <img id="brand-logo-preview" src="<?= htmlspecialchars($brandLogoPreview) ?>" data-default="<?= htmlspecialchars(APP_BASE . '/assets/images/school-seal.png') ?>" alt="Current school logo">
                  </span>
                  <div class="bd-logo-actions">
                    <button type="button" class="bd-upload-btn" onclick="document.getElementById('brand-logo-input').click()">
                      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 5 17 10"/><line x1="12" y1="5" x2="12" y2="19"/></svg>
                      Choose image
                    </button>
                    <p class="bd-file-name" id="brand-logo-name">PNG or JPG &middot; square works best &middot; max 2 MB</p>
                    <?php if ($brandSettings['logo'] !== ''): ?>
                    <label class="bd-check">
                      <input type="checkbox" name="remove_logo" value="1" onchange="useDefaultLogo(this.checked)"> Go back to the default school seal
                    </label>
                    <?php endif; ?>
                  </div>
                </div>
                <input type="file" id="brand-logo-input" name="brand_logo" accept=".png,.jpg,.jpeg,image/png,image/jpeg" class="hidden" onchange="previewBrandLogo(event)">
              </section>

              <section class="bd-card">
                <div class="bd-card-head">
                  <h3>Theme colour</h3>
                  <p>Used for the menu, buttons, links and highlights. Maroon is the school's default.</p>
                </div>
                <div class="bd-swatches">
                  <?php foreach ($brandThemeList as $key => $theme): ?>
                  <label class="bd-swatch<?= $brandSettings['theme'] === $key ? ' is-on' : '' ?>">
                    <input type="radio" name="brand_theme" value="<?= htmlspecialchars($key) ?>" <?= $brandSettings['theme'] === $key ? 'checked' : '' ?> onchange="previewBrandColor('<?= htmlspecialchars($theme['color']) ?>', this)">
                    <span class="bd-chip" style="background:<?= htmlspecialchars($theme['color']) ?>"></span>
                    <span class="bd-swatch-name"><?= htmlspecialchars(str_replace(' (default)', '', $theme['label'])) ?></span>
                    <svg class="bd-tick" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                  </label>
                  <?php endforeach; ?>

                  <label class="bd-swatch bd-swatch-custom<?= $brandSettings['theme'] === 'custom' ? ' is-on' : '' ?>">
                    <input type="radio" name="brand_theme" value="custom" <?= $brandSettings['theme'] === 'custom' ? 'checked' : '' ?> onchange="chooseCustomBrandColor(document.getElementById('brand-custom-color').value)">
                    <span class="bd-chip" id="brand-custom-chip" style="background:<?= htmlspecialchars($brandSettings['color']) ?>"></span>
                    <span class="bd-swatch-name">Custom</span>
                    <svg class="bd-tick" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                  </label>
                </div>

                <div class="bd-custom">
                  <span class="bd-custom-label">Or pick your own</span>
                  <input type="color" id="brand-custom-color" name="brand_custom_color" value="<?= htmlspecialchars($brandSettings['color']) ?>" oninput="chooseCustomBrandColor(this.value)" aria-label="Pick a custom colour">
                  <input type="text" id="brand-custom-hex" class="bd-hex" value="<?= htmlspecialchars($brandSettings['color']) ?>" maxlength="7" spellcheck="false" oninput="chooseCustomBrandColor(this.value)" aria-label="Custom colour hex code">
                </div>
              </section>
            </div>

            <section class="bd-card" style="margin-top:1rem">
              <div class="bd-card-head">
                <h3>Preview</h3>
                <p>Nothing changes for anyone until you save.</p>
              </div>
              <div class="bd-preview">
                <div class="bd-preview-side" id="brand-preview-side">
                  <span class="bd-preview-brand">
                    <span class="bd-preview-logo"><img id="brand-preview-logo" src="<?= htmlspecialchars($brandLogoPreview) ?>" alt=""></span>
                    Documate
                  </span>
                  <span class="bd-preview-nav is-on">Dashboard</span>
                  <span class="bd-preview-nav">Document Requests</span>
                  <span class="bd-preview-nav">Reports</span>
                </div>
                <div class="bd-preview-main">
                  <span class="bd-preview-title">Good morning, Registrar</span>
                  <span class="bd-preview-row">
                    <span class="bd-preview-btn" id="brand-preview-btn">Primary button</span>
                    <span class="bd-preview-ghost" id="brand-preview-ghost">Secondary</span>
                  </span>
                  <span class="bd-preview-link" id="brand-preview-link">Links and highlights</span>
                </div>
              </div>
            </section>

            <div class="bd-actions">
              <button type="submit" class="btn-primary">Save branding</button>
              <span class="bd-note">Everyone using Documate sees these changes.</span>
            </div>
          </form>
        </div>
        <div id="section-doc-types" style="display:none;">
          <div class="mb-4 flex items-start justify-between gap-4">
            <div>
              <h2 class="font-semibold text-sm" style="color:var(--ink)">Document Types</h2>
              <p class="text-xs mt-1" style="color:#7A5C62">Manage document types shown on Request Document and Generate Form. Deactivated types can be restored anytime.</p>
            </div>
            <div class="mt-1">
              <button type="button" onclick="openDocModal()" class="btn-primary">Add Document Type</button>
            </div>
          </div>

          <div class="bg-white rounded-2xl border overflow-hidden" style="border-color:#E8D5B7">
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b text-left" style="border-color:#E8D5B7;color:#9B7A82">
                  <th class="px-4 py-3 font-medium">Name</th>
                  <th class="px-4 py-3 font-medium">Fee</th>
                  <th class="px-4 py-3 font-medium">Days</th>
                  <th class="px-4 py-3 font-medium">Request</th>
                  <th class="px-4 py-3 font-medium">Generate</th>
                  <th class="px-4 py-3 font-medium">Status</th>
                  <th class="px-4 py-3 font-medium text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y" style="border-color:#E8D5B7">
                <?php if (empty($docTypesAdmin)): ?>
                <tr><td colspan="7" class="px-4 py-10 text-center" style="color:#9B7A82">No document types yet.</td></tr>
                <?php else: foreach ($docTypesAdmin as $doc): ?>
                <tr class="<?= $doc['is_active'] ? '' : 'opacity-60' ?>">
                  <td class="px-4 py-3">
                    <p class="font-medium" style="color:var(--ink)"><?= htmlspecialchars($doc['name']) ?></p>
                    <p class="text-xs mt-0.5" style="color:#9B7A82"><?= htmlspecialchars($doc['desc']) ?></p>
                    <p class="text-xs font-mono mt-0.5" style="color:#B8956A">slug: <?= htmlspecialchars($doc['slug']) ?></p>
                  </td>
                  <td class="px-4 py-3 font-medium" style="color:var(--brand)"><?= htmlspecialchars(formatDocumentFee($doc['fee_amount'])) ?></td>
                  <td class="px-4 py-3" style="color:var(--ink)"><?= (int) $doc['processing_days'] ?></td>
                  <td class="px-4 py-3"><?= $doc['show_on_request'] ? '✓' : '—' ?></td>
                  <td class="px-4 py-3"><?= $doc['show_on_generate'] ? '✓' : '—' ?></td>
                  <td class="px-4 py-3">
                    <?php if ($doc['is_active']): ?>
                    <span class="px-2 py-0.5 rounded-full text-xs font-semibold" style="background:#D1FAE5;color:#065F46">Active</span>
                    <?php else: ?>
                    <span class="px-2 py-0.5 rounded-full text-xs font-semibold" style="background:#F3F4F6;color:#374151">Inactive</span>
                    <?php endif; ?>
                  </td>
                  <td class="px-4 py-3 text-right whitespace-nowrap">
                    <button type="button" class="text-xs font-semibold px-2 py-1 rounded-lg hover:bg-[#F5E6CC]" style="color:var(--brand)"
                      onclick='editDoc(<?= json_encode($doc, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>Edit</button>
                    <?php if ($doc['is_active']): ?>
                    <form method="POST" class="inline" onsubmit="return confirm('Deactivate this document type? Students will not see it until you reactivate.');" data-instant="1">
                      <input type="hidden" name="settings_action" value="toggle_doc_active">
                      <input type="hidden" name="doc_id" value="<?= (int) $doc['db_id'] ?>">
                      <input type="hidden" name="set_active" value="0">
                      <button type="submit" class="text-xs font-semibold px-2 py-1 rounded-lg text-red-600 hover:bg-red-50">Deactivate</button>
                    </form>
                    <?php else: ?>
                    <form method="POST" class="inline" data-instant="1">
                      <input type="hidden" name="settings_action" value="toggle_doc_active">
                      <input type="hidden" name="doc_id" value="<?= (int) $doc['db_id'] ?>">
                      <input type="hidden" name="set_active" value="1">
                      <button type="submit" class="text-xs font-semibold px-2 py-1 rounded-lg" style="color:#065F46">Reactivate</button>
                    </form>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

        <div id="section-help-topics" class="bg-white rounded-2xl border p-6" style="display:none;border-color:#E8D5B7">
          <div class="mb-5">
            <h2 class="font-semibold text-sm" style="color:var(--ink)">Help Guide Topics</h2>
            <p class="text-xs mt-1" style="color:#7A5C62">Add common questions and instructions shown in the Help modal for students.</p>
          </div>
          <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="settings_action" value="save_help_topic">
            <input type="text" name="help_title" required maxlength="255" class="form-input w-full" placeholder="Topic name">
            <input type="text" name="help_question" required maxlength="255" class="form-input w-full" placeholder="Guide question">
            <textarea name="help_answer" required maxlength="5000" rows="5" class="form-input w-full" placeholder="Answer or step-by-step instructions"></textarea>
            <div class="flex justify-end"><button type="submit" class="btn-primary">Publish Help Topic</button></div>
          </form>
          <div class="border-t mt-6 pt-5" style="border-color:#E8D5B7">
            <h3 class="text-sm font-semibold mb-3" style="color:var(--ink)">Published topics</h3>
            <?php if ($helpTopics): ?>
              <div class="space-y-2">
                <?php foreach ($helpTopics as $topic): ?>
                  <div class="flex items-start justify-between gap-3 rounded-xl border p-3" style="border-color:#E8D5B7;background:#FFF8F0">
                    <div><p class="text-sm font-semibold" style="color:var(--ink)"><?= htmlspecialchars($topic['title']) ?></p><p class="text-xs mt-1" style="color:#7A5C62"><?= htmlspecialchars($topic['question']) ?></p></div>
                    <form method="POST" data-instant="1"><input type="hidden" name="settings_action" value="remove_help_topic"><input type="hidden" name="help_topic_id" value="<?= (int) $topic['id'] ?>"><?= csrfField() ?><button type="submit" class="text-xs font-semibold px-2 py-1 rounded-lg" style="color:#9F1239">Unpublish</button></form>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php else: ?><p class="text-sm" style="color:#9B7A82">No guide topics have been published yet.</p><?php endif; ?>
          </div>
        </div>

        <div id="section-generate-form" class="mt-8 bg-white rounded-2xl border p-5" style="display:none;border-color:#E8D5B7">
          <div class="mb-4">
            <h2 class="font-semibold text-sm" style="color:var(--ink)">Generate Form Settings</h2>
            <p class="text-xs mt-1" style="color:#7A5C62">Control which document types appear on the Generate Request Form, the purpose dropdown, and active request types.</p>
          </div>

          <form method="POST" class="space-y-5">
            <input type="hidden" name="settings_action" value="save_generate_settings">

            <div>
              <label class="block text-sm font-medium mb-2" style="color:var(--ink)">Purpose options</label>
              <textarea name="generate_purposes" rows="5" class="form-input w-full" placeholder="Enter one purpose per line"><?= htmlspecialchars(implode("\n", $generatePurposes)) ?></textarea>
              <p class="text-xs mt-2" style="color:#9B7A82">These options appear in the Generate Request Form purpose field.</p>
            </div>

            <div class="grid sm:grid-cols-2 gap-4 rounded-2xl border p-4" style="border-color:#E8D5B7;background:#FFF8F0">
              <div><label class="block text-sm font-medium mb-2" style="color:var(--ink)">Certificate of Completion Tracks</label><textarea name="certificate_tracks" rows="5" class="form-input w-full" placeholder="Enter one track per line"><?= htmlspecialchars(implode("\n", $certificateOptions['tracks'])) ?></textarea><p class="text-xs mt-2" style="color:#9B7A82">These options appear in the student COG request form.</p></div>
              <div><label class="block text-sm font-medium mb-2" style="color:var(--ink)">Certificate of Completion Strands</label><textarea name="certificate_strands" rows="5" class="form-input w-full" placeholder="Enter one strand per line"><?= htmlspecialchars(implode("\n", $certificateOptions['strands'])) ?></textarea><p class="text-xs mt-2" style="color:#9B7A82">Enter one strand per line.</p></div>
            </div>

            <div class="rounded-2xl border p-4" style="border-color:#E8D5B7">
              <p class="font-medium text-sm mb-3" style="color:var(--ink)">Request Type options</p>
              <div class="grid sm:grid-cols-3 gap-3">
                <div class="flex items-center gap-2 p-3 rounded-lg border" style="border-color:#E8D5B7;">
                  <input type="hidden" name="request_types[urgent]" value="0">
                  <input type="checkbox" name="request_types[urgent]" value="1" <?= $generateRequestTypes['urgent'] ? 'checked' : '' ?> class="rounded">
                  <span class="text-sm" style="color:var(--ink)">Urgent</span>
                </div>
                <div class="flex items-center gap-2 p-3 rounded-lg border" style="border-color:#E8D5B7;">
                  <input type="hidden" name="request_types[first_request]" value="0">
                  <input type="checkbox" name="request_types[first_request]" value="1" <?= $generateRequestTypes['first_request'] ? 'checked' : '' ?> class="rounded">
                  <span class="text-sm" style="color:var(--ink)">1st Request</span>
                </div>
                <div class="flex items-center gap-2 p-3 rounded-lg border" style="border-color:#E8D5B7;">
                  <input type="hidden" name="request_types[entrust_bearer]" value="0">
                  <input type="checkbox" name="request_types[entrust_bearer]" value="1" <?= $generateRequestTypes['entrust_bearer'] ? 'checked' : '' ?> class="rounded">
                  <span class="text-sm" style="color:var(--ink)">Please entrust to the bearer</span>
                </div>
              </div>
              <p class="text-xs mt-2" style="color:#9B7A82">Enable which request type options students can choose on the Generate Request Form.</p>
            </div>

            <div class="overflow-x-auto rounded-2xl border" style="border-color:#E8D5B7">
              <table class="w-full text-sm">
                <thead>
                  <tr class="border-b text-left" style="border-color:#E8D5B7;color:#9B7A82">
                    <th class="px-4 py-3 font-medium">Document</th>
                    <th class="px-4 py-3 font-medium">Active</th>
                  </tr>
                </thead>
                <tbody class="divide-y" style="border-color:#E8D5B7">
                  <?php if (empty($generateDocTypes)): ?>
                  <tr><td colspan="2" class="px-4 py-8 text-center" style="color:#9B7A82">No document types available.</td></tr>
                  <?php else: foreach ($generateDocTypes as $doc): ?>
                  <tr>
                    <td class="px-4 py-3">
                      <p class="font-medium" style="color:var(--ink)"><?= htmlspecialchars($doc['name']) ?></p>
                      <p class="text-xs mt-0.5" style="color:#9B7A82">slug: <?= htmlspecialchars($doc['slug']) ?></p>
                    </td>
                    <td class="px-4 py-3">
                      <input type="hidden" name="gen_docs[<?= (int) $doc['db_id'] ?>][is_active]" value="0">
                      <label class="inline-flex items-center gap-2">
                        <input type="checkbox" name="gen_docs[<?= (int) $doc['db_id'] ?>][is_active]" value="1" <?= $doc['is_active'] ? 'checked' : '' ?> class="rounded">
                        <span class="text-sm" style="color:var(--ink)">Active</span>
                      </label>
                    </td>
                  </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>

            <div class="set-dirty" id="dirty-generate-form" hidden>
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12" y2="16"/></svg>
              <span class="set-dirty-note">Unsaved changes in this section.</span>
            </div>
            <div class="flex justify-end">
              <button type="submit" class="btn-primary">Save Generate Form Settings</button>
            </div>
          </form>
        </div>

        <!-- <div class="mt-4 rounded-2xl p-4 border" style="border-color:#E8D5B7;background:#FFF8F0">
          <p class="text-xs font-semibold mb-1" style="color:var(--ink)">Processing fee in requirements</p>
          <p class="text-xs leading-relaxed" style="color:#7A5C62">Use <code class="px-1 rounded" style="background:#F5E6CC">{fee}</code> in a requirement line (or include “Processing Fee” in the text). When you change the fee above, that line updates automatically for students.</p>
        </div> -->
      </div>
    </div>
  </div>
</div>

<div id="doc-modal" class="modal-overlay hidden">
  <div class="modal-box max-w-lg w-full max-h-[90vh] overflow-y-auto">
    <h3 class="font-bold text-base mb-4" style="color:var(--ink)" id="doc-modal-title">Add Document Type</h3>
    <form method="POST" id="doc-form" class="space-y-4">
      <input type="hidden" name="settings_action" value="save_doc_type">
      <input type="hidden" name="doc_id" id="f-doc-id" value="">
      <div class="grid sm:grid-cols-2 gap-4">
        <div class="sm:col-span-2">
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Display name *</label>
          <input type="text" name="name" id="f-name" required class="form-input w-full">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Slug *</label>
          <input type="text" name="slug" id="f-slug" required pattern="[a-z0-9_]+" class="form-input w-full" placeholder="e.g. tor">
          <p class="text-xs mt-1" style="color:#9B7A82">Lowercase letters, numbers, underscores</p>
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Sort order</label>
          <input type="number" name="sort_order" id="f-sort" value="0" class="form-input w-full">
        </div>
        <div class="sm:col-span-2">
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Description</label>
          <input type="text" name="description" id="f-desc" class="form-input w-full">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Fee (₱) *</label>
          <input type="number" name="fee" id="f-fee" step="0.01" min="0" required class="form-input w-full">
        </div>
        <div>
          <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Processing days *</label>
          <input type="number" name="processing_days" id="f-days" min="1" value="3" required class="form-input w-full">
        </div>
      </div>
      <div>
        <label class="block text-sm font-medium mb-1.5" style="color:var(--ink)">Requirements (one per line)</label>
        <textarea name="requirements" id="f-reqs" rows="6" class="form-input w-full" placeholder="Processing Fee – {fee} - Pay at the Accounting Office."></textarea>
      </div>
      <div class="flex flex-wrap gap-4 text-sm" style="color:var(--ink)">
        <label class="flex items-center gap-2"><input type="checkbox" name="show_on_request" id="f-req" value="1" checked class="rounded"> Show on Request Document</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="show_on_generate" id="f-gen" value="1" checked class="rounded"> Show on Generate Form</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="needs_external_form" id="f-ext" value="1" class="rounded"> Needs external school form (TOR/ESC message)</label>
      </div>
      <div class="flex gap-3 pt-2">
        <button type="button" onclick="closeModal('doc-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-primary flex-1 justify-center">Save</button>
      </div>
    </form>
  </div>
</div>
 
<script>
// One list drives the tabs, so a new section only needs its button and panel.
const SETTINGS_SECTIONS = ['login-landing', 'doc-types', 'help-topics', 'generate-form', 'branding'];

function activateSection(section) {
  SETTINGS_SECTIONS.forEach(name => {
    const tab = document.getElementById('tab-' + name);
    const panel = document.getElementById('section-' + name);
    if (!tab || !panel) return;
    tab.classList.toggle('is-on', name === section);
    panel.style.display = name === section ? '' : 'none';
  });

  // Keep the address bar on the open section, so a refresh, the back button or
  // a saved link all return here instead of the first section.
  const url = new URL(window.location.href);
  url.searchParams.set('section', section);
  history.replaceState(null, '', url);
}

// Saving returns with ?section=… so the page reopens where you were working.
document.addEventListener('DOMContentLoaded', () => {
  const wanted = new URLSearchParams(window.location.search).get('section');
  activateSection(SETTINGS_SECTIONS.includes(wanted) ? wanted : 'login-landing');
  watchForUnsavedChanges();
});

// ── Unsaved changes ──────────────────────────────────────────
// Each section is its own form, so an edit left behind in one section is easy
// to miss. A dot on the section and a bar under the form say so plainly.
function watchForUnsavedChanges() {
  SETTINGS_SECTIONS.forEach(name => {
    const panel = document.getElementById('section-' + name);
    if (!panel) return;

    panel.querySelectorAll('form').forEach(form => {
      // Forms that act immediately (a toggle, an unpublish) are not "edits".
      if (form.dataset.instant === '1') return;
      form.addEventListener('input', () => markSectionDirty(name, true));
      form.addEventListener('change', () => markSectionDirty(name, true));
      form.addEventListener('submit', () => markSectionDirty(name, false));
    });
  });

  window.addEventListener('beforeunload', event => {
    if (!document.querySelector('.set-tab-dot:not([hidden])')) return;
    event.preventDefault();
    event.returnValue = '';
  });
}

function markSectionDirty(section, dirty) {
  const dot = document.querySelector('.set-tab-dot[data-unsaved-for="' + section + '"]');
  const bar = document.getElementById('dirty-' + section);
  if (dot) dot.hidden = !dirty;
  if (bar) bar.hidden = !dirty;
}

// ── Branding preview (nothing is saved until "Save branding") ──
function shiftHex(hex, amount) {
  const value = (hex || '').replace('#', '');
  if (value.length !== 6) return hex;
  const channels = [0, 2, 4].map(start => parseInt(value.substr(start, 2), 16));
  return '#' + channels
    .map(c => Math.max(0, Math.min(255, Math.round(amount < 0 ? c * (1 + amount) : c + (255 - c) * amount))))
    .map(c => c.toString(16).padStart(2, '0'))
    .join('');
}

function isHexColour(value) {
  return /^#[0-9a-f]{6}$/i.test((value || '').trim());
}

function previewBrandColor(color, input) {
  if (!isHexColour(color)) return;
  document.querySelectorAll('.bd-swatch').forEach(swatch => swatch.classList.remove('is-on'));
  if (input) input.closest('.bd-swatch').classList.add('is-on');
  document.getElementById('brand-preview-side').style.background =
    'linear-gradient(180deg,' + shiftHex(color, -0.35) + ' 0%,' + shiftHex(color, -0.18) + ' 50%,' + color + ' 100%)';
  document.getElementById('brand-preview-btn').style.background = color;
  document.getElementById('brand-preview-ghost').style.color = color;
  document.getElementById('brand-preview-link').style.color = color;
}

function chooseCustomBrandColor(color) {
  if (!isHexColour(color)) return;
  const picker = document.getElementById('brand-custom-color');
  const hexField = document.getElementById('brand-custom-hex');
  const customRadio = document.querySelector('input[name="brand_theme"][value="custom"]');
  picker.value = color;
  if (hexField.value.toUpperCase() !== color.toUpperCase()) hexField.value = color.toUpperCase();
  document.getElementById('brand-custom-chip').style.background = color;
  customRadio.checked = true;
  previewBrandColor(color, customRadio);
}

function previewBrandLogo(event) {
  const file = event.target.files && event.target.files[0];
  if (!file) return;
  if (file.size > 2 * 1024 * 1024) {
    event.target.value = '';
    showToast('That logo is ' + (file.size / 1048576).toFixed(1) + ' MB. Please choose one under 2 MB.', 'error');
    return;
  }
  const url = URL.createObjectURL(file);
  document.getElementById('brand-logo-preview').src = url;
  document.getElementById('brand-preview-logo').src = url;
  document.getElementById('brand-logo-name').textContent = file.name;
  const removeBox = document.querySelector('input[name="remove_logo"]');
  if (removeBox) removeBox.checked = false;
}

// Ticking "use the default seal" shows the seal straight away.
function useDefaultLogo(checked) {
  const preview = document.getElementById('brand-logo-preview');
  const fallback = preview.dataset.default;
  if (!checked) return;
  document.getElementById('brand-logo-input').value = '';
  preview.src = fallback;
  document.getElementById('brand-preview-logo').src = fallback;
  document.getElementById('brand-logo-name').textContent = 'Default school seal';
}
function openDocModal() {
  activateSection('doc-types');
  document.getElementById('doc-modal-title').textContent = 'Add Document Type';
  document.getElementById('f-doc-id').value = '';
  document.getElementById('doc-form').reset();
  document.getElementById('f-req').checked = true;
  document.getElementById('f-gen').checked = true;
  document.getElementById('f-ext').checked = false;
  document.getElementById('f-reqs').value = 'Processing Fee – {fee} - Pay at the Accounting Office.';
  openModal('doc-modal');
}

function editDoc(doc) {
  activateSection('doc-types');
  document.getElementById('doc-modal-title').textContent = 'Edit Document Type';
  document.getElementById('f-doc-id').value = doc.db_id;
  document.getElementById('f-name').value = doc.name;
  document.getElementById('f-slug').value = doc.slug;
  document.getElementById('f-slug').readOnly = false;
  document.getElementById('f-desc').value = doc.desc || doc.description || '';
  document.getElementById('f-fee').value = doc.fee_amount;
  document.getElementById('f-days').value = doc.processing_days;
  document.getElementById('f-sort').value = doc.sort_order || 0;
  document.getElementById('f-req').checked = !!doc.show_on_request;
  document.getElementById('f-gen').checked = !!doc.show_on_generate;
  document.getElementById('f-ext').checked = !!doc.needs_external_form;
  const raw = (doc.requirements_raw || []).join('\n');
  document.getElementById('f-reqs').value = raw;
  openModal('doc-modal');
}

// The section to open is decided on DOMContentLoaded, from ?section=….
</script>
 
<?php include __DIR__ . '/layout_end.php'; ?>
