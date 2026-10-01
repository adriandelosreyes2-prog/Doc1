<?php
// ============================================================
//  Documate — Outgoing Mail (SMTP) Configuration
// ============================================================
//  Edit the values below to match the mailbox that should send
//  Documate's verification and password-reset emails.
//
//  Gmail: turn on 2-Step Verification, then create an App Password
//  (https://myaccount.google.com/apppasswords) and paste the
//  16-character password into MAIL_PASSWORD. Your normal Gmail
//  password will NOT work.
// ============================================================

// Master switch. Set to false to stop sending mail entirely.
define('MAIL_ENABLED', true);

// SMTP server
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_ENCRYPTION', 'tls');   // 'tls' (port 587), 'ssl' (port 465), or '' for none
define('MAIL_TIMEOUT', 20);         // seconds

// SMTP credentials. Leave MAIL_USERNAME blank for an unauthenticated relay.
define('MAIL_USERNAME', 'your.school.account@gmail.com');
define('MAIL_PASSWORD', 'your-16-char-app-password');

// Envelope / display sender
define('MAIL_FROM_ADDRESS', 'your.school.account@gmail.com');
define('MAIL_FROM_NAME', 'Documate — South City Homes Academy');
define('MAIL_REPLY_TO', '');        // blank = same as MAIL_FROM_ADDRESS

// Public base URL used to build links inside emails. Leave blank to
// auto-detect from the current request (fine for XAMPP/localhost).
define('MAIL_APP_URL', '');

// When true, every outgoing message is also written to
// storage/logs/mail.log so you can read the links without a live SMTP
// server. Handy while developing; turn off in production.
define('MAIL_LOG_TO_FILE', true);

// Link / code lifetimes (seconds)
define('EMAIL_VERIFY_TTL', 86400);      // 24 hours
define('PASSWORD_RESET_TTL', 3600);     // 1 hour
define('EMAIL_RESEND_COOLDOWN', 60);    // throttle between resends
