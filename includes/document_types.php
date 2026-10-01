<?php
/**
 * Document type catalog — single source for Request Document & Generate Form.
 */

function formatDocumentFee(float $fee): string {
    return '₱' . number_format($fee, 2, '.', ',');
}

function parseFeeFromDisplay(string $feeDisplay): float {
    $clean = preg_replace('/[^\d.]/', '', $feeDisplay);
    return $clean !== '' ? (float) $clean : 0.0;
}

/** Replace {fee} placeholder in requirement strings. */
function applyFeePlaceholder(string $line, float $fee): string {
    return str_replace('{fee}', formatDocumentFee($fee), $line);
}

/** Normalize requirements: ensure processing-fee line uses {fee} and stays in sync. */
function normalizeDocumentRequirements(array $lines, float $fee): array {
    $out = [];
    $hasFeeLine = false;
    foreach ($lines as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/processing fee/i', $line)) {
            if (!$hasFeeLine) {
                $out[] = 'Processing Fee – {fee} - Pay at the Accounting Office.';
                $hasFeeLine = true;
            }
            continue;
        }
        if (str_contains($line, '{fee}')) {
            $hasFeeLine = true;
        }
        $out[] = $line;
    }
    if (!$hasFeeLine) {
        $out[] = 'Processing Fee – {fee} - Pay at the Accounting Office.';
    }
    return $out;
}

function requirementsForDisplay(array $lines, float $fee): array {
    return array_map(fn($l) => applyFeePlaceholder($l, $fee), $lines);
}

function decodeRequirements(?string $json): array {
    if ($json === null || $json === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

function ensureDocumentTypesTable(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS document_types (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(50) NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            fee DECIMAL(10,2) NOT NULL DEFAULT 70.00,
            processing_days INT NOT NULL DEFAULT 3,
            requirements JSON,
            show_on_request TINYINT(1) NOT NULL DEFAULT 1,
            show_on_generate TINYINT(1) NOT NULL DEFAULT 1,
            needs_external_form TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_document_types_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Keep the existing short COG slug while using the full certificate title.
    $db->exec("UPDATE document_types SET name = 'Certificate of Completion', show_on_request = 1 WHERE slug = 'cog' AND name = 'Certificate of Graduation'");

    // Indexes for the columns the lists and reports filter on.
    ensureQueryIndexes($db);

    // Brings an older catalog up to the school's current list of documents.
    ensureDocumentCatalogUpdate($db);
}

function ensureSystemSettingsTable(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS system_settings (
            name VARCHAR(100) PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function seedGeneratePurposesIfEmpty(PDO $db): void {
    ensureSystemSettingsTable($db);
    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['generate_purposes']);
    if ($stmt->fetchColumn() === false) {
        $default = json_encode([
            'Employment',
            'Further Studies',
            'Scholarship',
            'Visa / Travel',
            'Personal Records',
        ], JSON_UNESCAPED_UNICODE);
        $insert = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?)');
        $insert->execute(['generate_purposes', $default]);
    }
}

function getGenerateFormPurposeOptions(PDO $db): array {
    ensureSystemSettingsTable($db);
    seedGeneratePurposesIfEmpty($db);

    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['generate_purposes']);
    $value = $stmt->fetchColumn();
    $options = json_decode((string) $value, true);
    return is_array($options) ? array_values(array_filter(array_map('trim', $options), fn($item) => $item !== '')) : [];
}

function saveGenerateFormPurposeOptions(PDO $db, array $options): bool {
    ensureSystemSettingsTable($db);
    $clean = array_values(array_filter(array_map('trim', $options), fn($item) => $item !== ''));
    $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    return (bool) $stmt->execute(['generate_purposes', $encoded]);
}

function seedGenerateRequestTypesIfEmpty(PDO $db): void {
    ensureSystemSettingsTable($db);
    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['generate_request_types']);
    if ($stmt->fetchColumn() === false) {
        $default = json_encode([
            'urgent' => true,
            'first_request' => true,
            'entrust_bearer' => true,
        ], JSON_UNESCAPED_UNICODE);
        $insert = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?)');
        $insert->execute(['generate_request_types', $default]);
    }
}

