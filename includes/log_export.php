<?php
// ============================================================
//  Documate — Activity log filters and exports
// ============================================================
//  Used by superadmin/logs.php. The page and every export read the
//  same filters, so an export always matches what is on screen.
// ============================================================

// A PDF takes about a second per 60 rows to lay out; beyond this the Excel or CSV export has everything.
const LOG_PDF_ROW_LIMIT = 500;

/** Log types grouped the way people think about them. */
function logCategories(): array {
    return [
        'signin'       => ['label' => 'Sign-ins',         'types' => ['login'],                         'bg' => '#DBEAFE', 'fg' => '#1E40AF'],
        'requests'     => ['label' => 'Requests',         'types' => ['request'],                       'bg' => '#D1FAE5', 'fg' => '#065F46'],
        'certificates' => ['label' => 'Certificates',     'types' => ['certificate'],                   'bg' => '#E0E7FF', 'fg' => '#3730A3'],
        'registrar'    => ['label' => 'Registrar',        'types' => ['admin'],                         'bg' => '#FFE4E6', 'fg' => '#9F1239'],
        'accountant'   => ['label' => 'Accountant',       'types' => ['accountant', 'superadmin'],      'bg' => '#FEF3C7', 'fg' => '#92400E'],
        'account'      => ['label' => 'Accounts & pages', 'types' => ['user', 'announcement', 'alert'], 'bg' => '#F3E8FF', 'fg' => '#6B21A8'],
    ];
}

function logCategoryKey(string $type): string {
    foreach (logCategories() as $key => $category) {
        if (in_array($type, $category['types'], true)) return $key;
    }
    return 'account';
}

function logRoleLabel(string $role): string {
    return ['student' => 'Student', 'admin' => 'Registrar', 'superadmin' => 'Accountant'][$role] ?? ucfirst($role);
}

function logDateInput($value): string {
    $value = trim((string) $value);
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return ($date && $date->format('Y-m-d') === $value) ? $value : '';
}

function logFilters(array $input): array {
    $filters = [
        'q'     => mb_substr(trim((string) ($input['q'] ?? '')), 0, 100),
        'cat'   => array_key_exists((string) ($input['cat'] ?? ''), logCategories()) ? (string) $input['cat'] : '',
        'role'  => in_array($input['role'] ?? '', ['student', 'admin', 'superadmin'], true) ? (string) $input['role'] : '',
        'from'  => logDateInput($input['from'] ?? ''),
        'to'    => logDateInput($input['to'] ?? ''),
        'views' => ($input['views'] ?? '') === 'hide' ? 'hide' : '',
        'sort'  => ($input['sort'] ?? 'new') === 'old' ? 'old' : 'new',
    ];
    if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) {
        [$filters['from'], $filters['to']] = [$filters['to'], $filters['from']];
    }
    return $filters;
}

/** WHERE clause and parameters for the filters; the category can be left out for per-category counts. */
function logWhere(array $filters, bool $withCategory = true): array {
    $where = [];
    $params = [];
    if ($filters['q'] !== '') {
        $where[] = '(user LIKE ? OR action LIKE ? OR details LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        array_push($params, $like, $like, $like);
    }
    if ($withCategory && $filters['cat'] !== '') {
        $types = logCategories()[$filters['cat']]['types'];
        $where[] = 'type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
        array_push($params, ...$types);
    }
    if ($filters['role'] !== '') {
        $where[] = 'role = ?';
        $params[] = $filters['role'];
    }
    if ($filters['from'] !== '') {
        $where[] = 'created_at >= ?';
        $params[] = $filters['from'] . ' 00:00:00';
    }
    if ($filters['to'] !== '') {
        $where[] = 'created_at < ?';
        $params[] = date('Y-m-d', strtotime($filters['to'] . ' +1 day')) . ' 00:00:00';
    }
    if ($filters['views'] === 'hide') {
        $where[] = "action NOT LIKE 'Viewed %'";
    }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

/** "Registrar accounts · Sep 1, 2026 – Sep 14, 2026 · Search "REQ"" */
function logFilterSummary(array $filters): string {
    $parts = [$filters['cat'] !== '' ? logCategories()[$filters['cat']]['label'] : 'All activity'];
    if ($filters['role'] !== '') $parts[] = logRoleLabel($filters['role']) . ' accounts';
    if ($filters['from'] !== '' || $filters['to'] !== '') {
        $parts[] = ($filters['from'] !== '' ? date('M j, Y', strtotime($filters['from'])) : 'Beginning')
            . ' – ' . ($filters['to'] !== '' ? date('M j, Y', strtotime($filters['to'])) : 'Today');
    }
    if ($filters['q'] !== '') $parts[] = 'Search “' . $filters['q'] . '”';
    if ($filters['views'] === 'hide') $parts[] = 'Page views hidden';
    return implode(' · ', $parts);
}

/** Valid UTF-8 without the control characters that break XML. */
function logCleanText($value): string {
    $text = (string) $value;
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text) ?? '';
}

