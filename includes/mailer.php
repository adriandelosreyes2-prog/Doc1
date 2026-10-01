<?php
// ============================================================
//  Documate — SMTP Mailer
// ============================================================
//  A small, dependency-free SMTP client plus the branded HTML
//  templates used for account verification and password resets.
//  Settings live in includes/mail_config.php.
// ============================================================

require_once __DIR__ . '/mail_config.php';

/**
 * Absolute base URL for links placed inside emails, e.g. http://localhost/Doc1
 */
function appUrl(string $path = ''): string
{
    $base = trim((string) MAIL_APP_URL);

    if ($base === '') {
        $https  = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        $scheme = $https ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $base   = $scheme . '://' . $host . (defined('APP_BASE') ? APP_BASE : '');
    }

    $base = rtrim($base, '/');
    if ($path === '') {
        return $base;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * Send one message.
 *
 * @return array{ok:bool, error:string}
 */
function sendAppEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody = ''): array
{
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Invalid recipient address.'];
    }

    if ($textBody === '') {
        $textBody = htmlToPlainText($htmlBody);
    }

    if (MAIL_LOG_TO_FILE) {
        logOutgoingEmail($toEmail, $subject, $textBody);
    }

    if (!MAIL_ENABLED) {
        return ['ok' => false, 'error' => 'Email sending is disabled in mail_config.php.'];
    }

    try {
        $smtp = new DocumateSmtp();
        $smtp->send($toEmail, $toName, $subject, $htmlBody, $textBody);
        return ['ok' => true, 'error' => ''];
    } catch (Exception $e) {
        error_log('Documate mail error: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Append a readable copy of the message to storage/logs/mail.log. */
function logOutgoingEmail(string $toEmail, string $subject, string $textBody): void
{
    try {
        $dir = dirname(__DIR__) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $entry = str_repeat('=', 70) . "\n"
            . '[' . date('Y-m-d H:i:s') . '] To: ' . $toEmail . "\n"
            . 'Subject: ' . $subject . "\n"
            . str_repeat('-', 70) . "\n"
            . $textBody . "\n\n";
        @file_put_contents($dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX);
    } catch (Exception $e) {
        // Logging must never block the actual send.
    }
}

function htmlToPlainText(string $html): string
{
    $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    // Not </td> — the code block puts each digit in its own cell.
    $text = preg_replace('/<\/(p|div|tr|h1|h2|h3)>/i', "\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/\n[ \t]*\n[ \t]*\n+/', "\n\n", $text);
    return trim($text);
}

// ── Minimal SMTP client ────────────────────────────────────

class DocumateSmtp
{
    /** @var resource|null */
    private $socket = null;

    public function send(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody): void
    {
        $encryption = strtolower((string) MAIL_ENCRYPTION);
        $host       = (string) MAIL_HOST;
        $remote     = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . (int) MAIL_PORT;

        $context = stream_context_create([
            'ssl' => ['SNI_enabled' => true, 'peer_name' => $host],
        ]);

        $errNo  = 0;
        $errStr = '';
        $this->socket = @stream_socket_client($remote, $errNo, $errStr, (int) MAIL_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if (!$this->socket) {
            throw new RuntimeException('Could not connect to ' . $remote . ': ' . ($errStr ?: 'connection refused'));
        }
        stream_set_timeout($this->socket, (int) MAIL_TIMEOUT);

        try {
            $this->expect([220]);
            $this->command('EHLO ' . $this->heloName(), [250]);

            if ($encryption === 'tls') {
                $this->command('STARTTLS', [220]);
                $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (!@stream_socket_enable_crypto($this->socket, true, $crypto)) {
                    throw new RuntimeException('STARTTLS handshake failed.');
                }
                $this->command('EHLO ' . $this->heloName(), [250]);
            }

            if (MAIL_USERNAME !== '') {
                $this->authenticate();
            }

            $this->command('MAIL FROM:<' . MAIL_FROM_ADDRESS . '>', [250]);
            $this->command('RCPT TO:<' . $toEmail . '>', [250, 251]);
            $this->command('DATA', [354]);
            $this->write($this->buildMessage($toEmail, $toName, $subject, $htmlBody, $textBody) . "\r\n.");
            $this->expect([250]);
            $this->command('QUIT', [221], true);
        } finally {
            if (is_resource($this->socket)) {
                @fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    private function heloName(): string
    {
        $host = (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');
        return preg_match('/^[A-Za-z0-9.\-]+$/', $host) ? $host : 'localhost';
    }

    private function authenticate(): void
    {
        // Gmail shows app passwords in 4-character groups; the spaces are display only.
        $username = trim((string) MAIL_USERNAME);
        $password = str_replace(' ', '', (string) MAIL_PASSWORD);

        $response = $this->command('AUTH LOGIN', [334], true);

        if (str_starts_with($response, '503')) {
            return; // Already authenticated on this connection.
        }

        if (!str_starts_with($response, '334')) {
            // Fall back to AUTH PLAIN for servers that do not offer LOGIN.
            $plain = base64_encode("\0" . $username . "\0" . $password);
            $this->command('AUTH PLAIN ' . $plain, [235]);
            return;
        }

        $this->command(base64_encode($username), [334]);
        $this->command(base64_encode($password), [235]);
    }

    private function buildMessage(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody): string
    {
        $boundary = 'documate_' . bin2hex(random_bytes(12));
        $replyTo  = MAIL_REPLY_TO !== '' ? MAIL_REPLY_TO : MAIL_FROM_ADDRESS;

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $this->encodeAddress((string) MAIL_FROM_NAME, (string) MAIL_FROM_ADDRESS),
            'To: ' . $this->encodeAddress($toName, $toEmail),
            'Reply-To: <' . $replyTo . '>',
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $this->heloName() . '>',
            'Subject: ' . $this->encodeHeader($subject),
            'MIME-Version: 1.0',
            'X-Mailer: Documate',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($textBody)) . "\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . '--' . $boundary . '--';

        $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $message = preg_replace("/\r\n|\r|\n/", "\r\n", $message);

        // Dot-stuffing: a lone "." on its own line would end the DATA block.
        return preg_replace('/^\./m', '..', $message);
    }

    private function encodeAddress(string $name, string $email): string
    {
        $name = trim($name);
        return $name === '' ? '<' . $email . '>' : $this->encodeHeader($name) . ' <' . $email . '>';
    }

    private function encodeHeader(string $value): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value) === 1) {
            if (strpbrk($value, ',;:<>"') !== false) {
                return '"' . str_replace('"', '', $value) . '"';
            }
            return $value;
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /** @param int[] $expected */
    private function command(string $line, array $expected, bool $lenient = false): string
    {
        $this->write($line);
        return $this->expect($expected, $lenient);
    }

    private function write(string $line): void
    {
        if (@fwrite($this->socket, $line . "\r\n") === false) {
            throw new RuntimeException('Lost connection to the SMTP server.');
        }
    }

    /** @param int[] $expected */
    private function expect(array $expected, bool $lenient = false): string
    {
        $response = '';
        while (($line = fgets($this->socket, 515)) !== false) {
            $response .= $line;
            // Multi-line replies keep a hyphen in the 4th column.
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        if ($response === '') {
            throw new RuntimeException('No response from the SMTP server (timed out).');
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true) && !$lenient) {
            throw new RuntimeException('SMTP error: ' . trim($response));
        }
        return $response;
    }
}