function getGenerateFormRequestTypeOptions(PDO $db): array {
    ensureSystemSettingsTable($db);
    seedGenerateRequestTypesIfEmpty($db);

    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['generate_request_types']);
    $value = $stmt->fetchColumn();
    $options = json_decode((string) $value, true);
    $defaults = [
        'urgent' => true,
        'first_request' => true,
        'entrust_bearer' => true,
    ];
    if (!is_array($options)) {
        return $defaults;
    }
    return array_merge($defaults, array_intersect_key(array_map(fn($item) => (bool) $item, $options), $defaults));
}

function saveGenerateFormRequestTypeOptions(PDO $db, array $options): bool {
    ensureSystemSettingsTable($db);
    $defaults = [
        'urgent' => false,
        'first_request' => false,
        'entrust_bearer' => false,
    ];
    $clean = array_merge($defaults, array_intersect_key(array_map(fn($item) => !empty($item), $options), $defaults));
    $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    return (bool) $stmt->execute(['generate_request_types', $encoded]);
}

function seedLoginLandingContentIfEmpty(PDO $db): void {
    ensureSystemSettingsTable($db);
    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['login_landing_content']);
    if ($stmt->fetchColumn() === false) {
        $default = json_encode([
            'heading' => 'Request School Documents Made Easy',
            'description' => 'Allow students to easily request academic records and school documents anytime & anywhere.',
            'features' => [
                'Request official documents anytime',
                'Track your document status in real-time',
                'Receive instant notifications & confirmation slips',
            ],
        ], JSON_UNESCAPED_UNICODE);
        $insert = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?)');
        $insert->execute(['login_landing_content', $default]);
    }
}

function getLoginLandingContent(PDO $db): array {
    ensureSystemSettingsTable($db);
    seedLoginLandingContentIfEmpty($db);

    $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
    $stmt->execute(['login_landing_content']);
    $value = $stmt->fetchColumn();
    $data = json_decode((string) $value, true);
    $defaults = [
        'heading' => 'Request School Documents Made Easy',
        'description' => 'Allow students to easily request academic records and school documents anytime & anywhere.',
        'features' => [
            'Request official documents anytime',
            'Track your document status in real-time',
            'Receive instant notifications & confirmation slips',
        ],
    ];

    if (!is_array($data)) {
        return $defaults;
    }

    return [
        'heading' => trim((string) ($data['heading'] ?? $defaults['heading'])),
        'description' => trim((string) ($data['description'] ?? $defaults['description'])),
        'features' => array_values(array_filter(array_map('trim', (array) ($data['features'] ?? $defaults['features'])), fn($item) => $item !== '')),
    ];
}

function saveLoginLandingContent(PDO $db, string $heading, string $description, array $features): bool {
    ensureSystemSettingsTable($db);
    $clean = [
        'heading' => trim($heading),
        'description' => trim($description),
        'features' => array_values(array_filter(array_map('trim', $features), fn($item) => $item !== '')),
    ];
    $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    return (bool) $stmt->execute(['login_landing_content', $encoded]);
}

function updateDocumentTypeGenerateSettings(PDO $db, int $id, bool $showOnGenerate, bool $active): bool {
    $stmt = $db->prepare('UPDATE document_types SET show_on_generate = ?, is_active = ? WHERE id = ?');
    return $stmt->execute([$showOnGenerate ? 1 : 0, $active ? 1 : 0, $id]);
}

/**
 * What each document asks the student to bring, as agreed with the school.
 * A line reading "Optional" or "Only if…" is shown as optional and is not
 * required before submitting. The request form for SF10 is the one hard rule.
 */
function documentCatalogRequirements(): array {
    $representative = 'Authorization letter - Only if someone else will claim it for you.';
    return [
        'tor' => [
            'Request Form - Please upload the request form provided by the school requesting your records.',
            'Letter of request - For employment, an application abroad or immigration.',
            'Authorization letter from your current school - If you are transferring from another school.',
            $representative,
        ],
        'coe' => [
            'Letter of request - Optional. Say who is asking for the certificate.',
            $representative,
        ],
        'gmc' => [
            'Letter of request - Optional. Name the school or office asking for it.',
            $representative,
        ],
        'rec' => [
            'Letter of request - Optional. Name the school or office asking for it.',
            $representative,
        ],
        'ass' => [
            'Letter of request - Optional. Say what the assessment is for.',
            $representative,
        ],
        'cog' => [
            'Request Form - Optional. Upload the request form provided by the school requesting your records, if you were given one.',
            $representative,
        ],
        'cor' => [
            'Letter of request - Optional. Say who is asking for the ranking.',
            $representative,
        ],
    ];
}

