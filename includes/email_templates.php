<?php
// ============================================================
//  Documate — Email Templates
// ============================================================
//  Table-based, inline-styled HTML so the layout survives Gmail,
//  Outlook and mobile clients. Palette matches the app:
//  maroon #800020 / #5C0016, cream #FFF8F0, sand #E8D5B7.
//
//  Hierarchy on every message: one heading, one primary button,
//  then the code as a fallback, then the small print. The raw URL
//  lives in the footer so it never competes with the button.
// ============================================================

require_once __DIR__ . '/mailer.php';

const EMAIL_MAROON      = '#800020';
const EMAIL_MAROON_DARK = '#5C0016';
const EMAIL_CREAM       = '#FFF8F0';
const EMAIL_SAND        = '#E8D5B7';
const EMAIL_INK         = '#3D0010';
const EMAIL_MUTED       = '#7A5C62';
const EMAIL_FONT        = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

function mailEsc($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Wraps content in the Documate shell: maroon header, white card, footer.
 *
 * @param string $preheader Hidden summary line shown in the inbox preview.
 * @param string $footNote  Optional extra line above the copyright (the raw link).
 */
function renderEmailLayout(string $title, string $content, string $preheader = '', string $footNote = ''): string
{
    $year = date('Y');
    $font = EMAIL_FONT;

    return '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="x-apple-disable-message-reformatting" />
<title>' . mailEsc($title) . '</title>
</head>
<body style="margin:0;padding:0;background-color:' . EMAIL_CREAM . ';-webkit-font-smoothing:antialiased;">
<div style="display:none;font-size:1px;color:' . EMAIL_CREAM . ';line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">' . mailEsc($preheader) . '</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . EMAIL_CREAM . ';">
  <tr>
    <td align="center" style="padding:40px 16px;">

      <table role="presentation" width="520" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:520px;background-color:#FFFFFF;border:1px solid ' . EMAIL_SAND . ';border-radius:16px;overflow:hidden;font-family:' . $font . ';">

        <tr>
          <td bgcolor="' . EMAIL_MAROON . '" style="background-color:' . EMAIL_MAROON . ';background-image:linear-gradient(145deg,' . EMAIL_MAROON_DARK . ' 0%,' . EMAIL_MAROON . ' 60%,#9B1C36 100%);padding:26px 36px;">
            <div style="font-family:' . $font . ';font-size:23px;font-weight:700;letter-spacing:-.4px;color:' . EMAIL_CREAM . ';">Docu<span style="color:#F5C6A0;">mate</span></div>
            <div style="font-family:' . $font . ';font-size:11px;letter-spacing:.04em;color:#F0D9C4;margin-top:5px;">SOUTH CITY HOMES ACADEMY INC.</div>
          </td>
        </tr>

        <tr>
          <td style="padding:36px;font-family:' . $font . ';color:' . EMAIL_INK . ';font-size:15px;line-height:1.65;">
' . $content . '
          </td>
        </tr>

        <tr>
          <td style="background-color:#FBF2E4;border-top:1px solid ' . EMAIL_SAND . ';padding:22px 36px;font-family:' . $font . ';font-size:11px;line-height:1.7;color:' . EMAIL_MUTED . ';">
' . ($footNote !== '' ? $footNote . '
            <div style="height:12px;line-height:12px;">&nbsp;</div>' : '') . '
            <div>This is an automated message from Documate. Please do not reply.</div>
            <div style="margin-top:4px;">&copy; ' . $year . ' Documate &middot; South City Homes Academy Inc.</div>
          </td>
        </tr>

      </table>

    </td>
  </tr>
</table>
</body>
</html>';
}

/** Small caps label above the heading. */
function emailEyebrow(string $text): string
{
    return '<div style="font-family:' . EMAIL_FONT . ';font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#B9885F;margin-bottom:8px;">' . mailEsc($text) . '</div>';
}

function emailHeading(string $text): string
{
    return '<h1 style="margin:0 0 10px;font-family:' . EMAIL_FONT . ';font-size:24px;line-height:1.25;font-weight:700;color:' . EMAIL_INK . ';letter-spacing:-.02em;">' . mailEsc($text) . '</h1>';
}

function emailParagraph(string $html, string $margin = '0 0 8px'): string
{
    return '<p style="margin:' . $margin . ';font-family:' . EMAIL_FONT . ';font-size:15px;line-height:1.65;color:' . EMAIL_INK . ';">' . $html . '</p>';
}

/** Full-width maroon call-to-action. */
function emailButton(string $label, string $url): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0 0;">
  <tr>
    <td align="center" bgcolor="' . EMAIL_MAROON . '" style="background-color:' . EMAIL_MAROON . ';border-radius:10px;">
      <a href="' . mailEsc($url) . '" target="_blank" style="display:block;padding:15px 24px;font-family:' . EMAIL_FONT . ';font-size:15px;font-weight:600;line-height:1.2;color:' . EMAIL_CREAM . ';text-decoration:none;border-radius:10px;">' . $label . '</a>
    </td>
  </tr>
</table>';
}

