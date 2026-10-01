<?php
// ============================================================
//  Documate — Balance spreadsheet import helpers
// ============================================================
//  Shared by superadmin/requests.php and superadmin/balances.php.
//  Every upload keeps its own rows (balance_import_rows) so each
//  file can be read on its own; student_balances holds the current
//  balance per student, taken from the newest upload that lists them.
// ============================================================

const BALANCE_UPLOAD_MAX_BYTES = 10485760; // 10 MB

function normalizeBalanceValue($value): float {
  return (float) str_replace([',', '$', '₱', ' ', "\xC2\xA0"], '', trim((string) $value));
}

function normalizeBalanceName($value): string {
  $value = str_replace("\xC2\xA0", ' ', (string) $value);
  return strtolower(preg_replace('/\s+/', ' ', trim(preg_replace('/[^a-z0-9 ]/i', ' ', $value))));
}

function normalizeBalanceId($value): string {
  return strtolower(preg_replace('/[^a-z0-9]/i', '', trim((string) $value)));
}

/**
 * The payment plans the Accountant's sheet uses, in the order they appear.
 * The sheet only stores the letter; these are what the letters mean.
 */
function balancePlanLabels(): array {
  return ['A' => 'Cash', 'B' => 'Semestral', 'C' => 'Quarterly', 'D' => 'Monthly'];
}

/** "a", "Plan A", "A - Cash" all become "A". Anything unknown becomes "". */
function balanceCleanPlan($value): string {
  $value = strtoupper(trim((string) $value));
  if ($value === '') return '';
  if (preg_match('/\b([A-D])\b/', $value, $match)) return $match[1];
  return '';
}

/** "Grade 7- Amber" becomes "Grade 7 - Amber"; used as the class label. */
function balanceCleanSection($value): string {
  $value = trim(preg_replace('/\s+/', ' ', str_replace("\xC2\xA0", ' ', (string) $value)));
  $value = preg_replace('/\s*-\s*/', ' - ', $value);
  return mb_substr($value, 0, 60);
}

function normalizeBalanceHeader($value): string {
  $value = str_replace("\xC2\xA0", ' ', (string) $value);
  // Lowercase FIRST. Stripping with /[^a-z0-9]/ before lowercasing deletes
  // every capital letter, so "Amount Due" became "mountue" and no header
  // ever matched — the importer then fell back to guessing columns.
  return preg_replace('/[^a-z0-9]/', '', strtolower(trim($value)));
}

function readXlsxZipEntry(string $filePath, string $entryName): string|false {
  $data = file_get_contents($filePath);
  if ($data === false) return false;
  $end = strrpos($data, "\x50\x4b\x05\x06");
  if ($end === false) return false;
  $directoryOffset = unpack('V', substr($data, $end + 16, 4))[1];
  $entryCount = unpack('v', substr($data, $end + 10, 2))[1];
  $offset = $directoryOffset;
  for ($index = 0; $index < $entryCount; $index++) {
    if (substr($data, $offset, 4) !== "\x50\x4b\x01\x02") break;
    $compression = unpack('v', substr($data, $offset + 10, 2))[1];
    $compressedSize = unpack('V', substr($data, $offset + 20, 4))[1];
    $nameLength = unpack('v', substr($data, $offset + 28, 2))[1];
    $extraLength = unpack('v', substr($data, $offset + 30, 2))[1];
    $commentLength = unpack('v', substr($data, $offset + 32, 2))[1];
    $localOffset = unpack('V', substr($data, $offset + 42, 4))[1];
    $name = substr($data, $offset + 46, $nameLength);
    if ($name === $entryName) {
      $localNameLength = unpack('v', substr($data, $localOffset + 26, 2))[1];
      $localExtraLength = unpack('v', substr($data, $localOffset + 28, 2))[1];
      $contents = substr($data, $localOffset + 30 + $localNameLength + $localExtraLength, $compressedSize);
      if ($compression === 0) return $contents;
      if ($compression === 8) return gzinflate($contents);
      return false;
    }
    $offset += 46 + $nameLength + $extraLength + $commentLength;
  }
  return false;
}

/**
 * Every worksheet in the workbook, in the order Excel numbers them, each as a
 * list of rows. A school that keeps one sheet per class is read whole; a
 * workbook with a single sheet gives a single entry.
 */
function readXlsxBalanceSheets(string $filePath): array {
  $sharedStrings = [];
  $getEntry = static function (string $name) use ($filePath) {
    if (class_exists('ZipArchive')) {
      $zip = new ZipArchive();
      if ($zip->open($filePath) !== true) return false;
      $contents = $zip->getFromName($name);
      $zip->close();
      return $contents;
    }
    return readXlsxZipEntry($filePath, $name);
  };

  $sharedXml = $getEntry('xl/sharedStrings.xml');
  if ($sharedXml !== false) {
    $shared = simplexml_load_string($sharedXml);
    foreach ($shared->xpath('//*[local-name()="si"]') as $item) {
      $parts = $item->xpath('.//*[local-name()="t"]');
      $sharedStrings[] = implode('', array_map('strval', $parts));
    }
  }

  $sheets = [];
  // 60 covers a sheet per class for a whole school; missing numbers are skipped
  // rather than ending the loop, because Excel does not always number from 1.
  for ($sheetNumber = 1; $sheetNumber <= 60; $sheetNumber++) {
    $sheetXml = $getEntry('xl/worksheets/sheet' . $sheetNumber . '.xml');
    if ($sheetXml === false) continue;
    $sheet = simplexml_load_string($sheetXml);
    if (!$sheet) continue;

    $rows = [];
    foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $xmlRow) {
      $row = [];
      foreach ($xmlRow->xpath('./*[local-name()="c"]') as $cell) {
        $reference = (string) $cell['r'];
        preg_match('/([A-Z]+)[0-9]+/', $reference, $match);
        $column = 0;
        foreach (str_split($match[1] ?? '') as $letter) {
          $column = $column * 26 + ord($letter) - 64;
        }
        $value = (string) ($cell->v ?? '');
        if ((string) $cell['t'] === 's' && isset($sharedStrings[(int) $value])) {
          $value = $sharedStrings[(int) $value];
        } elseif ((string) $cell['t'] === 'inlineStr') {
          $parts = $cell->xpath('.//*[local-name()="t"]');
          $value = implode('', array_map('strval', $parts));
        }
        $row[$column - 1] = $value;
      }
      if ($row) {
        // Keep every value at its true column index. XLSX omits empty cells
        // entirely, so re-packing with array_values() would slide later
        // columns left — and by a different amount on each row, because the
        // header row and the data rows have blanks in different places.
        ksort($row);
        $width = max(array_keys($row)) + 1;
        $rows[] = array_replace(array_fill(0, $width, ''), $row);
      }
    }
    if ($rows) $sheets[] = $rows;
  }

  if (!$sheets) {
    throw new Exception('The Excel file does not contain a readable worksheet.');
  }
  return $sheets;
}

