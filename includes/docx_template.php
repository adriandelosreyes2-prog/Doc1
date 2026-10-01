<?php
// ============================================================
//  Documate — Word template loader
// ============================================================
//  Word frequently splits a typed placeholder across several XML
//  runs, e.g. {{award}} stored as <w:t>{{</w:t><w:t>award</w:t>
//  <w:t>}}</w:t>. PhpWord matches macros per run, so a split one is
//  silently left in the finished document as literal "{{award}}".
//
//  It happens whenever the run's formatting state changes mid-word
//  (spell-check marks, a language switch, an edit session), so it
//  reappears every time a template is re-saved from Word. Rather
//  than repairing the .docx by hand each time, stitch the macros
//  back together in a throwaway copy at generation time.
// ============================================================

// Composer is loaded on demand — this file is included from config.php on
// every request, and PhpWord/dompdf are far too heavy to autoload each time.

/** Parts of a .docx that can contain body text. */
const DOCX_TEXT_PARTS = '#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#';

/**
 * Open a .docx as a PhpWord template with {{macro}} chars, repairing
 * any placeholder Word has fragmented across runs.
 *
 * @param callable|null $transform Optional fn(string $xml, string $part): string
 *        applied to each body part before the template is built. Lets a caller
 *        turn fixed template text into macros without editing the .docx itself.
 * @throws RuntimeException when the template cannot be read.
 */
function openDocxTemplate(string $path, ?callable $transform = null): \PhpOffice\PhpWord\TemplateProcessor
{
    if (!is_file($path)) {
        throw new RuntimeException('Template not found: ' . basename($path));
    }
    require_once __DIR__ . '/../vendor/autoload.php';

    $repaired = repairDocxMacros($path, $transform);

    try {
        // PhpWord copies the file into its own temp workspace, so the
        // repaired copy can be discarded as soon as it is constructed.
        $template = new \PhpOffice\PhpWord\TemplateProcessor($repaired);
        $template->setMacroChars('{{', '}}');
        return $template;
    } finally {
        if ($repaired !== $path) {
            @unlink($repaired);
        }
    }
}

/**
 * Write a copy of the template with split {{macros}} merged back into
 * one run. Returns the original path when nothing needed repairing.
 *
 * @param callable|null $transform Optional fn(string $xml, string $part): string
 *        run after the merge, on the same throwaway copy.
 */
function repairDocxMacros(string $path, ?callable $transform = null): string
{
    $temp = tempnam(sys_get_temp_dir(), 'dmt');
    if ($temp === false || !copy($path, $temp)) {
        @unlink($temp);
        return $path;
    }

    $zip = new ZipArchive();
    if ($zip->open($temp) !== true) {
        @unlink($temp);
        return $path;
    }

    $changed = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (!preg_match(DOCX_TEXT_PARTS, $name)) {
            continue;
        }
        $xml = $zip->getFromIndex($i);
        if ($xml === false) {
            continue;
        }
        $fixed = mergeSplitMacros($xml);
        if ($transform !== null) {
            $fixed = $transform($fixed, $name);
        }
        if ($fixed !== $xml) {
            $zip->addFromString($name, $fixed);
            $changed = true;
        }
    }
    $zip->close();

    if (!$changed) {
        @unlink($temp);
        return $path;
    }
    return $temp;
}

/**
 * Collapse `{{` … markup … `}}` into a single `{{macro}}` token.
 *
 * Only runs where the text between the braces reduces to a bare
 * identifier, so ordinary prose containing braces is left alone.
 */
function mergeSplitMacros(string $xml): string
{
    // The span between the braces is XML markup and the macro name, never
    // another brace — so a plain negated class matches it and, unlike a
    // bounded repetition of a group, costs PCRE nothing to compile.
    return preg_replace_callback(
        '/\{\{(?![A-Za-z0-9_]{1,60}\}\})([^{}]*?)\}\}/s',
        static function (array $m): string {
            // Never stitch across a paragraph break, and ignore anything
            // long enough to be prose rather than a fragmented macro.
            if (strlen($m[1]) > 3000 || stripos($m[1], '</w:p>') !== false) {
                return $m[0];
            }
            $inner = strip_tags($m[1]);
            $inner = html_entity_decode($inner, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $inner = trim($inner);
            return preg_match('/^[A-Za-z0-9_]{1,60}$/', $inner) === 1
                ? '{{' . $inner . '}}'
                : $m[0];
        },
        $xml
    ) ?? $xml;
}

/**
 * Placeholders a template actually contains — handy for diagnostics
 * and for checking a template after it has been edited in Word.
 *
 * @return string[]
 */
function docxTemplateMacros(string $path): array
{
    $zip = new ZipArchive();
    if (!is_file($path) || $zip->open($path) !== true) {
        return [];
    }
    $xml = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (preg_match(DOCX_TEXT_PARTS, $zip->getNameIndex($i))) {
            $xml .= $zip->getFromIndex($i);
        }
    }
    $zip->close();

    $xml = mergeSplitMacros($xml);
    preg_match_all('/\{\{([A-Za-z0-9_]{1,60})\}\}/', $xml, $m);
    $macros = array_values(array_unique($m[1]));
    sort($macros);
    return $macros;
}

/**
 * Turn the request form's printed option markers into macros.
 *
 * The SCHA request form ends with three tick-able lines:
 *
 *     _x_  Urgent
 *      1st Request
 *     _x_  Please entrust to the bearer, enclosed in a sealed envelop.
 *
 * The markers are literal text in the .docx, not placeholders, and the
 * "1st Request" line has no marker at all. Rewriting them here — on the
 * throwaway copy, matched by their own label text — means the template
 * keeps working if the registrar re-saves it from Word, and the student's
 * choice can be ticked when the form is generated.
 *
 * Idempotent: a paragraph that already carries its macro is left alone.
 */
function requestFormOptionMacros(string $xml): string
{
    // Urgent and Entrust are ticked or left blank. The Request line is
    // different: its blank holds which request this is — 1st, 2nd, 3rd —
    // so it is matched as a whole short line rather than by a fixed "1st".
    $labels = [
        'opt_urgent'     => '/\burgent\b/i',
        'opt_entrust'    => '/entrust to the bearer/i',
        'opt_request_no' => '/^(?:_+x?_*|\d+(?:st|nd|rd|th))?\s*Request\.?$/i',
    ];

    return preg_replace_callback('#<w:p\b[^>]*>.*?</w:p>#s', static function (array $m) use ($labels): string {
        $paragraph = $m[0];
        $text = html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text);

        foreach ($labels as $macro => $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                continue;
            }
            if (strpos($paragraph, '{{' . $macro . '}}') !== false) {
                return $paragraph;
            }
            // Reuse the template's own marker where it has one, so the macro
            // inherits its bold/underlined formatting.
            if (strpos($paragraph, '_x_') !== false) {
                return preg_replace('/_x_/', '{{' . $macro . '}}', $paragraph, 1) ?? $paragraph;
            }
            // Otherwise sit the marker in front of the label's first run.
            return preg_replace('/(<w:t\b[^>]*>)/', '$1{{' . $macro . '}}', $paragraph, 1) ?? $paragraph;
        }
        return $paragraph;
    }, $xml) ?? $xml;
}