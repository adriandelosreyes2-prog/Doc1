<?php
// ============================================================
//  Documate — Shared shell for the standalone auth screens
//  (email verification, password reset)
// ============================================================
//  Mirrors the split layout used by index.php, but the right-hand
//  side is a proper card: these screens carry far less content than
//  the login form and look adrift without one.
// ============================================================

/**
 * @param string          $pageTitle Browser tab title.
 * @param callable():void $body      Echoes the contents of the card.
 * @param array{type:string, text:string}|null $toast Flash message. Handed to
 *        main.js, which pops the app's floating toast — the same treatment
 *        index.php uses. Nothing is rendered inside the card.
 * @param array{heading:string, description:string, features:array<int,string>}|null $landing
 *        Left-panel copy. Defaults to the account-security message; index.php
 *        passes the editable content from system settings instead.
 * @param bool $wideCard Start on the wider card (the register form's 2-column grid).
 */
function renderAuthPage(string $pageTitle, callable $body, ?array $toast = null, ?array $landing = null, bool $wideCard = false): void
{
    $base = defined('APP_BASE') ? APP_BASE : '';

    // School logo and theme, chosen in System Settings.
    try { $brand = getBrandSettings(getDBConnection()); } catch (Throwable $e) { $brand = ['theme' => 'maroon', 'color' => BRAND_DEFAULT_COLOR, 'logo' => '', 'palette' => brandPalette(BRAND_DEFAULT_COLOR)]; }
    $brandLogo = brandLogoUrl($brand);

    $landing = $landing ?? [
        'heading' => 'Keeping your account yours',
        'description' => 'We confirm your email address so only you can request documents and receive your school records.',
        'features' => [
            'One-tap confirmation straight from your inbox',
            'Single-use codes that expire on their own',
            'Signed out everywhere when your password changes',
        ],
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<link rel="icon" type="image/png" href="<?= htmlspecialchars($brandLogo) ?>">
<meta name="csrf-token" content="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
<script src="https://cdn.tailwindcss.com"></script>
<link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<?= brandStyleTag($brand) ?>
<style>
  .auth-panel { flex:1; display:flex; justify-content:center; padding:3rem 1.5rem; }

  /* The card index.php only ever gets on mobile — these screens need it everywhere.
     margin:auto rather than align-items:center — auto margins centre the card when
     there is room and collapse to 0 when it is taller than the viewport, so the
     long register form top-aligns and scrolls instead of having its top clipped. */
  .auth-card {
    width:100%; max-width:27rem; margin:auto;
    background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1.25rem;
    padding:2.25rem; box-shadow:0 12px 32px rgba(61,0,16,.07);
  }
  /* The register form's two-column grid needs more room than a single column. */
  .auth-card.is-wide { max-width:33rem; }

  .auth-eyebrow { font-size:.7rem; font-weight:700; letter-spacing:.09em; text-transform:uppercase; color:#B9885F; }
  .auth-title { font-size:1.5rem; font-weight:700; color:var(--ink); margin:.4rem 0 .4rem; letter-spacing:-.01em; }
  .auth-sub { font-size:.875rem; line-height:1.6; color:#7A5C62; margin-bottom:1.5rem; }
  .auth-sub strong { color:var(--ink); font-weight:600; }

  /* Progress through the two reset stages */
  .auth-steps { display:flex; align-items:center; gap:.6rem; margin-bottom:1.5rem; }
  .auth-step { display:inline-flex; align-items:center; gap:.45rem; font-size:.75rem; font-weight:600; color:#C0A891; white-space:nowrap; }
  .auth-step-num {
    width:1.5rem; height:1.5rem; border-radius:50%; flex-shrink:0;
    display:inline-flex; align-items:center; justify-content:center;
    font-size:.7rem; background:#FFFFFF; border:1px solid #E8D5B7;
  }
  .auth-step.is-active { color:var(--brand); }
  .auth-step.is-active .auth-step-num { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .auth-step.is-done { color:#8A6B55; }
  .auth-step.is-done .auth-step-num { background:#F5E6CC; border-color:#E8D5B7; color:var(--brand); }
  .auth-step-rule { flex:1; height:1px; background:#E8D5B7; }

  /* One-time code: six discrete boxes read far better than one spaced field */
  .otp-grid { display:grid; grid-template-columns:repeat(6,1fr); gap:.5rem; }
  .otp-box {
    width:100%; height:3.4rem; padding:0; text-align:center;
    font-family:'SFMono-Regular',Consolas,'Courier New',monospace;
    font-size:1.35rem; font-weight:700; color:var(--ink);
    background:#FFFAF5; border:1px solid #E8D5B7; border-radius:.7rem;
    transition:border-color .12s, box-shadow .12s, background .12s;
    -moz-appearance:textfield;
  }
  .otp-box::-webkit-outer-spin-button, .otp-box::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }
  .otp-box:focus { outline:none; border-color:var(--brand); background:#FFFFFF; box-shadow:0 0 0 3px rgba(128,0,32,.13); }
  .otp-box.is-filled { background:#FFFFFF; border-color:#C4A882; }
  .otp-grid.is-wrong .otp-box { border-color:#E0A0A8; animation:otp-shake .3s ease; }
  @keyframes otp-shake { 25%{transform:translateX(-3px)} 75%{transform:translateX(3px)} }

  /* Live password requirements beat a single grey hint line */
  .pw-rules { display:grid; gap:.3rem; margin-top:.65rem; }
  .pw-rule { display:flex; align-items:center; gap:.45rem; font-size:.75rem; color:#9B7A82; transition:color .12s; }
  .pw-rule svg { flex-shrink:0; }
  .pw-rule .tick { opacity:.35; }
  .pw-rule.is-met { color:#0F7A54; }
  .pw-rule.is-met .tick { opacity:1; }

  /* Register: two columns of short fields, full-width rows for the long ones */
  .reg-grid { display:grid; grid-template-columns:1fr 1fr; gap:.9rem 1rem; }
  .reg-grid .col-full { grid-column:1 / -1; }

  /* Back-to-login chevron above a heading */
  .auth-back { display:inline-flex; align-items:center; gap:.4rem; font-size:.8125rem; font-weight:500; color:var(--brand); margin-bottom:1.25rem; }
  .auth-back:hover { opacity:.7; }

  .auth-divider { display:flex; align-items:center; gap:.75rem; margin:1.5rem 0; color:#B9A08A; font-size:.7rem; font-weight:600; letter-spacing:.06em; text-transform:uppercase; }
  .auth-divider::before, .auth-divider::after { content:''; flex:1; height:1px; background:#EFE0C9; }

  .auth-foot { margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid #F0E2CB; font-size:.8125rem; color:#7A5C62; text-align:center; }
  .auth-link { font-weight:600; color:var(--brand); }
  .auth-link:hover { text-decoration:underline; }
  .auth-link[disabled] { color:#B9A08A; cursor:default; text-decoration:none; }

  @media (max-width:639px) {
    .auth-panel { padding:1.5rem 1rem; }
    .auth-card { padding:1.5rem; border-radius:1rem; }
    .auth-title { font-size:1.35rem; }
    .otp-box { height:3rem; font-size:1.15rem; border-radius:.6rem; }
    .otp-grid { gap:.375rem; }
    .reg-grid { grid-template-columns:1fr; gap:.85rem; }
  }
</style>
</head>
<body class="min-h-screen flex" style="background:#FFF8F0">

<?php if ($toast && trim($toast['text']) !== ''): ?>
<div id="toast-message-data" data-type="<?= htmlspecialchars($toast['type'], ENT_QUOTES, 'UTF-8') ?>" style="display:none"><?= htmlspecialchars($toast['text'], ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<!-- Left panel -->
<div class="hidden lg:flex flex-col justify-between w-5/12 p-12 relative overflow-hidden"
     style="background:linear-gradient(145deg,var(--brand-dark) 0%,var(--brand) 60%,var(--brand-accent) 100%)">
  <div class="absolute top-0 right-0 w-64 h-64 rounded-full opacity-10" style="background:#FFF8F0;transform:translate(30%,-30%)"></div>
  <div class="absolute bottom-0 left-0 w-80 h-80 rounded-full opacity-10" style="background:#FFF8F0;transform:translate(-30%,30%)"></div>

  <div class="relative z-10">
    <div class="flex items-center gap-3">
      <span class="brand-logo brand-logo-lg">
        <img src="<?= htmlspecialchars($brandLogo) ?>" alt="South City Homes Academy Inc.">
      </span>
      <div>
        <span class="block text-3xl font-bold tracking-tight" style="color:#FFF8F0">Docu<span style="color:#F5C6A0">mate</span></span>
        <p class="text-sm mt-1 opacity-70" style="color:#FFF8F0">Document Management System</p>
      </div>
    </div>
  </div>

  <div class="relative z-10 space-y-6">
    <div>
      <h2 class="text-3xl font-bold mb-3" style="color:#FFF8F0"><?= htmlspecialchars($landing['heading']) ?></h2>
      <p class="text-base opacity-80 leading-relaxed" style="color:#FFF8F0"><?= htmlspecialchars($landing['description']) ?></p>
    </div>
    <div class="space-y-3">
      <?php foreach ($landing['features'] as $item): ?>
      <div class="flex items-center gap-3">
        <div class="w-5 h-5 rounded-full flex items-center justify-center flex-shrink-0" style="background:#F5C6A0">
          <span class="text-xs font-bold" style="color:var(--brand-dark)">✓</span>
        </div>
        <span class="text-sm opacity-90" style="color:#FFF8F0"><?= htmlspecialchars($item) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="relative z-10">
    <p class="text-xs opacity-50" style="color:#FFF8F0">© <?= date('Y') ?> Documate | South City Homes Academy Inc.</p>
  </div>
</div>

<!-- Right panel -->
<div class="auth-panel">
  <div class="auth-card<?= $wideCard ? ' is-wide' : '' ?>" id="auth-card">
    <div class="flex items-center gap-2 mb-6 lg:hidden">
      <span class="brand-logo brand-logo-md">
        <img src="<?= htmlspecialchars($brandLogo) ?>" alt="South City Homes Academy Inc.">
      </span>
      <span class="text-2xl font-bold" style="color:var(--brand)">Docu<span style="color:var(--brand-accent)">mate</span></span>
    </div>

    <?php $body(); ?>
  </div>
</div>

<script src="<?= $base ?>/assets/js/main.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/main.js') ?>"></script>
</body>
</html>
    <?php
}

/**
 * Two-step progress rail.
 *
 * @param array<int, string> $labels
 * @param int                $current Zero-based index of the active step.
 */
function authSteps(array $labels, int $current): string
{
    $html = '<div class="auth-steps">';
    foreach ($labels as $i => $label) {
        if ($i > 0) {
            $html .= '<span class="auth-step-rule"></span>';
        }
        $state = $i < $current ? ' is-done' : ($i === $current ? ' is-active' : '');
        $mark  = $i < $current ? '&#10003;' : (string) ($i + 1);
        $html .= '<span class="auth-step' . $state . '"><span class="auth-step-num">' . $mark . '</span>'
              . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    return $html . '</div>';
}

/**
 * Six single-character boxes that post as one `code` value.
 * Without JavaScript the boxes still submit as code_digit[] and the
 * server joins them, so the form degrades cleanly.
 */
function renderOtpInput(): string
{
    $boxes = '';
    for ($i = 0; $i < 6; $i++) {
        $boxes .= '<input type="text" class="otp-box" name="code_digit[]" inputmode="numeric" pattern="[0-9]*" maxlength="1"'
               . ' aria-label="Digit ' . ($i + 1) . '" autocomplete="' . ($i === 0 ? 'one-time-code' : 'off') . '"'
               . ($i === 0 ? ' autofocus' : '') . '>';
    }

    return '<input type="hidden" name="code" id="otp-value">'
        . '<div class="otp-grid" id="otp-grid">' . $boxes . '</div>';
}

/** Behaviour for renderOtpInput(): auto-advance, backspace, paste, auto-submit. */
function otpInputScript(): string
{
    return <<<'JS'
<script>
(function () {
  var grid = document.getElementById('otp-grid');
  if (!grid) return;
  var boxes = Array.prototype.slice.call(grid.querySelectorAll('.otp-box'));
  var value = document.getElementById('otp-value');
  var form = grid.closest('form');

  function sync() {
    var code = boxes.map(function (b) { return b.value; }).join('');
    value.value = code;
    boxes.forEach(function (b) { b.classList.toggle('is-filled', b.value !== ''); });
    return code;
  }

  function fill(digits) {
    boxes.forEach(function (b, i) { b.value = digits[i] || ''; });
    var next = Math.min(digits.length, boxes.length - 1);
    boxes[next].focus();
    if (sync().length === 6) form.requestSubmit();
  }

  boxes.forEach(function (box, i) {
    box.addEventListener('input', function () {
      var digits = this.value.replace(/\D/g, '');
      if (digits.length > 1) { fill(digits.slice(0, 6).split('')); return; }
      this.value = digits;
      if (digits && i < boxes.length - 1) boxes[i + 1].focus();
      if (sync().length === 6) form.requestSubmit();
    });

    box.addEventListener('keydown', function (event) {
      if (event.key === 'Backspace' && this.value === '' && i > 0) {
        event.preventDefault();
        boxes[i - 1].value = '';
        boxes[i - 1].focus();
        sync();
      }
      if (event.key === 'ArrowLeft' && i > 0) { event.preventDefault(); boxes[i - 1].focus(); }
      if (event.key === 'ArrowRight' && i < boxes.length - 1) { event.preventDefault(); boxes[i + 1].focus(); }
    });

    box.addEventListener('paste', function (event) {
      var text = (event.clipboardData || window.clipboardData).getData('text') || '';
      var digits = text.replace(/\D/g, '').slice(0, 6);
      if (!digits) return;
      event.preventDefault();
      fill(digits.split(''));
    });

    box.addEventListener('focus', function () { this.select(); });
  });

  if (grid.classList.contains('is-wrong')) {
    setTimeout(function () { grid.classList.remove('is-wrong'); boxes[0].focus(); }, 350);
  }
})();
</script>
JS;
}

/** Live checklist under the new-password field. */
function passwordRulesScript(string $inputId): string
{
    return <<<JS
<script>
(function () {
  var input = document.getElementById('{$inputId}');
  if (!input) return;
  var rules = {
    len: function (v) { return v.length >= 6; },
    cap: function (v) { return /[A-Z]/.test(v); },
    num: function (v) { return /[0-9]/.test(v); }
  };
  input.addEventListener('input', function () {
    Object.keys(rules).forEach(function (key) {
      var el = document.querySelector('[data-rule="' + key + '"]');
      if (el) el.classList.toggle('is-met', rules[key](input.value));
    });
  });
})();
</script>
JS;
}

/**
 * The small maroon glyph that sits inside a .form-input.pl-9 field.
 * Pair with a `relative` wrapper.
 */
function authFieldIcon(string $shape): string
{
    $paths = [
        'mail'     => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>',
        'lock'     => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'user'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'id'       => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 9h4M7 13h10M7 17h6"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
    ];
    $path = $paths[$shape] ?? $paths['mail'];

    return '<svg class="absolute left-3 top-1/2 -translate-y-1/2" width="16" height="16" viewBox="0 0 24 24" fill="none"'
        . ' stroke="var(--brand-accent)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
}

/** Eye toggle that flips an adjacent password field to plain text. */
function authPasswordToggle(string $inputId): string
{
    return '<button type="button" class="absolute right-3 top-1/2 -translate-y-1/2" aria-label="Show password"'
        . ' onclick="var i=document.getElementById(\'' . $inputId . '\');i.type=i.type===\'password\'?\'text\':\'password\'">'
        . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--brand-accent)" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>'
        . '</button>';
}

/** A rule row for the password checklist. */
function passwordRule(string $key, string $label): string
{
    return '<div class="pw-rule" data-rule="' . $key . '">'
        . '<svg class="tick" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</div>';
}