/** Horizontal rule with a word in the middle. */
function emailDivider(string $word = 'or'): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0;">
  <tr>
    <td width="42%" style="border-bottom:1px solid ' . EMAIL_SAND . ';font-size:0;line-height:0;">&nbsp;</td>
    <td align="center" style="padding:0 10px;font-family:' . EMAIL_FONT . ';font-size:11px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#B9A08A;white-space:nowrap;">' . mailEsc($word) . '</td>
    <td width="42%" style="border-bottom:1px solid ' . EMAIL_SAND . ';font-size:0;line-height:0;">&nbsp;</td>
  </tr>
</table>';
}

/**
 * The one-time code as six separate cells. Letter-spacing on a single
 * string renders off-centre in most mail clients; discrete cells do not.
 */
function emailCodeBlock(string $code, string $caption): string
{
    $digits = str_split(str_pad(substr($code, 0, 6), 6, ' ', STR_PAD_RIGHT));

    $cells = '';
    foreach ($digits as $i => $digit) {
        if ($i > 0) {
            $cells .= '<td width="8" style="width:8px;font-size:0;line-height:0;">&nbsp;</td>';
        }
        $cells .= '<td width="46" align="center" bgcolor="' . EMAIL_CREAM . '" style="width:46px;height:56px;background-color:' . EMAIL_CREAM . ';border:1px solid ' . EMAIL_SAND . ';border-radius:9px;'
            . "font-family:'SFMono-Regular',Consolas,'Courier New',monospace;font-size:24px;font-weight:700;color:" . EMAIL_MAROON . ';">' . mailEsc(trim($digit)) . '</td>';
    }

    return '<div style="font-family:' . EMAIL_FONT . ';font-size:13px;color:' . EMAIL_MUTED . ';margin-bottom:12px;text-align:center;">' . mailEsc($caption) . '</div>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto;">
  <tr>' . $cells . '</tr>
</table>';
}

/** Muted expiry / reassurance line. */
function emailNote(string $html): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0 0;">
  <tr>
    <td style="border-top:1px solid ' . EMAIL_SAND . ';padding-top:18px;font-family:' . EMAIL_FONT . ';font-size:13px;line-height:1.6;color:' . EMAIL_MUTED . ';">' . $html . '</td>
  </tr>
</table>';
}

/** Footer fallback for clients that strip buttons. */
function emailRawLink(string $url): string
{
    return '<div>Button not working? Paste this into your browser:</div>
<div style="margin-top:3px;"><a href="' . mailEsc($url) . '" style="color:' . EMAIL_MAROON . ';word-break:break-all;">' . mailEsc($url) . '</a></div>';
}

// ── Account verification ───────────────────────────────────

function verificationEmailHtml(string $name, string $link, string $code, int $ttlSeconds): string
{
    $hours = max(1, (int) round($ttlSeconds / 3600));

    $content = emailEyebrow('Account verification')
        . emailHeading('Confirm your email address')
        . emailParagraph('Hi <strong>' . mailEsc($name) . '</strong>, welcome to Documate.', '0 0 14px')
        . emailParagraph('Your account is ready as soon as you confirm this address. Tap below and you will be signed in and taken straight to your dashboard.')
        . emailButton('Verify &amp; open my account', $link)
        . emailDivider('or enter this code')
        . emailCodeBlock($code, 'Type it on the verification page')
        . emailNote('This link and code expire in <strong>' . $hours . ' hour' . ($hours === 1 ? '' : 's') . '</strong>. If you did not create a Documate account, you can safely ignore this email.');

    return renderEmailLayout(
        'Verify your Documate account',
        $content,
        'Your Documate verification code is ' . $code,
        emailRawLink($link)
    );
}

