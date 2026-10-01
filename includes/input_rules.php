<?php
/**
 * Documate — form input rules.
 *
 * One place that decides what people may type and upload. Text that carries
 * emoji, invisible characters or angle brackets is refused and the field is
 * named, so nothing is silently rewritten behind the writer's back.
 */

const INPUT_MAX_UPLOAD_BYTES = 5242880;          // 5 MB for student attachments
const INPUT_MAX_UPLOAD_LABEL = '5 MB';
const INPUT_UPLOAD_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];
const INPUT_UPLOAD_LABEL = 'PDF, JPG or PNG';

/**
 * Characters no form may contain:
 *   control characters (except tab and newline), invisible and direction marks,
 *   emoji and pictographs, and < > which is how pasted HTML or scripts arrive.
 * Everything else stays allowed, including ñ, accents, ₱, °, •, dashes and quotes.
 */
function inputBlockedPattern(): string {
    return '/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}'
        . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}'
        . '\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{1F000}-\x{1FAFF}'
        . '<>]/u';
}

function inputTextHasBlocked(string $value): bool {
    return $value !== '' && preg_match(inputBlockedPattern(), $value) === 1;
}

/** Word and older Excel exports arrive as Windows-1252; repair rather than refuse. */
function inputRepairEncoding(string $value): string {
    if ($value === '' || mb_check_encoding($value, 'UTF-8')) return $value;
    return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
}

/** Passwords, tokens and machine fields are never checked or altered. */
function inputSkippedKeys(): array {
    return [
        'csrf_token', 'password', 'password_confirm', 'confirm_password', 'current', 'new', 'confirm',
        'current_password', 'new_password', 'security_password', 'profile_password', 'token',
        'signature', 'image_data', 'pending_token',
    ];
}

/** "firstName" → "First name", "help_message" → "Help message". */
function inputFieldLabel(string $key): string {
    $known = [
        'firstName' => 'First name', 'lastName' => 'Last name', 'middleName' => 'Middle name',
        'studentId' => 'LRN', 'academic_year' => 'Academic year', 'grade_level' => 'Grade level',
        'q' => 'Search', 'search' => 'Search', 'fq' => 'File search', 'details' => 'Details',
        'help_message' => 'Message', 'help_subject' => 'Subject', 'reply_message' => 'Reply',
        'hold_reason' => 'Hold reason', 'invalid_message' => 'Reason', 'remarks' => 'Remarks',
    ];
    if (isset($known[$key])) return $known[$key];
    $label = preg_replace('/(?<!^)[A-Z]/', ' $0', $key);
    $label = str_replace(['_', '-'], ' ', (string) $label);
    $label = trim(preg_replace('/\s+/', ' ', $label));
    return $label === '' ? 'This field' : ucfirst(strtolower($label));
}

/**
 * Repairs the encoding of every posted value and returns the labels of the
 * fields that still carry blocked characters.
 */
function inputScanPost(array &$data, array $skip, string $prefix = ''): array {
    $bad = [];
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $bad = array_merge($bad, inputScanPost($data[$key], $skip, (string) $key));
            continue;
        }
        if (!is_string($value)) continue;
        $name = $prefix !== '' && is_int($key) ? $prefix : (string) $key;
        if (in_array($name, $skip, true)) continue;
        $data[$key] = inputRepairEncoding($value);
        if (inputTextHasBlocked($data[$key])) $bad[] = inputFieldLabel($name);
    }
    return $bad;
}

/**
 * Checks every posted field. On a problem the request stops here: JSON callers
 * get an error, page forms go back with a message naming the fields.
 */
function enforceCleanInput(bool $json = false): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !$_POST) return;

    $bad = array_values(array_unique(inputScanPost($_POST, inputSkippedKeys())));
    if (!$bad) return;

    $fields = implode(', ', array_slice($bad, 0, 4)) . (count($bad) > 4 ? '…' : '');
    $message = 'Emoji and symbols like < > are not allowed. Please fix: ' . $fields . '.';

    if ($json) {
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $message]);
        exit;
    }

    $_SESSION['message'] = $message;
    $_SESSION['message_type'] = 'error';
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($back === '' || ($host !== '' && parse_url($back, PHP_URL_HOST) !== null && parse_url($back, PHP_URL_HOST) !== parse_url('http://' . $host, PHP_URL_HOST))) {
        $back = (string) ($_SERVER['REQUEST_URI'] ?? APP_BASE . '/');
    }
    header('Location: ' . $back);
    exit;
}

/** Shown under file pickers so the rule is visible before choosing a file. */
function inputUploadHint(): string {
    return INPUT_UPLOAD_LABEL . ' · max ' . INPUT_MAX_UPLOAD_LABEL;
}