/** Every sheet of the file. A CSV is one sheet. */
function readBalanceSheets(string $filePath, string $extension): array {
  if ($extension === 'xlsx') {
    return readXlsxBalanceSheets($filePath);
  }
  if ($extension === 'csv') {
    $handle = fopen($filePath, 'r');
    if ($handle === false) throw new Exception('Unable to open the uploaded file.');
    $rows = [];
    while (($row = fgetcsv($handle)) !== false) $rows[] = $row;
    fclose($handle);
    return [$rows];
  }
  throw new Exception('Upload an Excel workbook (.xlsx) or CSV file.');
}

/** The first sheet on its own; kept for callers that only want one table. */
function readBalanceSpreadsheet(string $filePath, string $extension): array {
  return readBalanceSheets($filePath, $extension)[0] ?? [];
}

// ── Reading a sheet into student balances ────────────────────

/** Every LRN and student name the system already knows, for matching rows. */
function balanceKnownStudents(PDO $db): array {
  $names = [];
  $ids = [];
  foreach ($db->query("SELECT studentId, first_name, middle_name, last_name FROM users WHERE studentId IS NOT NULL AND studentId <> ''") as $account) {
    $studentId = $account['studentId'];
    $fullName = trim($account['first_name'] . ' ' . $account['middle_name'] . ' ' . $account['last_name']);
    $shortName = trim($account['first_name'] . ' ' . $account['last_name']);
    $names[normalizeBalanceName($fullName)] = $studentId;
    $names[normalizeBalanceName($shortName)] = $studentId;
    $names[normalizeBalanceName($account['last_name'] . ', ' . $account['first_name'])] = $studentId;
    $ids[normalizeBalanceId($studentId)] = $studentId;
  }
  foreach ($db->query("SELECT DISTINCT studentId, student FROM document_requests WHERE studentId IS NOT NULL AND studentId <> ''") as $requestStudent) {
    $names[normalizeBalanceName($requestStudent['student'])] = $requestStudent['studentId'];
    $ids[normalizeBalanceId($requestStudent['studentId'])] = $requestStudent['studentId'];
  }
  return ['names' => $names, 'ids' => $ids];
}

/**
 * Read one worksheet: find the header row and the LRN, name and balance
 * columns, then match every row to a student.
 *
 * Returns ['rows' => [[studentId, student_name, remaining_balance, plan, tuition_gross, section]], 'unmatched' => int].
 */