/**
 * Brings an existing catalog up to the school's September 2026 decisions:
 * Transcript of Records becomes Form 137 / SF10, ESC is no longer requested
 * online, Certificate of Ranking is added, and the requirement lists are
 * rewritten. The version flag keeps this from running twice.
 */
function ensureDocumentCatalogUpdate(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        ensureSystemSettingsTable($db);
        $stmt = $db->prepare('SELECT value FROM system_settings WHERE name = ?');
        $stmt->execute(['catalog_version']);
        if ((int) $stmt->fetchColumn() >= 6) return;

        // The name students and staff use now. Existing requests are renamed with it,
        // because a request is matched to its document type by this exact name.
        $db->prepare('UPDATE document_types SET name = ? WHERE slug = ?')->execute(['Form 137 / SF10', 'tor']);
        $db->prepare('UPDATE document_requests SET type = ? WHERE type IN (?, ?)')
           ->execute(['Form 137 / SF10', 'Transcript of Records / SF10', 'Transcript of Records']);
        try {
            $db->prepare('UPDATE archived_document_requests SET type = ? WHERE type IN (?, ?)')
               ->execute(['Form 137 / SF10', 'Transcript of Records / SF10', 'Transcript of Records']);
        } catch (Throwable $e) {
            // The archive table is optional.
        }

        // ESC is collected at the school in person, so it leaves the online catalog.
        $db->prepare('UPDATE document_types SET is_active = 0, show_on_request = 0, show_on_generate = 0 WHERE slug = ?')->execute(['esc']);

        $update = $db->prepare('UPDATE document_types SET requirements = ? WHERE slug = ?');
        foreach (documentCatalogRequirements() as $slug => $requirements) {
            $update->execute([json_encode($requirements, JSON_UNESCAPED_UNICODE), $slug]);
        }

        // Wording students see under each document name.
        $describe = $db->prepare('UPDATE document_types SET description = ? WHERE slug = ?');
        foreach ([
            'tor' => 'Official academic record',
            'cog' => 'Proof of completion',
            'ass' => 'Academic assessment record',
        ] as $slug => $description) {
            $describe->execute([$description, $slug]);
        }

        // Certificate of Ranking: students request it, the Registrar prepares it by hand.
        $exists = $db->prepare('SELECT id FROM document_types WHERE slug = ?');
        $exists->execute(['cor']);
        if (!$exists->fetchColumn()) {
            $db->prepare('INSERT INTO document_types (slug, name, description, fee, processing_days, requirements, show_on_request, show_on_generate, needs_external_form, sort_order, is_active)
                          VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, ?, 1)')
               ->execute(['cor', 'Certificate of Ranking', 'Class ranking prepared by the Registrar', 70.0, 3,
                          json_encode(documentCatalogRequirements()['cor'], JSON_UNESCAPED_UNICODE), 70]);
        }

        $db->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
           ->execute(['catalog_version', '6']);
    } catch (Throwable $e) {
        error_log('Document catalog update: ' . $e->getMessage());
    }
}

