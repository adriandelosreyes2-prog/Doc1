<?php
/**
 * Documate — school branding (logo) and theme colour.
 *
 * One colour is chosen in System Settings; everything else is worked out from
 * it and published as CSS variables, so pages never hard-code the brand again.
 * Cream, sand and the status colours stay as they are — only the brand family
 * follows the theme.
 */

const BRAND_DEFAULT_COLOR = '#800020';
const BRAND_LOGO_DIR = 'assets/images/brand';
const BRAND_LOGO_MAX_BYTES = 2097152; // 2 MB

/** Ready-made themes. The first one is the school's current maroon. */
function brandThemes(): array {
    return [
        'maroon'   => ['label' => 'Maroon (default)', 'color' => '#800020'],
        'crimson'  => ['label' => 'Crimson',          'color' => '#9F1239'],
        'navy'     => ['label' => 'Navy',             'color' => '#1E3A8A'],
        'teal'     => ['label' => 'Teal',             'color' => '#0F766E'],
        'forest'   => ['label' => 'Forest',           'color' => '#166534'],
        'plum'     => ['label' => 'Plum',             'color' => '#6B21A8'],
        'charcoal' => ['label' => 'Charcoal',         'color' => '#334155'],
    ];
}

/** Works whether or not the document-types helpers are loaded yet. */
function brandEnsureSettingsTable(PDO $db): void {
    if (function_exists('ensureSystemSettingsTable')) {
        ensureSystemSettingsTable($db);
        return;
    }
    $db->exec("CREATE TABLE IF NOT EXISTS system_settings (
        name VARCHAR(100) PRIMARY KEY,
        value TEXT NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function brandNormalizeHex($value, string $fallback = BRAND_DEFAULT_COLOR): string {
    $hex = strtoupper(trim((string) $value));
    if (preg_match('/^#?([0-9A-F]{6})$/', $hex, $match)) return '#' . $match[1];
    if (preg_match('/^#?([0-9A-F]{3})$/', $hex, $match)) {
        [$r, $g, $b] = str_split($match[1]);
        return '#' . $r . $r . $g . $g . $b . $b;
    }
    return $fallback;
}

/** Hex → [h, s, l] with h in degrees and s/l as 0..1. */
function brandHexToHsl(string $hex): array {
    $hex = ltrim(brandNormalizeHex($hex), '#');
    [$r, $g, $b] = array_map(fn($part) => hexdec($part) / 255, str_split($hex, 2));
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $l = ($max + $min) / 2;
    if ($max === $min) return [0.0, 0.0, $l];
    $d = $max - $min;
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match (true) {
        $max === $r => (($g - $b) / $d) + ($g < $b ? 6 : 0),
        $max === $g => (($b - $r) / $d) + 2,
        default     => (($r - $g) / $d) + 4,
    };
    return [$h * 60, $s, $l];
}

function brandHslToHex(float $h, float $s, float $l): string {
    $h = fmod(fmod($h, 360) + 360, 360) / 360;
    $s = max(0, min(1, $s));
    $l = max(0, min(1, $l));
    if ($s == 0) {
        $value = (int) round($l * 255);
        return sprintf('#%02X%02X%02X', $value, $value, $value);
    }
    $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
    $p = 2 * $l - $q;
    $channel = static function (float $t) use ($p, $q): int {
        if ($t < 0) $t += 1;
        if ($t > 1) $t -= 1;
        if ($t < 1 / 6) return (int) round(($p + ($q - $p) * 6 * $t) * 255);
        if ($t < 1 / 2) return (int) round($q * 255);
        if ($t < 2 / 3) return (int) round(($p + ($q - $p) * (2 / 3 - $t) * 6) * 255);
        return (int) round($p * 255);
    };
    return sprintf('#%02X%02X%02X', $channel($h + 1 / 3), $channel($h), $channel($h - 1 / 3));
}

/** Everything the interface needs, worked out from the one chosen colour. */
function brandPalette(string $primary): array {
    $primary = brandNormalizeHex($primary);
    [$h, $s, $l] = brandHexToHsl($primary);
    // A very dark, slightly muted version reads as text; lighter steps carry hovers and gradients.
    // Steps chosen so the school's maroon keeps the exact shades it has always used.
    return [
        'brand'      => $primary,
        'brand-hover'=> brandHslToHex($h, $s, max(0.10, $l - 0.035)),
        'brand-mid'  => brandHslToHex($h, $s, max(0.09, $l - 0.05)),
        'brand-dark' => brandHslToHex($h, min(1, $s + 0.03), max(0.07, $l - 0.075)),
        'brand-accent' => brandHslToHex($h, max(0.2, $s * 0.7), min(0.62, $l + 0.11)),
        // A pale wash of the same hue, for the unfilled half of a bar or chip.
        'brand-soft' => brandHslToHex($h, max(0.18, $s * 0.55), 0.84),
        'ink'        => brandHslToHex($h, min(1, $s * 0.9 + 0.1), 0.12),
        'brand-ring' => 'rgba(' . implode(',', array_map('hexdec', str_split(ltrim($primary, '#'), 2))) . ',.12)',
    ];
}

function getBrandSettings(PDO $db, bool $refresh = false): array {
    static $cached = null;
    if ($cached !== null && !$refresh) return $cached;

    $values = ['system_theme' => 'maroon', 'brand_color' => BRAND_DEFAULT_COLOR, 'brand_logo' => ''];
    try {
        brandEnsureSettingsTable($db);
        $stmt = $db->query("SELECT name, value FROM system_settings WHERE name IN ('system_theme', 'brand_color', 'brand_logo')");
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $name => $value) {
            $values[$name] = (string) $value;
        }
    } catch (Throwable $e) {
        error_log('Branding settings: ' . $e->getMessage());
    }

    $themes = brandThemes();
    $theme = array_key_exists($values['system_theme'], $themes) ? $values['system_theme'] : 'custom';
    $color = $theme === 'custom'
        ? brandNormalizeHex($values['brand_color'])
        : $themes[$theme]['color'];

    $cached = [
        'theme' => $theme,
        'color' => $color,
        'logo'  => basename($values['brand_logo']),
        'palette' => brandPalette($color),
    ];
    return $cached;
}

function saveBrandSettings(PDO $db, string $theme, string $customColor, ?string $logoFile = null): bool {
    brandEnsureSettingsTable($db);
    $themes = brandThemes();
    $theme = array_key_exists($theme, $themes) ? $theme : 'custom';
    $color = $theme === 'custom' ? brandNormalizeHex($customColor) : $themes[$theme]['color'];

    $stmt = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $ok = $stmt->execute(['system_theme', $theme]) && $stmt->execute(['brand_color', $color]);
    if ($logoFile !== null) {
        $ok = $stmt->execute(['brand_logo', basename($logoFile)]) && $ok;
    }
    getBrandSettings($db, true);
    return $ok;
}

function brandLogoDirectory(): string {
    return dirname(__DIR__) . '/' . BRAND_LOGO_DIR;
}

/** The school logo shown in the sidebar, login page, slips and reports. */
function brandLogoUrl(array $brand): string {
    if (!empty($brand['logo']) && is_file(brandLogoDirectory() . '/' . $brand['logo'])) {
        return APP_BASE . '/' . BRAND_LOGO_DIR . '/' . rawurlencode($brand['logo']);
    }
    return APP_BASE . '/assets/images/school-seal.png';
}

/** Saves an uploaded logo and removes the previous one. Returns [ok, filename|error]. */
function storeBrandLogo(PDO $db, array $file): array {
    require_once __DIR__ . '/uploads.php';
    $stored = storeSafeUpload($file, brandLogoDirectory(), ['png', 'jpg', 'jpeg'], BRAND_LOGO_MAX_BYTES);
    if (!$stored['ok']) return ['ok' => false, 'error' => $stored['error'] ?? 'The logo could not be saved.'];
    if (!empty($stored['skipped'])) return ['ok' => true, 'filename' => null];

    $previous = getBrandSettings($db)['logo'] ?? '';
    if ($previous !== '' && $previous !== $stored['filename']) {
        $old = brandLogoDirectory() . '/' . $previous;
        if (is_file($old)) unlink($old);
    }
    return ['ok' => true, 'filename' => $stored['filename']];
}

function clearBrandLogo(PDO $db): void {
    $current = getBrandSettings($db)['logo'] ?? '';
    if ($current !== '') {
        $path = brandLogoDirectory() . '/' . $current;
        if (is_file($path)) unlink($path);
    }
    brandEnsureSettingsTable($db);
    $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
       ->execute(['brand_logo', '']);
    getBrandSettings($db, true);
}

/** The <style> block that publishes the palette to every page. */
function brandStyleTag(array $brand): string {
    $lines = [];
    foreach ($brand['palette'] as $name => $value) {
        $lines[] = '--' . $name . ':' . $value . ';';
    }
    return '<style id="brand-theme">:root{' . implode('', $lines) . '}</style>';
}