function parseBalanceRows(array $rows, array $knownStudents, array $knownIds): array {
  if (count($rows) < 2) throw new Exception('The spreadsheet must include a header row and at least one student.');

  $findColumn = static function (array $headers, array $names) {
    foreach ($names as $name) {
      $index = array_search($name, $headers, true);
      if ($index !== false) return $index;
    }
    foreach ($headers as $index => $header) {
      foreach ($names as $name) {
        if ($name !== '' && strpos($header, $name) !== false) return $index;
      }
    }
    return false;
  };
  $studentIdNames = ['studentid', 'studentnumber', 'studentno', 'idnumber', 'idno', 'lrn', 'id'];
  $planNames = ['plan', 'paymentplan', 'modeofpayment', 'payplan'];
  $grossNames = ['tuitionfeegross', 'grosstuitionfee', 'tuitiongross', 'grosstuition', 'totaltuitionfee'];
  $studentNameNames = ['studentname', 'fullname', 'learnername', 'accountname', 'name'];
  $balanceNames = ['remainingbalance', 'outstandingbalance', 'accountbalance', 'totalbalance', 'balancedue', 'amountdue', 'dueamount', 'totaldue', 'tuitionbalance', 'unpaidbalance', 'balance', 'amount'];
  $headerRowIndex = 0;
  $bestScore = -1;
  $headers = [];
  foreach (array_slice($rows, 0, 10) as $index => $candidateRow) {
    $candidateHeaders = array_map('normalizeBalanceHeader', $candidateRow);
    $candidateIdIdx = $findColumn($candidateHeaders, $studentIdNames);
    $candidateNameIdx = $findColumn($candidateHeaders, $studentNameNames);
    $candidateBalanceIdx = $findColumn($candidateHeaders, $balanceNames);
    $score = ($candidateBalanceIdx !== false ? 2 : 0) + ($candidateIdIdx !== false || $candidateNameIdx !== false ? 1 : 0);
    if ($score > $bestScore) {
      $bestScore = $score;
      $headerRowIndex = $index;
      $headers = $candidateHeaders;
    }
    if ($score === 3) break;
  }
  $rows = array_slice($rows, $headerRowIndex + 1);
  $studentIdIdx = $findColumn($headers, $studentIdNames);
  $studentNameIdx = $findColumn($headers, $studentNameNames);
  $balanceIdx = $findColumn($headers, $balanceNames);
  // Extras the Accountant's sheet carries: the payment plan letter and the
  // gross tuition. Both are optional; a sheet without them still imports.
  $planIdx = $findColumn($headers, $planNames);
  $grossIdx = $findColumn($headers, $grossNames);

  // Prefer an explicitly labeled amount column over numeric-column inference.
  foreach (['remainingbalance', 'amountdue', 'balance', 'amount'] as $explicitBalanceHeader) {
    $explicitIndex = array_search($explicitBalanceHeader, $headers, true);
    if ($explicitIndex !== false) {
      $balanceIdx = $explicitIndex;
      break;
    }
  }

  // Some accounting exports use generic headings. Infer missing columns from their values.
  $columnCount = count($headers);
  if ($balanceIdx === false) {
    $numericScores = array_fill(0, $columnCount, 0);
    foreach (array_slice($rows, 0, 25) as $row) {
      for ($column = 0; $column < $columnCount; $column++) {
        $value = trim((string) ($row[$column] ?? ''));
        if ($value !== '' && is_numeric(str_replace([',', '$', '₱', ' '], '', $value))) $numericScores[$column]++;
      }
    }
    arsort($numericScores);
    $balanceIdx = array_key_first($numericScores);
    if ($balanceIdx !== null && $numericScores[$balanceIdx] === 0) $balanceIdx = false;
  }
  if ($studentNameIdx === false) {
    $textScores = array_fill(0, $columnCount, 0);
    foreach (array_slice($rows, 0, 25) as $row) {
      for ($column = 0; $column < $columnCount; $column++) {
        if ($column === $balanceIdx || $column === $studentIdIdx) continue;
        $value = trim((string) ($row[$column] ?? ''));
        if ($value !== '' && !is_numeric($value) && strlen($value) > 3) $textScores[$column]++;
      }
    }
    arsort($textScores);
    $studentNameIdx = array_key_first($textScores);
    if ($studentNameIdx !== null && $textScores[$studentNameIdx] === 0) $studentNameIdx = false;
  }
  if ($balanceIdx === false || ($studentIdIdx === false && $studentNameIdx === false)) {
    throw new Exception('The spreadsheet needs a balance column and either studentId or student name.');
  }

  $parsed = [];
  $unmatched = 0;
  $section = '';
  foreach ($rows as $row) {
    if (trim(implode('', array_map('strval', $row))) === '') continue; // blank spacer row
    $studentId = $studentIdIdx !== false ? trim((string) ($row[$studentIdIdx] ?? '')) : '';
    $studentName = $studentNameIdx !== false ? trim((string) ($row[$studentNameIdx] ?? '')) : '';

    // The sheet is grouped by class: a line such as "Grade 7- Amber" carries
    // only that text, and each group ends with its own "Total" line. Neither
    // is a student, so one becomes the section label and the other is skipped.
    $filled = array_filter($row, static fn($value) => trim((string) $value) !== '');
    $label = $studentName !== '' ? $studentName : trim((string) reset($filled));
    if (count($filled) <= 2 && $label !== '' && !preg_match('/^\d{5,}/', $label)) {
      if (!preg_match('/^(total|sub\s*total|grand\s*total)\b/i', $label)) {
        $section = balanceCleanSection($label);
      }
      continue;
    }
    if ($studentId === '' && $studentName !== '' && preg_match('/^([0-9][0-9-]{5,})\s+(.+)$/u', str_replace("\xC2\xA0", ' ', $studentName), $nameParts)) {
      $studentId = $knownIds[normalizeBalanceId($nameParts[1])] ?? $nameParts[1];
      $studentName = trim($nameParts[2]);
    }
    if ($studentId !== '') $studentId = $knownIds[normalizeBalanceId($studentId)] ?? $studentId;
    if ($studentId === '' && $studentName !== '') $studentId = $knownStudents[normalizeBalanceName($studentName)] ?? '';
    if ($studentId === '') { $unmatched++; continue; }
    // A student listed twice in one sheet keeps the last row, as the ledger always did.
    $parsed[mb_strtolower($studentId)] = [
      'studentId' => $studentId,
      'student_name' => $studentName,
      'remaining_balance' => normalizeBalanceValue($row[$balanceIdx] ?? 0),
      'plan' => $planIdx !== false ? balanceCleanPlan($row[$planIdx] ?? '') : '',
      'tuition_gross' => $grossIdx !== false ? normalizeBalanceValue($row[$grossIdx] ?? 0) : 0.0,
      'section' => $section,
    ];
  }

  return ['rows' => array_values($parsed), 'unmatched' => $unmatched];
}

/**
 * Read a whole workbook. Every worksheet is read, so a file with one sheet per
 * class imports every class; a sheet that is not a student list (a cover page,
 * a summary) is skipped instead of stopping the import. When the same student
 * appears on more than one sheet the later sheet wins, as it does within a sheet.
 */
function parseBalanceSheet(PDO $db, string $filePath, string $extension): array {
  $sheets = readBalanceSheets($filePath, $extension);
  $known = balanceKnownStudents($db);

  $rows = [];
  $unmatched = 0;
  $readable = 0;
  $lastError = null;

  foreach ($sheets as $sheetRows) {
    try {
      $parsed = parseBalanceRows($sheetRows, $known['names'], $known['ids']);
    } catch (Exception $e) {
      $lastError = $e;           // not a student list; try the next sheet
      continue;
    }
    $readable++;
    $unmatched += $parsed['unmatched'];
    foreach ($parsed['rows'] as $row) {
      $rows[mb_strtolower($row['studentId'])] = $row;
    }
  }

  if ($readable === 0) {
    throw $lastError ?: new Exception('The spreadsheet must include a header row and at least one student.');
  }

  return ['rows' => array_values($rows), 'unmatched' => $unmatched, 'sheets' => $readable];
}