function verificationEmailText(string $name, string $link, string $code, int $ttlSeconds): string
{
    $hours = max(1, (int) round($ttlSeconds / 3600));

    return "Hi {$name},\n\n"
        . "Welcome to Documate. Confirm your email address to finish setting up your account.\n\n"
        . "Verify and sign in:\n{$link}\n\n"
        . "Or enter this verification code on the verification page:\n\n"
        . "    {$code}\n\n"
        . "This link and code expire in {$hours} hour" . ($hours === 1 ? '' : 's') . ".\n"
        . "If you did not create a Documate account, you can safely ignore this email.\n\n"
        . "— Documate, South City Homes Academy Inc.";
}

// ── Password reset ─────────────────────────────────────────

function passwordResetEmailHtml(string $name, string $link, string $code, int $ttlSeconds): string
{
    $minutes = max(1, (int) round($ttlSeconds / 60));

    $content = emailEyebrow('Password reset')
        . emailHeading('Reset your password')
        . emailParagraph('Hi <strong>' . mailEsc($name) . '</strong>, we received a request to reset your Documate password.', '0 0 14px')
        . emailParagraph('Choose a new one below. Your current password keeps working until you do.')
        . emailButton('Choose a new password', $link)
        . emailDivider('or enter this code')
        . emailCodeBlock($code, 'Type it on the reset page')
        . emailNote('This link and code expire in <strong>' . $minutes . ' minutes</strong> and can be used once. If you did not request this, ignore the email — your account is still secure and nothing has changed.');

    return renderEmailLayout(
        'Reset your Documate password',
        $content,
        'Your Documate password reset code is ' . $code,
        emailRawLink($link)
    );
}

function passwordResetEmailText(string $name, string $link, string $code, int $ttlSeconds): string
{
    $minutes = max(1, (int) round($ttlSeconds / 60));

    return "Hi {$name},\n\n"
        . "We received a request to reset your Documate password.\n\n"
        . "Choose a new password:\n{$link}\n\n"
        . "Or enter this reset code on the reset page:\n\n"
        . "    {$code}\n\n"
        . "This link and code expire in {$minutes} minutes and can be used once.\n"
        . "If you did not request this, ignore the email — your account is still secure.\n\n"
        . "— Documate, South City Homes Academy Inc.";
}

// ── Confirmations ──────────────────────────────────────────

function welcomeEmailHtml(string $name, string $dashboardUrl): string
{
    $features = [
        'Request official documents anytime',
        'Track every request in real time',
        'Get notified the moment a document is ready',
    ];

    $rows = '';
    foreach ($features as $i => $feature) {
        $border = $i < count($features) - 1 ? 'border-bottom:1px solid ' . EMAIL_SAND . ';' : '';
        $rows .= '<tr><td width="22" valign="top" style="' . $border . 'padding:11px 0;font-family:' . EMAIL_FONT . ';font-size:14px;color:' . EMAIL_MAROON . ';">&#10003;</td>'
            . '<td style="' . $border . 'padding:11px 0;font-family:' . EMAIL_FONT . ';font-size:14px;color:' . EMAIL_INK . ';">' . mailEsc($feature) . '</td></tr>';
    }

    $content = emailEyebrow('You are all set')
        . emailHeading('Your account is verified')
        . emailParagraph('Hi <strong>' . mailEsc($name) . '</strong>, your email address is confirmed and your Documate account is active.', '0 0 18px')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>'
        . emailButton('Go to my dashboard', $dashboardUrl);

    return renderEmailLayout('Welcome to Documate', $content, 'Your Documate account is verified.');
}

function passwordChangedEmailHtml(string $name, string $loginUrl): string
{
    $content = emailEyebrow('Security notice')
        . emailHeading('Your password was changed')
        . emailParagraph('Hi <strong>' . mailEsc($name) . '</strong>,', '0 0 14px')
        . emailParagraph('Your Documate password was changed on <strong>' . mailEsc(date('F j, Y \a\t g:i A')) . '</strong>. For safety you have been signed out on every device and will need to sign in again.')
        . emailButton('Sign in to Documate', $loginUrl)
        . emailNote('If this was <strong>not</strong> you, contact the Registrar\'s Office straight away so your account can be secured.');

    return renderEmailLayout('Your Documate password was changed', $content, 'Your Documate password was changed.');
}