function seedDocumentTypesIfEmpty(PDO $db): void {
    ensureDocumentTypesTable($db);
    $count = (int) $db->query('SELECT COUNT(*) FROM document_types')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $catalog = documentCatalogRequirements();
    $seed = [
        [
            'slug' => 'tor', 'name' => 'Form 137 / SF10', 'description' => 'Official academic record',
            'fee' => 200.0, 'days' => 7, 'needs_external_form' => 1, 'sort' => 10,
            'show_on_request' => 1, 'show_on_generate' => 1,
            'requirements' => $catalog['tor'],
        ],
        [
            'slug' => 'coe', 'name' => 'Certificate of Enrollment', 'description' => 'Proof of current enrollment',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 20,
            'show_on_request' => 1, 'show_on_generate' => 1,
            'requirements' => $catalog['coe'],
        ],
        [
            'slug' => 'gmc', 'name' => 'Good Moral Certificate', 'description' => 'Character certificate',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 30,
            'show_on_request' => 1, 'show_on_generate' => 1,
            'requirements' => $catalog['gmc'],
        ],
        [
            'slug' => 'rec', 'name' => 'Recommendation Letter', 'description' => 'Letter of recommendation',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 40,
            'show_on_request' => 1, 'show_on_generate' => 0,
            'requirements' => $catalog['rec'],
        ],
        [
            'slug' => 'ass', 'name' => 'Assessment', 'description' => 'Academic assessment record',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 50,
            'show_on_request' => 1, 'show_on_generate' => 0,
            'requirements' => $catalog['ass'],
        ],
        [
            'slug' => 'cog', 'name' => 'Certificate of Completion', 'description' => 'Proof of completion',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 60,
            'show_on_request' => 1, 'show_on_generate' => 1,
            'requirements' => $catalog['cog'],
        ],
        [
            'slug' => 'cor', 'name' => 'Certificate of Ranking', 'description' => 'Class ranking prepared by the Registrar',
            'fee' => 70.0, 'days' => 3, 'needs_external_form' => 0, 'sort' => 70,
            'show_on_request' => 1, 'show_on_generate' => 0,
            'requirements' => $catalog['cor'],
        ],
    ];

    $stmt = $db->prepare("
        INSERT INTO document_types (slug, name, description, fee, processing_days, requirements, show_on_request, show_on_generate, needs_external_form, sort_order, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");

    foreach ($seed as $row) {
        $reqs = normalizeDocumentRequirements($row['requirements'], (float) $row['fee']);
        $stmt->execute([
            $row['slug'],
            $row['name'],
            $row['description'],
            $row['fee'],
            $row['days'],
            json_encode($reqs, JSON_UNESCAPED_UNICODE),
            $row['show_on_request'],
            $row['show_on_generate'],
            $row['needs_external_form'],
            $row['sort'],
        ]);
    }
}

function mapDocumentTypeRow(array $row, bool $forClient = true): array {
    $fee = (float) ($row['fee'] ?? 0);
    $days = (int) ($row['processing_days'] ?? 3);
    $reqs = decodeRequirements($row['requirements'] ?? null);
    if ($forClient) {
        $reqs = requirementsForDisplay($reqs, $fee);
    }

    return [
        'id' => $row['slug'],
        'slug' => $row['slug'],
        'name' => $row['name'],
        'desc' => $row['description'] ?? '',
        'description' => $row['description'] ?? '',
        'fee' => formatDocumentFee($fee),
        'fee_amount' => $fee,
        'days' => $days . ' Working Days',
        'processing_days' => $days,
        'requirements' => $reqs,
        'show_on_request' => (int) ($row['show_on_request'] ?? 1),
        'show_on_generate' => (int) ($row['show_on_generate'] ?? 1),
        'needs_external_form' => (int) ($row['needs_external_form'] ?? 0),
        'sort_order' => (int) ($row['sort_order'] ?? 0),
        'is_active' => (int) ($row['is_active'] ?? 1),
        'db_id' => (int) ($row['id'] ?? 0),
    ];
}

/**
 * @return array<int, array>
 */
function getDocumentTypes(PDO $db, string $context = 'all', bool $activeOnly = true): array {
    ensureDocumentTypesTable($db);
    seedDocumentTypesIfEmpty($db);

    $where = ['1=1'];
    if ($activeOnly) {
        $where[] = 'is_active = 1';
    }
    if ($context === 'request') {
        $where[] = 'show_on_request = 1';
    } elseif ($context === 'generate') {
        $where[] = 'show_on_generate = 1';
    }

    $sql = 'SELECT * FROM document_types WHERE ' . implode(' AND ', $where) . ' ORDER BY sort_order ASC, name ASC';
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    return array_map(fn($r) => mapDocumentTypeRow($r, true), $rows);
}

function getDocumentTypeBySlug(PDO $db, string $slug, bool $activeOnly = true): ?array {
    ensureDocumentTypesTable($db);
    seedDocumentTypesIfEmpty($db);

    $sql = 'SELECT * FROM document_types WHERE slug = ?';
    if ($activeOnly) {
        $sql .= ' AND is_active = 1';
    }
    $stmt = $db->prepare($sql);
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? mapDocumentTypeRow($row, true) : null;
}

function getAllDocumentTypesForAdmin(PDO $db): array {
    ensureDocumentTypesTable($db);
    seedDocumentTypesIfEmpty($db);
    $rows = $db->query('SELECT * FROM document_types ORDER BY sort_order ASC, name ASC')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(function ($r) {
        $mapped = mapDocumentTypeRow($r, false);
        $mapped['requirements_raw'] = decodeRequirements($r['requirements'] ?? null);
        $mapped['requirements_display'] = requirementsForDisplay($mapped['requirements_raw'], (float) $r['fee']);
        return $mapped;
    }, $rows);
}

function sanitizeDocumentSlug(string $slug): string {
    $slug = strtolower(trim($slug));
    $slug = preg_replace('/[^a-z0-9_]+/', '_', $slug);
    return trim($slug, '_');
}

function saveDocumentTypeFromPost(PDO $db, array $post, ?int $existingId = null): array {
    $slug = sanitizeDocumentSlug($post['slug'] ?? '');
    $name = trim($post['name'] ?? '');
    $description = trim($post['description'] ?? '');
    $fee = isset($post['fee']) ? (float) $post['fee'] : 0.0;
    $processingDays = max(1, (int) ($post['processing_days'] ?? 3));
    $sortOrder = (int) ($post['sort_order'] ?? 0);
    $showOnRequest = !empty($post['show_on_request']) ? 1 : 0;
    $showOnGenerate = !empty($post['show_on_generate']) ? 1 : 0;
    $needsExternalForm = !empty($post['needs_external_form']) ? 1 : 0;

    if ($slug === '' || $name === '') {
        return ['ok' => false, 'error' => 'Slug and name are required.'];
    }
    if ($fee < 0) {
        return ['ok' => false, 'error' => 'Fee cannot be negative.'];
    }
    if (!$showOnRequest && !$showOnGenerate) {
        return ['ok' => false, 'error' => 'Enable at least one portal: Request Document or Generate Form.'];
    }

    $lines = preg_split('/\r\n|\r|\n/', $post['requirements'] ?? '') ?: [];
    $requirements = normalizeDocumentRequirements($lines, $fee);

    if ($existingId === null) {
        $check = $db->prepare('SELECT id FROM document_types WHERE slug = ?');
        $check->execute([$slug]);
        if ($check->fetch()) {
            return ['ok' => false, 'error' => 'That slug is already in use.'];
        }
        $stmt = $db->prepare("
            INSERT INTO document_types (slug, name, description, fee, processing_days, requirements, show_on_request, show_on_generate, needs_external_form, sort_order, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
        ");
        $stmt->execute([
            $slug, $name, $description, $fee, $processingDays,
            json_encode($requirements, JSON_UNESCAPED_UNICODE),
            $showOnRequest, $showOnGenerate, $needsExternalForm, $sortOrder,
        ]);
    } else {
        $check = $db->prepare('SELECT id FROM document_types WHERE slug = ? AND id != ?');
        $check->execute([$slug, $existingId]);
        if ($check->fetch()) {
            return ['ok' => false, 'error' => 'That slug is already in use.'];
        }
        $stmt = $db->prepare("
            UPDATE document_types SET slug = ?, name = ?, description = ?, fee = ?, processing_days = ?, requirements = ?,
                show_on_request = ?, show_on_generate = ?, needs_external_form = ?, sort_order = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $slug, $name, $description, $fee, $processingDays,
            json_encode($requirements, JSON_UNESCAPED_UNICODE),
            $showOnRequest, $showOnGenerate, $needsExternalForm, $sortOrder,
            $existingId,
        ]);
    }

    return ['ok' => true];
}

function setDocumentTypeActive(PDO $db, int $id, bool $active): bool {
    $stmt = $db->prepare('UPDATE document_types SET is_active = ? WHERE id = ?');
    return $stmt->execute([$active ? 1 : 0, $id]);
}