/** "SY 2025-2026", "2025_2026", "2025-26" in a file name become "2025-2026". */
function detectBalanceSchoolYear(string $filename): ?string {
  if (preg_match('/(20\d{2})\s*(?:-|–|—|_|\/|to|\s)\s*(20\d{2}|\d{2})(?!\d)/iu', $filename, $match)) {
    $start = (int) $match[1];
    $end = strlen($match[2]) === 2 ? (int) (substr($match[1], 0, 2) . $match[2]) : (int) $match[2];
    if ($end === $start + 1) return $start . '-' . $end;
  }
  return null;
}

/** "Balances SY 2025 (2).xlsx" and "Balances SY 2025.xlsx" share the name "Balances SY 2025". */
function balanceFileBaseName(string $filename): string {
  $base = preg_replace('/\.(xlsx|csv)$/i', '', trim($filename));
  $base = preg_replace('/(\s*-\s*copy|\s*\(\d+\))+$/i', '', $base);
  return trim(preg_replace('/\s+/', ' ', $base)) ?: $filename;
}

// ── Storage ───────────────────────────────────────────────────

function balanceUploadDirectory(): string {
  return dirname(__DIR__) . '/superadmin/uploads/balances';
}

function ensureBalanceStorage(PDO $db): void {
  static $ready = false;
  if ($ready) return;
  $ready = true;

  $db->exec("CREATE TABLE IF NOT EXISTS student_balances (
    studentId VARCHAR(20) PRIMARY KEY,
    student_name VARCHAR(255),
    remaining_balance DECIMAL(10, 2) DEFAULT 0.00,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
  )");
  $db->exec("CREATE TABLE IF NOT EXISTS balance_imports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    original_filename VARCHAR(255) NOT NULL,
    stored_filename VARCHAR(255) NOT NULL,
    rows_updated INT NOT NULL DEFAULT 0,
    uploaded_by INT NULL,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
  )");
  ensureBalanceImportColumn($db);

  $columns = $db->query('SHOW COLUMNS FROM balance_imports')->fetchAll(PDO::FETCH_COLUMN);
  if (!in_array('file_hash', $columns, true))      $db->exec('ALTER TABLE balance_imports ADD COLUMN file_hash CHAR(64) NULL, ADD INDEX idx_balance_imports_hash (file_hash)');
  if (!in_array('school_year', $columns, true))    $db->exec('ALTER TABLE balance_imports ADD COLUMN school_year VARCHAR(20) NULL');
  if (!in_array('unmatched_rows', $columns, true)) $db->exec('ALTER TABLE balance_imports ADD COLUMN unmatched_rows INT NOT NULL DEFAULT 0');
  if (!in_array('rows_stored', $columns, true))    $db->exec('ALTER TABLE balance_imports ADD COLUMN rows_stored TINYINT(1) NOT NULL DEFAULT 0');

  $db->exec("CREATE TABLE IF NOT EXISTS balance_import_rows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    import_id INT NOT NULL,
    studentId VARCHAR(20) NOT NULL,
    student_name VARCHAR(255) NULL,
    remaining_balance DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    UNIQUE KEY uniq_balance_import_row (import_id, studentId),
    INDEX idx_balance_import_rows_student (studentId)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

  // The plan letter, the gross tuition and the class the sheet groups students
  // under. Older installs get them added here.
  foreach (['student_balances', 'balance_import_rows'] as $table) {
    $existing = $db->query('SHOW COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('plan', $existing, true))          $db->exec("ALTER TABLE $table ADD COLUMN plan VARCHAR(4) NULL");
    if (!in_array('tuition_gross', $existing, true)) $db->exec("ALTER TABLE $table ADD COLUMN tuition_gross DECIMAL(10, 2) NULL");
    if (!in_array('section', $existing, true))       $db->exec("ALTER TABLE $table ADD COLUMN section VARCHAR(60) NULL");
  }

  backfillBalanceImportRows($db);
  rereadBalanceFilesForDetails($db);
}

/**
 * Files imported before the plan, gross tuition and class were read are gone
 * through once more, so the ledger shows them without asking for a re-upload.
 * Oldest file first, so the newest upload still wins for each student.
 */
function rereadBalanceFilesForDetails(PDO $db): void {
  try {
    $done = $db->query("SELECT value FROM system_settings WHERE name = 'balance_detail_version'")->fetchColumn();
  } catch (Throwable $e) {
    return; // settings table not ready yet; try again on the next page load
  }
  if ((int) $done >= 1) return;

  foreach ($db->query('SELECT id, stored_filename FROM balance_imports ORDER BY uploaded_at ASC, id ASC') as $import) {
    $path = balanceUploadDirectory() . '/' . basename($import['stored_filename']);
    if (!is_file($path)) continue;
    try {
      $parsed = parseBalanceSheet($db, $path, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
      saveBalanceImportRows($db, (int) $import['id'], $parsed['rows']);
      applyBalanceRowsToLedger($db, (int) $import['id'], $parsed['rows']);
    } catch (Throwable $e) {
      error_log('Balance re-read for import ' . $import['id'] . ': ' . $e->getMessage());
    }
  }

  $db->prepare("INSERT INTO system_settings (name, value) VALUES ('balance_detail_version', '1')
                ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute();
}

/** Files uploaded before per-file rows existed are read once from disk. */
function backfillBalanceImportRows(PDO $db): void {
  $pending = $db->query('SELECT id, original_filename, stored_filename FROM balance_imports WHERE rows_stored = 0 ORDER BY uploaded_at ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
  if (!$pending) return;

  foreach ($pending as $import) {
    $path = balanceUploadDirectory() . '/' . basename($import['stored_filename']);
    $hash = is_file($path) ? hash_file('sha256', $path) : null;
    $unmatched = 0;
    if (is_file($path)) {
      try {
        $parsed = parseBalanceSheet($db, $path, strtolower(pathinfo($import['stored_filename'], PATHINFO_EXTENSION)));
        saveBalanceImportRows($db, (int) $import['id'], $parsed['rows']);
        $unmatched = $parsed['unmatched'];
      } catch (Throwable $e) {
        error_log('Balance backfill for import ' . $import['id'] . ': ' . $e->getMessage());
      }
    }
    $db->prepare('UPDATE balance_imports SET file_hash = ?, school_year = ?, unmatched_rows = ?, rows_stored = 1 WHERE id = ?')
       ->execute([$hash, detectBalanceSchoolYear($import['original_filename']), $unmatched, $import['id']]);
  }

  // Current balances with no source file point at the newest file that lists the same amount.
  $db->exec("UPDATE student_balances sb
    JOIN (
      SELECT r.studentId, r.import_id, r.remaining_balance
      FROM balance_import_rows r
      JOIN balance_imports i ON i.id = r.import_id
      WHERE NOT EXISTS (
        SELECT 1 FROM balance_import_rows r2
        JOIN balance_imports i2 ON i2.id = r2.import_id
        WHERE r2.studentId = r.studentId
          AND (i2.uploaded_at > i.uploaded_at OR (i2.uploaded_at = i.uploaded_at AND i2.id > i.id))
      )
    ) latest ON latest.studentId = sb.studentId
    SET sb.import_id = latest.import_id, sb.updated_at = sb.updated_at
    WHERE sb.import_id IS NULL AND latest.remaining_balance = sb.remaining_balance");
}

function saveBalanceImportRows(PDO $db, int $importId, array $rows): void {
  $db->prepare('DELETE FROM balance_import_rows WHERE import_id = ?')->execute([$importId]);
  $stmt = $db->prepare('INSERT INTO balance_import_rows (import_id, studentId, student_name, remaining_balance, plan, tuition_gross, section) VALUES (?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE student_name = VALUES(student_name), remaining_balance = VALUES(remaining_balance),
      plan = VALUES(plan), tuition_gross = VALUES(tuition_gross), section = VALUES(section)');
  foreach ($rows as $row) {
    $stmt->execute([
      $importId, $row['studentId'], $row['student_name'], $row['remaining_balance'],
      ($row['plan'] ?? '') !== '' ? $row['plan'] : null,
      !empty($row['tuition_gross']) ? $row['tuition_gross'] : null,
      ($row['section'] ?? '') !== '' ? $row['section'] : null,
    ]);
  }
}

function applyBalanceRowsToLedger(PDO $db, int $importId, array $rows): void {
  $stmt = $db->prepare('INSERT INTO student_balances (studentId, student_name, remaining_balance, import_id, plan, tuition_gross, section) VALUES (?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE student_name = VALUES(student_name), remaining_balance = VALUES(remaining_balance), import_id = VALUES(import_id),
      plan = VALUES(plan), tuition_gross = VALUES(tuition_gross), section = VALUES(section)');
  foreach ($rows as $row) {
    $stmt->execute([
      $row['studentId'], $row['student_name'], $row['remaining_balance'], $importId,
      ($row['plan'] ?? '') !== '' ? $row['plan'] : null,
      !empty($row['tuition_gross']) ? $row['tuition_gross'] : null,
      ($row['section'] ?? '') !== '' ? $row['section'] : null,
    ]);
  }
}

/**
 * Read, store and apply a balance file. The sheet is parsed before anything is
 * saved, so a file that cannot be read leaves no trace.
 */
function importBalanceFile(PDO $db, string $sourcePath, bool $isUploadedFile, string $originalName, string $hash, ?int $userId): array {
  $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
  $parsed = parseBalanceSheet($db, $sourcePath, $extension);
  if (!$parsed['rows']) {
    throw new Exception('No student in the file could be matched by LRN or name.');
  }

  $directory = balanceUploadDirectory();
  if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
    throw new Exception('The uploaded file could not be stored.');
  }
  $storedFilename = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
  $target = $directory . '/' . $storedFilename;
  $moved = $isUploadedFile ? move_uploaded_file($sourcePath, $target) : rename($sourcePath, $target);
  if (!$moved) throw new Exception('The uploaded file could not be stored.');

  $db->beginTransaction();
  try {
    $db->prepare('INSERT INTO balance_imports (original_filename, stored_filename, rows_updated, unmatched_rows, uploaded_by, file_hash, school_year, rows_stored)
                  VALUES (?, ?, ?, ?, ?, ?, ?, 1)')
       ->execute([$originalName, $storedFilename, count($parsed['rows']), $parsed['unmatched'], $userId, $hash, detectBalanceSchoolYear($originalName)]);
    $importId = (int) $db->lastInsertId();
    saveBalanceImportRows($db, $importId, $parsed['rows']);
    applyBalanceRowsToLedger($db, $importId, $parsed['rows']);
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    if (is_file($target)) unlink($target);
    throw $e;
  }

  return ['import_id' => $importId, 'updated' => count($parsed['rows']), 'unmatched' => $parsed['unmatched']];
}

/** Re-apply a stored file's balances and make it the latest upload. Returns the number of students updated. */
function refreshBalanceImport(PDO $db, int $importId, ?int $userId): int {
  $stmt = $db->prepare('SELECT studentId, student_name, remaining_balance, plan, tuition_gross, section FROM balance_import_rows WHERE import_id = ?');
  $stmt->execute([$importId]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  if (!$rows) return 0;

  $db->beginTransaction();
  try {
    applyBalanceRowsToLedger($db, $importId, $rows);
    $db->prepare('UPDATE balance_imports SET uploaded_at = NOW(), uploaded_by = ? WHERE id = ?')->execute([$userId, $importId]);
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }
  return count($rows);
}

/**
 * Delete a file and its rows. A student whose current balance came from it falls
 * back to the newest remaining file that lists them, or has no balance on file.
 * Returns the deleted file's name, or null when it no longer exists.
 */
function deleteBalanceImport(PDO $db, int $importId): ?string {
  $stmt = $db->prepare('SELECT original_filename, stored_filename FROM balance_imports WHERE id = ?');
  $stmt->execute([$importId]);
  $import = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$import) return null;

  $db->beginTransaction();
  try {
    $db->prepare('DELETE FROM balance_import_rows WHERE import_id = ?')->execute([$importId]);
    $db->prepare('DELETE FROM balance_imports WHERE id = ?')->execute([$importId]);

    $ledger = $db->prepare('SELECT studentId FROM student_balances WHERE import_id = ?');
    $ledger->execute([$importId]);
    $fallback = $db->prepare('SELECT r.student_name, r.remaining_balance, r.import_id, r.plan, r.tuition_gross, r.section
      FROM balance_import_rows r JOIN balance_imports i ON i.id = r.import_id
      WHERE r.studentId = ? ORDER BY i.uploaded_at DESC, i.id DESC LIMIT 1');
    $restore = $db->prepare('UPDATE student_balances SET student_name = ?, remaining_balance = ?, import_id = ?, plan = ?, tuition_gross = ?, section = ? WHERE studentId = ?');
    $remove = $db->prepare('DELETE FROM student_balances WHERE studentId = ?');
    foreach ($ledger->fetchAll(PDO::FETCH_COLUMN) as $studentId) {
      $fallback->execute([$studentId]);
      $previous = $fallback->fetch(PDO::FETCH_ASSOC);
      if ($previous) {
        $restore->execute([
          $previous['student_name'], $previous['remaining_balance'], $previous['import_id'],
          $previous['plan'], $previous['tuition_gross'], $previous['section'], $studentId,
        ]);
      } else {
        $remove->execute([$studentId]);
      }
    }
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }

  $path = balanceUploadDirectory() . '/' . basename($import['stored_filename']);
  if (is_file($path)) unlink($path);
  return $import['original_filename'];
}

// ── Upload requests (shared by both Accountant pages) ────────

function balancePendingDirectory(): string {
  return balanceUploadDirectory() . '/pending';
}

function cleanupPendingBalanceFiles(): void {
  foreach (glob(balancePendingDirectory() . '/*') ?: [] as $file) {
    if (is_file($file) && filemtime($file) < time() - 86400) unlink($file);
  }
}

function balanceUploadErrorMessage(int $code): string {
  return match ($code) {
    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows.',
    UPLOAD_ERR_NO_FILE => 'Choose a balance file first.',
    UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
    default => 'The file could not be uploaded (error ' . $code . ').',
  };
}

/**
 * Handles the upload form and the "already uploaded" decision, then redirects
 * back to $returnPage. Does nothing for other requests.
 */
function handleBalanceUploadRequest(PDO $db, array $user, string $returnPage): void {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
  if (isset($_POST['balance_duplicate_action'])) {
    handleBalanceDuplicateDecision($db, $user, $returnPage);
  }
  if (!isset($_FILES['balance_file'])) return;

  ensureBalanceStorage($db);
  cleanupPendingBalanceFiles();
  $userId = isset($user['id']) ? (int) $user['id'] : null;

  try {
    $file = $_FILES['balance_file'];
    if ((int) $file['error'] !== UPLOAD_ERR_OK) throw new Exception(balanceUploadErrorMessage((int) $file['error']));
    if ((int) $file['size'] > BALANCE_UPLOAD_MAX_BYTES) throw new Exception('The file is larger than 10 MB.');
    $name = basename((string) $file['name']);
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($extension, ['xlsx', 'csv'], true)) throw new Exception('Upload an Excel workbook (.xlsx) or CSV file.');
    $hash = hash_file('sha256', $file['tmp_name']);

    // The same contents count as the same file whatever it is called; otherwise match by name.
    $match = $db->prepare('SELECT id, original_filename, uploaded_at, rows_updated, file_hash FROM balance_imports WHERE file_hash = ? ORDER BY uploaded_at DESC, id DESC LIMIT 1');
    $match->execute([$hash]);
    $existing = $match->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
      $match = $db->prepare('SELECT id, original_filename, uploaded_at, rows_updated, file_hash FROM balance_imports WHERE original_filename = ? ORDER BY uploaded_at DESC, id DESC LIMIT 1');
      $match->execute([$name]);
      $existing = $match->fetch(PDO::FETCH_ASSOC);
    }

    if ($existing) {
      // Hold the upload so the accountant can decide without choosing the file again.
      $directory = balancePendingDirectory();
      if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new Exception('The uploaded file could not be stored.');
      }
      $token = bin2hex(random_bytes(16));
      if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $token . '.' . $extension)) {
        throw new Exception('The uploaded file could not be stored.');
      }
      $_SESSION['balance_pending'] = [
        'token' => $token,
        'extension' => $extension,
        'name' => $name,
        'hash' => $hash,
        'identical' => $existing['file_hash'] === $hash,
        'match_id' => (int) $existing['id'],
        'match_name' => $existing['original_filename'],
        'match_uploaded_at' => $existing['uploaded_at'],
        'match_rows' => (int) $existing['rows_updated'],
      ];
      header('Location: ' . $returnPage . '?duplicate=1');
      exit;
    }

    $result = importBalanceFile($db, $file['tmp_name'], true, $name, $hash, $userId);
    addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Uploaded Balance File', 'accountant', $name);
    $_SESSION['message'] = 'Imported ' . $result['updated'] . ' student balances from ' . $name
      . ($result['unmatched'] ? '; ' . $result['unmatched'] . ' rows could not be matched.' : '.');
    $_SESSION['message_type'] = 'success';
  } catch (Throwable $e) {
    $_SESSION['message'] = 'Error importing balances: ' . $e->getMessage();
    $_SESSION['message_type'] = 'error';
  }
  header('Location: ' . $returnPage);
  exit;
}

function handleBalanceDuplicateDecision(PDO $db, array $user, string $returnPage): void {
  $pending = $_SESSION['balance_pending'] ?? null;
  unset($_SESSION['balance_pending']);
  $action = (string) $_POST['balance_duplicate_action'];
  $userId = isset($user['id']) ? (int) $user['id'] : null;

  if (!is_array($pending) || !hash_equals((string) $pending['token'], (string) ($_POST['pending_token'] ?? ''))) {
    $_SESSION['message'] = 'That upload has expired. Please upload the file again.';
    $_SESSION['message_type'] = 'error';
    header('Location: ' . $returnPage);
    exit;
  }

  $path = balancePendingDirectory() . '/' . $pending['token'] . '.' . $pending['extension'];
  $identical = !empty($pending['identical']);
  try {
    ensureBalanceStorage($db);
    if ($action !== 'cancel' && !is_file($path)) {
      throw new Exception('That upload has expired. Please upload the file again.');
    }

    if ($action === 'update' && $identical) {
      $count = refreshBalanceImport($db, (int) $pending['match_id'], $userId);
      if ($count === 0) {
        // The earlier copy has nothing stored to re-apply, so this upload takes its place.
        $action = 'replace';
      } else {
        unlink($path);
        addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Updated Balance File', 'accountant', $pending['match_name']);
        $_SESSION['message'] = 'Updated ' . $count . ' student balances from ' . $pending['match_name'] . '. It is now the latest upload.';
        $_SESSION['message_type'] = 'success';
      }
    }

    if ($action === 'replace') {
      $result = importBalanceFile($db, $path, false, $pending['name'], $pending['hash'], $userId);
      deleteBalanceImport($db, (int) $pending['match_id']);
      addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Replaced Balance File', 'accountant', $pending['match_name'] . ' → ' . $pending['name']);
      $_SESSION['message'] = 'Replaced ' . $pending['match_name'] . ' and imported ' . $result['updated'] . ' student balances'
        . ($result['unmatched'] ? '; ' . $result['unmatched'] . ' rows could not be matched.' : '.');
      $_SESSION['message_type'] = 'success';
    } elseif ($action === 'keep' && !$identical) {
      $result = importBalanceFile($db, $path, false, $pending['name'], $pending['hash'], $userId);
      addLog($db, $user['name'] ?? '', $user['role'] ?? '', 'Uploaded Balance File', 'accountant', $pending['name'] . ' (kept both)');
      $_SESSION['message'] = 'Saved as a separate file and imported ' . $result['updated'] . ' student balances.';
      $_SESSION['message_type'] = 'success';
    } elseif ($action !== 'update') {
      if (is_file($path)) unlink($path);
      $_SESSION['message'] = 'Upload cancelled. Nothing was changed.';
      $_SESSION['message_type'] = 'info';
    }
  } catch (Throwable $e) {
    if (is_file($path)) unlink($path);
    $_SESSION['message'] = 'Error importing balances: ' . $e->getMessage();
    $_SESSION['message_type'] = 'error';
  }
  header('Location: ' . $returnPage);
  exit;
}

/** Upload modal plus, after a matching upload, the replace/update decision. */
function renderBalanceUploadModals(string $formAction): void {
  $pending = (!empty($_GET['duplicate']) && !empty($_SESSION['balance_pending']) && is_array($_SESSION['balance_pending']))
    ? $_SESSION['balance_pending'] : null;
  ?>
<div id="upload-modal" class="modal-overlay hidden">
  <div class="modal-box modal-box-lg">
    <form method="POST" action="<?= htmlspecialchars($formAction) ?>" enctype="multipart/form-data" class="flex flex-col min-h-0 flex-1" onsubmit="return balanceFileChosen();">
      <div class="modal-head">
        <h3 class="font-bold text-base" style="color:var(--ink)">Upload Student Balances</h3>
        <button type="button" onclick="closeModal('upload-modal')" aria-label="Close">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>

      <div class="modal-body">
        <?= csrfField() ?>
        <div class="rounded-2xl border bg-white p-4" style="border-color:#E8D5B7">
          <div class="flex flex-col items-center justify-center gap-1 py-2">
            <button type="button" onclick="document.getElementById('balance-file-input').click()"
                    class="inline-flex items-center gap-2 rounded-full bg-[#F5F5F5] px-4 py-2 text-sm font-semibold text-[var(--ink)]">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 5 17 10"/><line x1="12" y1="5" x2="12" y2="19"/></svg>
              Choose file
            </button>
            <p class="text-xs mt-1" style="color:#9B7A82">Excel workbook (.xlsx) or CSV &middot; max 10 MB</p>
          </div>
          <input type="file" name="balance_file" id="balance-file-input" accept=".xlsx,.csv" required class="hidden" onchange="showBalanceFile(this)">

          <div id="balance-file-card" class="mt-3 hidden rounded-2xl border p-3" style="border-color:#E8D5B7;background:#FFF8F0">
            <div class="flex items-center gap-3">
              <div class="h-12 w-12 flex-shrink-0 rounded-xl flex items-center justify-center" style="background:#F5E6CC;color:var(--brand)">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg>
              </div>
              <div class="min-w-0 flex-1">
                <p id="balance-file-name" class="text-sm font-semibold text-[var(--ink)] filename-text"></p>
                <p id="balance-file-size" class="text-xs" style="color:#7A5C62"></p>
              </div>
              <button type="button" onclick="clearBalanceFile()" aria-label="Remove file"
                      class="inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full" style="background:#F5F5F5;color:var(--brand)">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/></svg>
              </button>
            </div>
          </div>
        </div>

        <div class="mt-4 rounded-xl border p-3 text-xs" style="border-color:#E8D5B7;background:#FFF8F0">
          <p class="font-semibold mb-1.5" style="color:var(--ink)">The sheet needs</p>
          <ul class="space-y-1" style="color:#7A5C62">
            <li>&bull; An <strong>LRN</strong> or <strong>student name</strong> column to match the account</li>
            <li>&bull; A balance column &mdash; <strong>Amount Due</strong>, <strong>Balance</strong> or similar</li>
          </ul>
          <p class="mt-2" style="color:#9B7A82">Title rows above the table are skipped. Put the school year in the file name (for example <strong>Balances SY 2025-2026.xlsx</strong>) to group files by school year.</p>
        </div>
      </div>

      <div class="modal-foot">
        <button type="button" onclick="closeModal('upload-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-primary flex-1 justify-center">Upload &amp; Update</button>
      </div>
    </form>
  </div>
</div>

<?php if ($pending):
    $identical = !empty($pending['identical']);
    $matchDate = date('M j, Y \a\t g:i A', strtotime($pending['match_uploaded_at']));
?>
<div id="duplicate-modal" class="modal-overlay">
  <div class="modal-box">
    <form method="POST" action="<?= htmlspecialchars($formAction) ?>">
      <?= csrfField() ?>
      <input type="hidden" name="pending_token" value="<?= htmlspecialchars($pending['token']) ?>">
      <div class="bu-dup-head">
        <span class="bu-dup-icon" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#92400E" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><line x1="12" y1="12" x2="12" y2="15"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
        </span>
        <?php if ($identical): ?>
        <h3 class="bu-dup-title">This file was already uploaded</h3>
        <p class="bu-dup-text">
          <strong><?= htmlspecialchars($pending['name']) ?></strong> has exactly the same contents as
          <strong><?= htmlspecialchars($pending['match_name']) ?></strong>, uploaded <?= htmlspecialchars($matchDate) ?>
          with <?= number_format((int) $pending['match_rows']) ?> records.
        </p>
        <?php else: ?>
        <h3 class="bu-dup-title">A file with this name already exists</h3>
        <p class="bu-dup-text">
          <strong><?= htmlspecialchars($pending['match_name']) ?></strong> was uploaded <?= htmlspecialchars($matchDate) ?>,
          but the file you chose has different contents.
        </p>
        <?php endif; ?>
      </div>

      <div class="bu-options">
        <?php if ($identical): ?>
        <button type="submit" name="balance_duplicate_action" value="update" class="bu-option">
          <span class="bu-option-title">Update the existing file</span>
          <span class="bu-option-text">Keep the file already on record, apply its balances again and mark it as the latest upload.</span>
        </button>
        <button type="submit" name="balance_duplicate_action" value="replace" class="bu-option">
          <span class="bu-option-title">Replace the existing file</span>
          <span class="bu-option-text">Delete the earlier copy and store this upload in its place.</span>
        </button>
        <?php else: ?>
        <button type="submit" name="balance_duplicate_action" value="replace" class="bu-option">
          <span class="bu-option-title">Replace the old version</span>
          <span class="bu-option-text">Delete the earlier file. Student balances come from this upload.</span>
        </button>
        <button type="submit" name="balance_duplicate_action" value="keep" class="bu-option">
          <span class="bu-option-title">Keep both files</span>
          <span class="bu-option-text">Store this upload as a separate file. Student balances come from this upload.</span>
        </button>
        <?php endif; ?>
      </div>

      <button type="submit" name="balance_duplicate_action" value="cancel" class="btn-outline w-full justify-center">Cancel upload</button>
    </form>
  </div>
</div>
<?php endif; ?>

<style>
  .bu-dup-head { text-align:center; }
  .bu-dup-icon { width:3rem; height:3rem; border-radius:999px; display:flex; align-items:center; justify-content:center; margin:0 auto .9rem; background:#FEF3C7; }
  .bu-dup-title { font-size:1rem; font-weight:700; color:var(--ink); }
  .bu-dup-text { margin-top:.4rem; font-size:.85rem; line-height:1.5; color:#7A5C62; overflow-wrap:anywhere; }
  .bu-dup-text strong { color:var(--ink); }
  .bu-options { display:flex; flex-direction:column; gap:.55rem; margin:1.1rem 0 .8rem; }
  .bu-option { display:flex; flex-direction:column; gap:.15rem; width:100%; padding:.75rem .9rem; text-align:left; border:1px solid #E8D5B7; border-radius:.8rem; background:#FFFFFF; transition:border-color .15s, background .15s; }
  .bu-option:hover { border-color:var(--brand); background:#FFFAF5; }
  .bu-option:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
  .bu-option-title { font-size:.86rem; font-weight:600; color:var(--brand); }
  .bu-option-text { font-size:.77rem; line-height:1.45; color:#7A5C62; }
</style>

<script>
function showBalanceFile(input) {
  const file = input.files && input.files[0];
  const card = document.getElementById('balance-file-card');
  if (!file) { card.classList.add('hidden'); return; }
  const name = document.getElementById('balance-file-name');
  name.textContent = file.name;
  name.title = file.name;
  document.getElementById('balance-file-size').textContent =
    (file.size / 1024 < 1024) ? (file.size / 1024).toFixed(0) + ' KB' : (file.size / 1048576).toFixed(1) + ' MB';
  card.classList.remove('hidden');
}

function clearBalanceFile() {
  document.getElementById('balance-file-input').value = '';
  document.getElementById('balance-file-card').classList.add('hidden');
}

function balanceFileChosen() {
  if (!document.getElementById('balance-file-input').files.length) {
    showToast('Choose a balance file first.', 'error');
    return false;
  }
  return true;
}
</script>
  <?php
}
