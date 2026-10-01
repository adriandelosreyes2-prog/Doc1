# Email Setup — Verification & Password Reset

Documate sends two transactional emails: **account verification** at sign-up and
**password reset** from the "Forgot password?" link. Both carry a one-click link
*and* a 6-digit code, so a student can use whichever is easier.

---

## 1. Point it at a mailbox

Everything lives in [`includes/mail_config.php`](../includes/mail_config.php).

PHP's built-in `mail()` does not work on XAMPP, so Documate talks SMTP directly —
no Composer package needed, just the `openssl` extension (already on in XAMPP).

### Gmail (recommended for a school account)

1. Turn on **2-Step Verification** on the Google account.
2. Create an **App Password** at <https://myaccount.google.com/apppasswords>.
   Google shows a 16-character password — your normal Gmail password will **not** work.
3. Fill the values into `includes/mail_config.php` — **never into this file**,
   which is documentation and gets committed:

```php
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_ENCRYPTION', 'tls');
define('MAIL_USERNAME', 'registrar@yourschool.edu.ph');
define('MAIL_PASSWORD', 'abcdefghijklmnop');   // the 16-char app password
define('MAIL_FROM_ADDRESS', 'registrar@yourschool.edu.ph');
```

### Other providers

| Provider            | Host                    | Port | Encryption |
| ------------------- | ----------------------- | ---- | ---------- |
| Gmail               | `smtp.gmail.com`        | 587  | `tls`      |
| Gmail (SSL)         | `smtp.gmail.com`        | 465  | `ssl`      |
| Outlook / Office365 | `smtp.office365.com`    | 587  | `tls`      |
| Mailtrap (testing)  | `sandbox.smtp.mailtrap.io` | 2525 | `tls`   |

### Links inside the emails

`MAIL_APP_URL` is blank by default, so links are built from the current request —
correct for `http://localhost/Doc1`. When you deploy to a real domain, set it:

```php
define('MAIL_APP_URL', 'https://documate.yourschool.edu.ph');
```

---

## 2. Test it

Open <http://localhost/Doc1/tools/test_email.php>. The page shows the active
settings, sends a test message to any address, and previews all four templates.

From a terminal:

```
php tools/test_email.php you@example.com
```

While `MAIL_LOG_TO_FILE` is `true`, every outgoing message is also written to
`storage/logs/mail.log` — so you can copy the verification link out of the log
and finish testing the flow even with no SMTP server configured. Turn it off
in production.

---

## 3. What the students see

**Sign-up** → account is created with `email_verified_at = NULL` and the student
lands on `verify.php`. They either:

- tap **Verify & open my account** in the email — they are signed in and dropped
  straight on their dashboard; or
- type the 6-digit code on `verify.php`.

Until then, signing in bounces them back to `verify.php` with a **Resend email**
button. Resends are throttled by `EMAIL_RESEND_COOLDOWN` (60s).

**Forgot password** → `index.php` always answers "if an account exists, a link
has been sent" (so the form cannot be used to discover who has an account) and
redirects to `reset_password.php`. The link or code unlocks the "choose a new
password" step. Saving bumps `security_version`, which signs the account out
everywhere else, and sends a "your password was changed" notice.

---

## 4. Database

Applied automatically on first page load, or run
[`database/migrations/002_email_verification.sql`](../database/migrations/002_email_verification.sql)
by hand.

- `users.email_verified_at DATETIME NULL` — `NULL` blocks sign-in. Accounts that
  existed before this feature are back-filled as verified, and accounts created
  by an admin or accountant are marked verified on the spot.
- `email_tokens` — one row per issued link+code pair. Both are stored as SHA-256
  hashes, never in plain text. Issuing a new one retires the previous one, six
  wrong code guesses burn the row, and redeeming either route kills both.

Lifetimes are in `mail_config.php`: `EMAIL_VERIFY_TTL` (24h) and
`PASSWORD_RESET_TTL` (1h).

---

## 5. Security note

`includes/mail_config.php` holds a live mailbox password. Keep it out of any
public repository — add this to `.gitignore` before committing:

```
includes/mail_config.php
storage/logs/
```