function countLogs(PDO $db, array $filters): int {
    [$where, $params] = logWhere($filters);
    $stmt = $db->prepare("SELECT COUNT(*) FROM logs $where");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function fetchLogs(PDO $db, array $filters, ?int $limit = null, int $offset = 0): array {
    [$where, $params] = logWhere($filters);
    $direction = $filters['sort'] === 'old' ? 'ASC' : 'DESC';
    $sql = "SELECT id, user, role, action, type, details, created_at FROM logs $where ORDER BY created_at $direction, id $direction";
    if ($limit !== null) $sql .= ' LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Entries per category and per role for the filtered set. */
function logBreakdown(PDO $db, array $filters): array {
    [$where, $params] = logWhere($filters);
    $categories = array_fill_keys(array_keys(logCategories()), 0);
    $stmt = $db->prepare("SELECT type, COUNT(*) FROM logs $where GROUP BY type");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $type => $count) {
        $categories[logCategoryKey((string) $type)] += (int) $count;
    }
    $roles = ['student' => 0, 'admin' => 0, 'superadmin' => 0];
    $stmt = $db->prepare("SELECT role, COUNT(*) FROM logs $where GROUP BY role");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $role => $count) {
        $roles[(string) $role] = ($roles[(string) $role] ?? 0) + (int) $count;
    }
    return ['categories' => $categories, 'roles' => $roles];
}

// ── Exports ──────────────────────────────────────────────────

function exportLogs(PDO $db, array $filters, string $format, array $user): void {
    // An export reads the whole log and builds a file, so it is capped. The
    // page's own spinner makes a double-click easy; this makes it harmless.
    $allowed = rateLimitHit('log_export', 6, 60);
    if (!$allowed['ok']) {
        $_SESSION['message'] = 'That is a lot of exports at once. Please try again ' . rateLimitWait($allowed['retry_after']) . '.';
        $_SESSION['message_type'] = 'error';
        header('Location: logs.php');
        exit;
    }

    @set_time_limit(180);
    // The page's loading indicator watches for this cookie; it arrives with the file's headers.
    $downloadToken = (string) ($_GET['dl'] ?? '');
    if (preg_match('/^[a-z0-9]{8,40}$/i', $downloadToken)) {
        setcookie('logExportReady', $downloadToken, ['expires' => time() + 300, 'path' => '/', 'samesite' => 'Lax']);
    }
    $total = countLogs($db, $filters);
    $meta = [
        'total'       => $total,
        'summary'     => logFilterSummary($filters),
        'generatedAt' => date('M j, Y g:i A'),
        'generatedBy' => logCleanText($user['name'] ?? 'Accountant'),
        'breakdown'   => logBreakdown($db, $filters),
    ];
    $stamp = date('Y-m-d_His');

    if ($format === 'pdf') {
        $rows = fetchLogs($db, $filters, LOG_PDF_ROW_LIMIT);
        $meta['shown'] = count($rows);
        exportLogsPdf($rows, $meta, 'activity-log_' . $stamp . '.pdf');
    } elseif ($format === 'xlsx') {
        exportLogsXlsx(fetchLogs($db, $filters), $meta, 'activity-log_' . $stamp . '.xlsx');
    } else {
        exportLogsCsv(fetchLogs($db, $filters), 'activity-log_' . $stamp . '.csv');
    }

    addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Exported Activity Log', 'superadmin',
        strtoupper($format) . ' · ' . number_format($total) . ' entries · ' . $meta['summary']);
}

/** Spreadsheet apps treat a leading = + - @ as a formula; keep log text as text. */
function logCsvCell($value): string {
    $text = logCleanText($value);
    return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
}

function exportLogsCsv(array $rows, string $filename): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // lets Excel read names like Peñaflorida correctly
    fputcsv($out, ['Date', 'Time', 'User', 'Role', 'Category', 'Action', 'Details']);
    $categories = logCategories();
    foreach ($rows as $row) {
        $ts = strtotime($row['created_at']);
        fputcsv($out, [
            date('Y-m-d', $ts),
            date('g:i A', $ts),
            logCsvCell($row['user']),
            logRoleLabel((string) $row['role']),
            $categories[logCategoryKey((string) $row['type'])]['label'],
            logCsvCell($row['action']),
            logCsvCell($row['details'] ?? ''),
        ]);
    }
    fclose($out);
}

function exportLogsXlsx(array $rows, array $meta, string $filename): void {
    $esc = static fn($text): string => htmlspecialchars(logCleanText($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $text = static fn(string $ref, $value, int $style): string => '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . $esc($value) . '</t></is></c>';
    $number = static fn(string $ref, $value, int $style): string => '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
    $categories = logCategories();
    $utc = new DateTimeZone('UTC');

    // Sheet 1: the log itself.
    $sheetRows = [
        '<row r="1" ht="26" customHeight="1">' . $text('A1', 'Activity Log Report', 1) . '</row>',
        '<row r="2">' . $text('A2', 'South City Homes Academy Inc. · Documate', 2) . '</row>',
        '<row r="3">' . $text('A3', 'Generated ' . $meta['generatedAt'] . ' by ' . $meta['generatedBy'], 2) . '</row>',
        '<row r="4">' . $text('A4', $meta['summary'] . ' · ' . number_format($meta['total']) . ' entries', 2) . '</row>',
    ];
    $headerCells = '';
    foreach (['Date & time', 'User', 'Role', 'Category', 'Action', 'Details'] as $index => $heading) {
        $headerCells .= $text(chr(65 + $index) . '6', $heading, 3);
    }
    $sheetRows[] = '<row r="6" ht="20" customHeight="1">' . $headerCells . '</row>';
    $rowNumber = 6;
    foreach ($rows as $index => $row) {
        $rowNumber++;
        $alt = $index % 2 === 1;
        // Excel stores date-times as days since 1900; the log's local time is written as-is.
        $serial = round((new DateTime($row['created_at'], $utc))->getTimestamp() / 86400 + 25569, 6);
        $sheetRows[] = '<row r="' . $rowNumber . '">'
            . $number("A$rowNumber", $serial, $alt ? 7 : 5)
            . $text("B$rowNumber", $row['user'], $alt ? 6 : 4)
            . $text("C$rowNumber", logRoleLabel((string) $row['role']), $alt ? 6 : 4)
            . $text("D$rowNumber", $categories[logCategoryKey((string) $row['type'])]['label'], $alt ? 6 : 4)
            . $text("E$rowNumber", $row['action'], $alt ? 6 : 4)
            . $text("F$rowNumber", $row['details'] ?? '', $alt ? 6 : 4)
            . '</row>';
    }
    $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:F' . max(6, $rowNumber) . '"/>'
        . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A7" sqref="A7"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols><col min="1" max="1" width="21" customWidth="1"/><col min="2" max="2" width="26" customWidth="1"/><col min="3" max="3" width="13" customWidth="1"/>'
        . '<col min="4" max="4" width="18" customWidth="1"/><col min="5" max="5" width="32" customWidth="1"/><col min="6" max="6" width="64" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . '<autoFilter ref="A6:F' . max(6, $rowNumber) . '"/>'
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '<headerFooter><oddFooter>&amp;L&amp;8Documate · Activity Log Report&amp;R&amp;8Page &amp;P of &amp;N</oddFooter></headerFooter>'
        . '</worksheet>';

    // Sheet 2: counts by category and by role.
    $summaryRows = [
        '<row r="1" ht="26" customHeight="1">' . $text('A1', 'Summary', 1) . '</row>',
        '<row r="2">' . $text('A2', $meta['summary'], 2) . '</row>',
        '<row r="4" ht="20" customHeight="1">' . $text('A4', 'Category', 3) . $text('B4', 'Entries', 3) . '</row>',
    ];
    $r = 4;
    foreach ($meta['breakdown']['categories'] as $key => $count) {
        $r++;
        $summaryRows[] = '<row r="' . $r . '">' . $text("A$r", $categories[$key]['label'], 4) . $number("B$r", (int) $count, 9) . '</row>';
    }
    $r++;
    $summaryRows[] = '<row r="' . $r . '">' . $text("A$r", 'Total', 8) . $number("B$r", (int) $meta['total'], 10) . '</row>';
    $r += 2;
    $summaryRows[] = '<row r="' . $r . '" ht="20" customHeight="1">' . $text("A$r", 'Role', 3) . $text("B$r", 'Entries', 3) . '</row>';
    foreach ($meta['breakdown']['roles'] as $role => $count) {
        $r++;
        $summaryRows[] = '<row r="' . $r . '">' . $text("A$r", logRoleLabel((string) $role), 4) . $number("B$r", (int) $count, 9) . '</row>';
    }
    $sheet2 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<dimension ref="A1:B' . $r . '"/>'
        . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols><col min="1" max="1" width="30" customWidth="1"/><col min="2" max="2" width="14" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $summaryRows) . '</sheetData>'
        . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
        . '</worksheet>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="mmm d, yyyy h:mm AM/PM"/></numFmts>'
        . '<fonts count="5">'
        . '<font><sz val="10"/><color rgb="FF3D0010"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="16"/><color rgb="FF800020"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><sz val="10"/><color rgb="FF7A5C62"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FF3D0010"/><name val="Calibri"/><family val="2"/></font>'
        . '</fonts>'
        . '<fills count="4">'
        . '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF800020"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF8F0"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left/><right/><top/><bottom style="thin"><color rgb="FFE8D5B7"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="11">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                                  // 0 default
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                                  // 1 title
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                                  // 2 muted
        . '<xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'                 // 3 header
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'                  // 4 cell
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>' // 5 date
        . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'     // 6 cell, banded
        . '<xf numFmtId="164" fontId="0" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>' // 7 date, banded
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'                                                                   // 8 bold
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                                                           // 9 number
        . '<xf numFmtId="3" fontId="4" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>'                                             // 10 bold number
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $lastRow = max(6, $rowNumber);
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<bookViews><workbookView/></bookViews>'
        . '<sheets><sheet name="Activity log" sheetId="1" r:id="rId1"/><sheet name="Summary" sheetId="2" r:id="rId2"/></sheets>'
        . '<definedNames>'
        . '<definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'Activity log\'!$A$6:$F$' . $lastRow . '</definedName>'
        . '<definedName name="_xlnm.Print_Titles" localSheetId="0">\'Activity log\'!$6:$6</definedName>'
        . '</definedNames>'
        . '</workbook>';

    $created = gmdate('Y-m-d\TH:i:s\Z');
    $parts = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>',
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>Activity Log Report</dc:title><dc:creator>' . $esc($meta['generatedBy']) . '</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:modified>'
            . '</cp:coreProperties>',
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Documate</Application></Properties>',
        'xl/workbook.xml' => $workbook,
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>',
        'xl/styles.xml' => $styles,
        'xl/worksheets/sheet1.xml' => $sheet1,
        'xl/worksheets/sheet2.xml' => $sheet2,
    ];

    $tmp = tempnam(sys_get_temp_dir(), 'logs');
    $zip = new ZipArchive();
    if ($tmp === false || $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('The Excel file could not be created.');
    }
    foreach ($parts as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
}

/** The PDF report's markup, kept apart from rendering so it can be previewed on its own. */
function logPdfHtml(array $rows, array $meta): string {
    $root = str_replace('\\', '/', dirname(__DIR__));
    $categories = logCategories();
    $h = static fn($text): string => htmlspecialchars(logCleanText($text), ENT_QUOTES, 'UTF-8');

    $summaryCells = '<td><div class="n">' . number_format($meta['total']) . '</div><div class="l">Total entries</div></td>';
    foreach ($meta['breakdown']['categories'] as $key => $count) {
        $summaryCells .= '<td><div class="n" style="color:' . $categories[$key]['fg'] . '">' . number_format($count) . '</div><div class="l">' . $h($categories[$key]['label']) . '</div></td>';
    }

    $body = '';
    $lastDay = null;
    foreach ($rows as $index => $row) {
        $ts = strtotime($row['created_at']);
        $day = date('Y-m-d', $ts);
        if ($day !== $lastDay) {
            $lastDay = $day;
            $body .= '<tr class="day"><td colspan="5">' . date('l, F j, Y', $ts) . '</td></tr>';
        }
        $category = $categories[logCategoryKey((string) $row['type'])];
        $body .= '<tr' . ($index % 2 ? ' class="alt"' : '') . '>'
            . '<td class="time">' . date('g:i A', $ts) . '</td>'
            . '<td><div class="user">' . $h($row['user']) . '</div><div class="muted">' . $h(logRoleLabel((string) $row['role'])) . '</div></td>'
            . '<td><span class="tag" style="background:' . $category['bg'] . ';color:' . $category['fg'] . '">' . $h($category['label']) . '</span></td>'
            . '<td class="action">' . $h($row['action']) . '</td>'
            . '<td class="details">' . ($row['details'] !== null && trim((string) $row['details']) !== '' ? $h($row['details']) : '<span class="muted">—</span>') . '</td>'
            . '</tr>';
    }
    if ($body === '') {
        $body = '<tr><td colspan="5" class="empty">No activity matches these filters.</td></tr>';
    }

    $note = $meta['shown'] < $meta['total']
        ? '<div class="note">This report lists the first ' . number_format($meta['shown']) . ' of ' . number_format($meta['total']) . ' matching entries in the chosen order. Narrow the filters or export to Excel for the complete log.</div>'
        : '';

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
        @page { margin: 30px 34px 46px 34px; }
        * { font-family: "DejaVu Sans", sans-serif; }
        body { margin: 0; font-size: 8px; color: #3D0010; }
        .header { width: 100%; border-collapse: collapse; }
        .header td { vertical-align: middle; padding: 0; }
        .seal { width: 40px; height: 40px; }
        .school { font-size: 11.5px; font-weight: bold; color: #800020; }
        .office { font-size: 7.5px; color: #7A5C62; margin-top: 2px; }
        .title { font-size: 16px; font-weight: bold; color: #3D0010; text-align: right; }
        .generated { font-size: 7.5px; color: #7A5C62; text-align: right; margin-top: 2px; }
        .rule { height: 3px; background: #800020; margin: 9px 0 10px; }
        .summary { width: 100%; border-collapse: separate; border-spacing: 4px 0; margin-left: -4px; margin-bottom: 8px; }
        .summary td { background: #FFF8F0; border: 1px solid #E8D5B7; padding: 5px 7px; width: 14%; }
        .summary .n { font-size: 13px; font-weight: bold; color: #3D0010; }
        .summary .l { font-size: 6.5px; color: #7A5C62; text-transform: uppercase; }
        .filters { font-size: 7.5px; color: #7A5C62; margin: 0 0 8px; }
        .filters strong { color: #3D0010; }
        table.log { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.log thead { display: table-header-group; }
        table.log th { background: #800020; color: #FFFFFF; font-size: 6.8px; font-weight: bold; text-transform: uppercase; text-align: left; padding: 5px 6px; }
        table.log td { padding: 4px 6px; border-bottom: 1px solid #F0E2CF; vertical-align: top; word-wrap: break-word; }
        table.log tr { page-break-inside: avoid; }
        table.log tr.alt td { background: #FFFCF8; }
        table.log tr.day td { background: #F5E6CC; color: #800020; font-weight: bold; font-size: 7.2px; padding: 3px 6px; border-bottom: 0; }
        .time { white-space: nowrap; color: #7A5C62; }
        .user { font-weight: bold; }
        .action { font-weight: bold; }
        .details { color: #5A4044; }
        .muted { color: #9B7A82; font-size: 7px; }
        .tag { font-size: 6.5px; font-weight: bold; padding: 1px 4px; }
        .empty { text-align: center; color: #9B7A82; padding: 20px; }
        .note { margin-top: 8px; font-size: 7.5px; color: #92400E; background: #FEF3C7; padding: 5px 7px; }
    </style></head><body>
      <table class="header"><tr>
        <td style="width:48px"><img class="seal" src="' . $root . '/assets/images/school-seal.png"></td>
        <td><div class="school">South City Homes Academy Inc.</div><div class="office">Documate · Document Request System</div></td>
        <td><div class="title">Activity Log Report</div><div class="generated">Generated ' . $h($meta['generatedAt']) . ' by ' . $h($meta['generatedBy']) . '</div></td>
      </tr></table>
      <div class="rule"></div>
      <table class="summary"><tr>' . $summaryCells . '</tr></table>
      <p class="filters"><strong>Filters:</strong> ' . $h($meta['summary']) . '</p>
      <table class="log">
        <thead><tr><th style="width:8%">Time</th><th style="width:16%">User</th><th style="width:12%">Category</th><th style="width:22%">Action</th><th style="width:42%">Details</th></tr></thead>
        <tbody>' . $body . '</tbody>
      </table>' . $note . '
    </body></html>';

    return $html;
}

function exportLogsPdf(array $rows, array $meta, string $filename): void {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $root = str_replace('\\', '/', dirname(__DIR__));
    $html = logPdfHtml($rows, $meta);

    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('chroot', $root);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();

    $canvas = $dompdf->getCanvas();
    $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
    $muted = [0.61, 0.48, 0.51];
    $canvas->page_text(34, $canvas->get_height() - 30, 'Documate · Activity Log Report · ' . $meta['summary'], $font, 7, $muted);
    $canvas->page_text($canvas->get_width() - 95, $canvas->get_height() - 30, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, $muted);

    $dompdf->stream($filename, ['Attachment' => true]);
}
