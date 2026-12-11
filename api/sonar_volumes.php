<?php
declare(strict_types=1);

require_once __DIR__ . '/sonar_import_reports.php';
require_once __DIR__ . '/report_i18n.php';

/*
 * Wolumeny SONAR (Excel) — zastępują wolumeny produkcyjne detali.
 *
 * Plik źródłowy (np. „!!data_sonar_raw1.xlsx”, arkusz „RD SONAR”) ma jeden wiersz na kombinację
 * model pojazdu × zakład × silnik × Sonar Part Code × rok. Wolumeny są więc najpierw SUMOWANE
 * po (Sonar Part Code, Date Year), a dopiero potem przypisywane detalom po numerze SONAR:
 *   wolumen detalu w roku = Σ po numerach SONAR detalu ( suma Part Volume kodu w roku × udział % ).
 *
 * Plik bywa duży (kilkadziesiąt MB XML), dlatego arkusz jest czytany strumieniowo (XMLReader),
 * a w pamięci trzymane są wyłącznie zagregowane sumy. Układ kolumn (nazwy nagłówków lub litery
 * kolumn) jest konfigurowalny w ustawieniach administracji.
 */

const SONAR_VOLUMES_CONFIG_KEY = 'sonar_volumes_import_config';
const SONAR_VOLUMES_CONFIRM_PHRASE = 'ZASTAP_WOLUMENY_SONAR';
const SONAR_VOLUMES_CONFIRM_PHRASE_EN = 'REPLACE_SONAR_VOLUMES';
const SONAR_VOLUMES_PROJECT_STATUSES = ['active', 'RFQ', 'inactive'];
const SONAR_VOLUMES_HEADER_SCAN_ROWS = 50;
const SONAR_VOLUMES_LIST_LIMIT = 100;

/* Serwer deweloperski (tools/serve.ps1) nie ładuje rozszerzenia mbstring — funkcje z zapasowym wariantem. */
function sonar_volumes_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
}

function sonar_volumes_upper(string $value): string
{
    return function_exists('mb_strtoupper') ? mb_strtoupper($value) : strtoupper($value);
}

function sonar_volumes_substr(string $value, int $start, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, $start, $length) : substr($value, $start, $length);
}
function sonar_volumes_confirm_ok(string $confirm): bool
{
    return $confirm === SONAR_VOLUMES_CONFIRM_PHRASE || $confirm === SONAR_VOLUMES_CONFIRM_PHRASE_EN;
}

function sonar_volumes_default_config(): array
{
    return [
        'sheet' => 'RD SONAR',
        'header_row' => 0,
        'code_column' => 'Sonar Part Code',
        'year_column' => 'Date Year',
        'volume_column' => 'Part Volume',
        'status_column' => 'Part Order Status 5',
        'name_column' => 'Sonar Part Name',
        'part_no_column' => 'Customer Part No',
        'sap_column' => 'SAP',
        'statuses' => [],
        'project_statuses' => ['active', 'RFQ'],
    ];
}

/**
 * @return array{0: array, 1: ?string} [konfiguracja, błąd]
 */
function sonar_volumes_normalize_config(mixed $input): array
{
    $cfg = sonar_volumes_default_config();
    if (!is_array($input)) {
        return [$cfg, null];
    }
    $text = static fn(mixed $v, int $max = 120): string => sonar_volumes_substr(trim((string) ($v ?? '')), 0, $max);
    foreach (['sheet', 'code_column', 'year_column', 'volume_column', 'status_column', 'name_column', 'part_no_column', 'sap_column'] as $key) {
        if (array_key_exists($key, $input)) {
            $cfg[$key] = $text($input[$key]);
        }
    }
    if (array_key_exists('header_row', $input)) {
        $row = is_numeric($input['header_row']) ? (int) $input['header_row'] : 0;
        $cfg['header_row'] = max(0, min(1000, $row));
    }
    if (array_key_exists('statuses', $input)) {
        $raw = $input['statuses'];
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n;|]+/', $raw) ?: [];
        }
        $list = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $value = $text($item);
            if ($value !== '' && !in_array($value, $list, true)) {
                $list[] = $value;
            }
        }
        $cfg['statuses'] = $list;
    }
    if (array_key_exists('project_statuses', $input)) {
        $list = [];
        foreach (is_array($input['project_statuses']) ? $input['project_statuses'] : [] as $item) {
            if (in_array($item, SONAR_VOLUMES_PROJECT_STATUSES, true) && !in_array($item, $list, true)) {
                $list[] = $item;
            }
        }
        $cfg['project_statuses'] = $list;
    }
    foreach (['code_column' => 'Sonar Part Code', 'year_column' => 'Date Year', 'volume_column' => 'Part Volume'] as $key => $label) {
        if ($cfg[$key] === '') {
            return [$cfg, 'Wskaż kolumnę: ' . $label . ' (nazwa nagłówka lub litera kolumny).'];
        }
    }
    if ($cfg['statuses'] !== [] && $cfg['status_column'] === '') {
        return [$cfg, 'Filtr statusów wymaga wskazania kolumny ze statusem.'];
    }
    return [$cfg, null];
}

function sonar_volumes_load_config(PDO $pdo): array
{
    $raw = $pdo->prepare('SELECT value FROM admin_settings WHERE key = ?');
    $raw->execute([SONAR_VOLUMES_CONFIG_KEY]);
    $json = (string) ($raw->fetchColumn() ?: '');
    $decoded = $json !== '' ? json_decode($json, true) : null;
    [$cfg] = sonar_volumes_normalize_config(is_array($decoded) ? $decoded : null);
    $cfg['statuses'] = []; // statusy wybiera się przy każdym ładowaniu pliku
    return $cfg;
}

function sonar_volumes_config_response(PDO $pdo): array
{
    return [
        'config' => sonar_volumes_load_config($pdo),
        'confirm_phrase' => SONAR_VOLUMES_CONFIRM_PHRASE,
        'confirm_phrase_en' => SONAR_VOLUMES_CONFIRM_PHRASE_EN,
    ];
}

/* ---------------------------------------------------------------------- */
/* Strumieniowy odczyt XLSX                                               */
/* ---------------------------------------------------------------------- */

function sonar_volumes_column_index(string $letters): int
{
    $index = 0;
    foreach (str_split(strtoupper($letters)) as $char) {
        $index = $index * 26 + (ord($char) - 64);
    }
    return $index - 1;
}

function sonar_volumes_xml_text(string $value): string
{
    return html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** @return list<string> */
function sonar_volumes_shared_strings(ZipArchive $zip): array
{
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml === false || $xml === '') {
        return [];
    }
    $strings = [];
    $reader = XMLReader::XML($xml);
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
            $outer = (string) preg_replace('/<rPh\b.*?<\/rPh>/s', '', $reader->readOuterXml());
            preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $outer, $matches);
            $strings[] = sonar_volumes_xml_text(implode('', $matches[1]));
        }
    }
    $reader->close();
    return $strings;
}

/**
 * @return array{0: string, 1: string, 2: list<string>} [ścieżka wpisu w ZIP, nazwa arkusza, wszystkie nazwy]
 */
function sonar_volumes_find_sheet(ZipArchive $zip, string $wanted): array
{
    $workbook = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbook === false || $rels === false) {
        throw new RuntimeException('Plik nie wygląda na poprawny skoroszyt .xlsx.');
    }
    $targets = [];
    $relDoc = new DOMDocument();
    $relDoc->loadXML($rels);
    foreach ($relDoc->getElementsByTagName('Relationship') as $rel) {
        $targets[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
    }
    $sheets = [];
    $doc = new DOMDocument();
    $doc->loadXML($workbook);
    foreach ($doc->getElementsByTagName('sheet') as $sheet) {
        $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        $target = $targets[$rid] ?? '';
        if ($target === '') {
            continue;
        }
        $target = ltrim($target, '/');
        $entry = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        $sheets[] = [$sheet->getAttribute('name'), $entry];
    }
    $names = array_map(static fn(array $s): string => $s[0], $sheets);
    if ($sheets === []) {
        throw new RuntimeException('W pliku nie znaleziono żadnego arkusza.');
    }
    if (trim($wanted) === '') {
        foreach ($sheets as [$name, $entry]) {
            if (!str_starts_with($name, '_')) {
                return [$entry, $name, $names];
            }
        }
        return [$sheets[0][1], $sheets[0][0], $names];
    }
    foreach ($sheets as [$name, $entry]) {
        if (sonar_volumes_lower(trim($name)) === sonar_volumes_lower(trim($wanted))) {
            return [$entry, $name, $names];
        }
    }
    throw new RuntimeException('W pliku nie znaleziono arkusza „' . $wanted . '”. Dostępne arkusze: ' . implode(', ', $names) . '.');
}

/**
 * Komórki wiersza jako [indeks kolumny => tekst]. Gdy $wanted != null, dekodowane są tylko te kolumny.
 *
 * @param list<string> $shared
 * @param array<int, true>|null $wanted
 * @return array<int, string>
 */
function sonar_volumes_parse_row(string $xml, array $shared, ?array $wanted): array
{
    $cells = [];
    if (!preg_match_all('/<c\b([^>]*?)(?:\/>|>(.*?)<\/c>)/s', $xml, $matches, PREG_SET_ORDER)) {
        return $cells;
    }
    $position = -1;
    foreach ($matches as $match) {
        $position++;
        $attrs = $match[1];
        $inner = $match[2] ?? '';
        if (preg_match('/\br="([A-Za-z]+)\d+"/', $attrs, $ref)) {
            $index = sonar_volumes_column_index($ref[1]);
            $position = $index;
        } else {
            $index = $position;
        }
        if ($wanted !== null && !isset($wanted[$index])) {
            continue;
        }
        if ($inner === '') {
            continue;
        }
        $value = null;
        if (preg_match('/<v>(.*?)<\/v>/s', $inner, $v)) {
            if (str_contains($attrs, 't="s"')) {
                $value = $shared[(int) $v[1]] ?? '';
            } elseif (str_contains($attrs, 't="e"')) {
                $value = '';
            } else {
                $value = sonar_volumes_xml_text($v[1]);
            }
        } elseif (preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $inner, $t)) {
            $value = sonar_volumes_xml_text(implode('', $t[1]));
        }
        if ($value !== null) {
            $cells[$index] = $value;
        }
    }
    return $cells;
}

/**
 * Zwraca indeks kolumny wskazanej w ustawieniach: najpierw po nazwie nagłówka, potem jako litera kolumny.
 *
 * @param array<int, string> $headerCells
 * @return array{0: ?int, 1: bool} [indeks|null, rozpoznano_po_nazwie]
 */
function sonar_volumes_resolve_column(string $spec, array $headerCells): array
{
    $spec = trim($spec);
    if ($spec === '') {
        return [null, false];
    }
    $needle = sonar_volumes_lower($spec);
    foreach ($headerCells as $index => $text) {
        if (sonar_volumes_lower(trim($text)) === $needle) {
            return [$index, true];
        }
    }
    if (preg_match('/^[A-Za-z]{1,3}$/', $spec) === 1) {
        return [sonar_volumes_column_index($spec), false];
    }
    return [null, false];
}

function sonar_volumes_normalize_code(string $raw): string
{
    $text = trim($raw);
    if (preg_match('/^(\d+)\.0+$/', $text, $m) === 1) {
        $text = $m[1];
    }
    return $text;
}

function sonar_volumes_parse_year(string $raw): ?int
{
    $text = trim($raw);
    if ($text === '' || !is_numeric($text)) {
        return null;
    }
    $number = (float) $text;
    if (abs($number - round($number)) > 1e-9) {
        return null;
    }
    $year = (int) round($number);
    return $year >= 1990 && $year <= 2200 ? $year : null;
}

function sonar_volumes_parse_volume(string $raw): ?float
{
    $text = trim($raw);
    if ($text === '') {
        return null;
    }
    if (!is_numeric($text)) {
        $text = str_replace(',', '.', (string) preg_replace('/\s+/u', '', $text));
        if (!is_numeric($text)) {
            return null;
        }
    }
    $value = (float) $text;
    return $value >= 0 ? $value : null;
}

/**
 * Czyta plik i zwraca zsumowane wolumeny: [KOD_UPPER => [rok => suma]] oraz statystyki.
 *
 * @return array{volumes: array<string, array<int, float>>, stats: array<string, mixed>}
 */
function sonar_volumes_read(string $path, array $cfg): array
{
    if (!class_exists('ZipArchive') || !class_exists('XMLReader')) {
        throw new RuntimeException('Na serwerze brakuje rozszerzeń PHP zip / xmlreader.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Nie można otworzyć pliku — to nie jest poprawny plik .xlsx.');
    }
    $tempSheet = null;
    try {
        [$entry, $sheetName] = sonar_volumes_find_sheet($zip, (string) $cfg['sheet']);
        $shared = sonar_volumes_shared_strings($zip);

        $reader = new XMLReader();
        if (!@$reader->open('zip://' . $path . '#' . $entry)) {
            $stream = $zip->getStream($entry);
            if ($stream === false) {
                throw new RuntimeException('Nie można odczytać arkusza „' . $sheetName . '”.');
            }
            $tempSheet = tempnam(sys_get_temp_dir(), 'sonar');
            $out = fopen((string) $tempSheet, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);
            if (!$reader->open((string) $tempSheet)) {
                throw new RuntimeException('Nie można odczytać arkusza „' . $sheetName . '”.');
            }
        }

        $fixedHeader = (int) $cfg['header_row'];
        $specs = [
            'code' => (string) $cfg['code_column'],
            'year' => (string) $cfg['year_column'],
            'volume' => (string) $cfg['volume_column'],
            'status' => (string) $cfg['status_column'],
            'name' => (string) $cfg['name_column'],
            'part_no' => (string) $cfg['part_no_column'],
            'sap' => (string) $cfg['sap_column'],
        ];
        $statusFilter = [];
        foreach ($cfg['statuses'] as $status) {
            $statusFilter[sonar_volumes_lower(trim((string) $status))] = true;
        }

        $columns = null;
        $headerRow = null;
        $firstNonEmpty = true;
        $sawRows = 0;
        $missing = [];
        $volumes = [];
        $codesInfo = [];
        $pairRows = [];
        $years = [];
        $statuses = [];
        $stats = [
            'sheet' => $sheetName,
            'rows_total' => 0,
            'rows_used' => 0,
            'rows_invalid' => 0,
            'rows_filtered_status' => 0,
            'invalid_examples' => [],
        ];

        $ok = $reader->read();
        while ($ok) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                $ok = $reader->read();
                continue;
            }
            $rowNum = (int) ($reader->getAttribute('r') ?? 0);
            if ($rowNum <= 0) {
                $rowNum = $sawRows + 1;
            }
            $sawRows = $rowNum;
            $xml = $reader->readOuterXml();

            if ($columns === null) {
                $isCandidate = $fixedHeader > 0 ? $rowNum === $fixedHeader : $rowNum <= SONAR_VOLUMES_HEADER_SCAN_ROWS;
                if (!$isCandidate) {
                    if ($fixedHeader > 0 ? $rowNum > $fixedHeader : $rowNum > SONAR_VOLUMES_HEADER_SCAN_ROWS) {
                        break;
                    }
                    $ok = $reader->next();
                    continue;
                }
                $cells = sonar_volumes_parse_row($xml, $shared, null);
                if ($cells === []) {
                    $ok = $reader->next();
                    continue;
                }
                $resolved = [];
                $byName = 0;
                foreach (['code', 'year', 'volume'] as $key) {
                    [$idx, $named] = sonar_volumes_resolve_column($specs[$key], $cells);
                    $resolved[$key] = $idx;
                    $byName += $named ? 1 : 0;
                }
                foreach (['status', 'name', 'part_no', 'sap'] as $optKey) {
                    [$optIdx] = sonar_volumes_resolve_column($specs[$optKey], $cells);
                    $resolved[$optKey] = $optIdx;
                }
                $allResolved = $resolved['code'] !== null && $resolved['year'] !== null && $resolved['volume'] !== null;
                $accept = false;
                if ($allResolved) {
                    if ($fixedHeader > 0) {
                        $accept = true;
                    } elseif ($byName === 3) {
                        $accept = true;
                    } elseif ($byName === 0 && $firstNonEmpty) {
                        $accept = true; // wszystkie kolumny podane jako litery → pierwszy niepusty wiersz to nagłówek
                    }
                }
                $firstNonEmpty = false;
                if ($accept) {
                    $columns = $resolved;
                    $headerRow = $rowNum;
                    $stats['header_row'] = $rowNum;
                    $stats['columns'] = [];
                    foreach (['code', 'year', 'volume', 'status', 'name', 'part_no', 'sap'] as $key) {
                        $stats['columns'][$key] = $resolved[$key] !== null
                            ? ['index' => $resolved[$key], 'header' => $cells[$resolved[$key]] ?? '']
                            : null;
                    }
                    if ($statusFilter !== [] && $resolved['status'] === null) {
                        throw new RuntimeException('Nie znaleziono kolumny ze statusem („' . $specs['status'] . '”), a filtr statusów jest włączony.');
                    }
                }
                if (!$accept && $fixedHeader > 0) {
                    break;
                }
                $ok = $reader->next();
                continue;
            }

            $wanted = [$columns['code'] => true, $columns['year'] => true, $columns['volume'] => true];
            foreach (['status', 'name', 'part_no', 'sap'] as $optKey) {
                if ($columns[$optKey] !== null) {
                    $wanted[$columns[$optKey]] = true;
                }
            }
            $cells = sonar_volumes_parse_row($xml, $shared, $wanted);
            $ok = $reader->next();

            $codeRaw = $cells[$columns['code']] ?? '';
            $yearRaw = $cells[$columns['year']] ?? '';
            $volumeRaw = $cells[$columns['volume']] ?? '';
            if (trim($codeRaw) === '' && trim($yearRaw) === '' && trim($volumeRaw) === '') {
                continue;
            }
            $stats['rows_total']++;
            $code = sonar_volumes_normalize_code($codeRaw);
            $year = sonar_volumes_parse_year($yearRaw);
            $volume = sonar_volumes_parse_volume($volumeRaw);
            if ($code === '' || $year === null || $volume === null) {
                $stats['rows_invalid']++;
                if (count($stats['invalid_examples']) < 10) {
                    $stats['invalid_examples'][] = 'Wiersz ' . $rowNum . ': kod „' . $code . '”, rok „' . trim($yearRaw) . '”, wolumen „' . trim($volumeRaw) . '”';
                }
                continue;
            }
            $codeKey = sonar_volumes_upper($code);
            $statusText = $columns['status'] !== null ? trim($cells[$columns['status']] ?? '') : '';
            $info = $codesInfo[$codeKey] ?? [
                'code' => $code,
                'name' => '',
                'part_no' => '',
                'sap' => '',
                'rows' => 0,
                'rows_used' => 0,
                'volume_all' => 0.0,
                'year_min' => $year,
                'year_max' => $year,
                'statuses' => [],
            ];
            $info['rows']++;
            $info['volume_all'] += $volume;
            $info['year_min'] = min($info['year_min'], $year);
            $info['year_max'] = max($info['year_max'], $year);
            foreach (['name', 'part_no', 'sap'] as $optKey) {
                if ($info[$optKey] === '' && $columns[$optKey] !== null) {
                    $info[$optKey] = trim($cells[$columns[$optKey]] ?? '');
                }
            }
            if ($columns['status'] !== null) {
                $statuses[$statusText] = ($statuses[$statusText] ?? 0) + 1;
                $info['statuses'][$statusText] = ($info['statuses'][$statusText] ?? 0) + 1;
                if ($statusFilter !== [] && !isset($statusFilter[sonar_volumes_lower($statusText)])) {
                    $stats['rows_filtered_status']++;
                    $codesInfo[$codeKey] = $info;
                    continue;
                }
            }
            $info['rows_used']++;
            $codesInfo[$codeKey] = $info;
            $volumes[$codeKey][$year] = ($volumes[$codeKey][$year] ?? 0.0) + $volume;
            $pairKey = $codeKey . '|' . $year;
            $pairRows[$pairKey] = ($pairRows[$pairKey] ?? 0) + 1;
            $years[$year] = ($years[$year] ?? 0) + 1;
            $stats['rows_used']++;
        }
        $reader->close();

        if ($columns === null) {
            foreach (['code' => 'Sonar Part Code', 'year' => 'Date Year', 'volume' => 'Part Volume'] as $key => $label) {
                $missing[] = $label . ' („' . $specs[$key] . '”)';
            }
            throw new RuntimeException(
                'Nie znaleziono nagłówków kolumn w arkuszu „' . $sheetName . '” (' . implode(', ', $missing)
                . '). Sprawdź ustawienia kolumn albo numer wiersza nagłówka.'
            );
        }

        ksort($years);
        ksort($statuses);
        $multi = 0;
        $maxRows = 0;
        foreach ($pairRows as $count) {
            if ($count > 1) {
                $multi++;
            }
            $maxRows = max($maxRows, $count);
        }
        $stats['codes'] = count($volumes);
        $stats['code_year_pairs'] = count($pairRows);
        $stats['pairs_with_many_rows'] = $multi;
        $stats['max_rows_per_pair'] = $maxRows;
        $stats['years'] = $years;
        $stats['statuses'] = $statuses;
        $stats['header_row'] = $headerRow;

        $stats['codes_all'] = count($codesInfo);

        return ['volumes' => $volumes, 'stats' => $stats, 'codes_info' => $codesInfo];
    } finally {
        $zip->close();
        if ($tempSheet !== null && is_file($tempSheet)) {
            @unlink($tempSheet);
        }
    }
}

/* ---------------------------------------------------------------------- */
/* Plan przypisania do detali                                             */
/* ---------------------------------------------------------------------- */

/**
 * @param array<string, array<int, float>> $volumes
 * @return array<string, mixed>
 */
function sonar_volumes_build_plan(
    PDO $pdo,
    array $volumes,
    array $cfg,
    array $codesInfo = [],
    array $yearSelection = [],
    ?int $currentYear = null
): array {
    // $yearSelection: part_id => [lata, które użytkownik zaznaczył do nadpisania] (dotyczy detali w kilku projektach).
    $selectedYears = [];
    foreach ($yearSelection as $partKey => $yearList) {
        if (!is_array($yearList)) {
            continue;
        }
        foreach ($yearList as $y) {
            $selectedYears[(int) $partKey][(int) $y] = true;
        }
    }
    $currentYear = $currentYear ?? (int) date('Y');
    $ctx = calc_context($pdo);
    $dbUnmatched = [];
    $designationsWithoutCode = 0;
    $mode = reference_mode($pdo);

    $partsByDesignation = [];
    $partsInProject = [];
    foreach ($pdo->query(
        'SELECT pt.id AS part_id, pt.project_id, pt.designation_id, pt.side, p.client, p.name AS project_name, p.status AS project_status,
                p.sop AS project_sop, p.eop AS project_eop
         FROM parts pt
         JOIN projects p ON p.id = pt.project_id
         WHERE pt.designation_id IS NOT NULL
         ORDER BY p.client, p.name, pt.id'
    ) as $row) {
        $sopParsed = calc_parse_sop_eop((string) ($row['project_sop'] ?? ''));
        $eopParsed = calc_parse_sop_eop((string) ($row['project_eop'] ?? ''));
        $partsInProject[(int) $row['project_id']] = ($partsInProject[(int) $row['project_id']] ?? 0) + 1;
        $partsByDesignation[(int) $row['designation_id']][] = [
            'part_id' => (int) $row['part_id'],
            'project_id' => (int) $row['project_id'],
            'project' => trim((string) $row['client'] . ' / ' . (string) $row['project_name'], ' /'),
            'project_status' => (string) $row['project_status'],
            'side' => (string) ($row['side'] ?? ''),
            'apply' => sonar_volumes_lower(trim((string) $row['project_status'])) !== 'inactive',
            'sop_text' => format_sop_eop($row['project_sop'] ?? ''),
            'eop_text' => format_sop_eop($row['project_eop'] ?? ''),
            'sop_year' => is_array($sopParsed) && (int) ($sopParsed['year'] ?? 0) > 0 ? (int) $sopParsed['year'] : null,
            'eop_year' => is_array($eopParsed) && (int) ($eopParsed['year'] ?? 0) > 0 ? (int) $eopParsed['year'] : null,
        ];
    }

    $assignedCodes = [];
    $items = [];
    $summary = [
        'designations_with_sonar' => 0,
        'designations_matched' => 0,
        'designations_partial' => 0,
        'designations_no_data' => 0,
        'designations_without_parts' => 0,
        'designations_missing_share' => 0,
        'parts_to_update' => 0,
        'parts_skipped_project_status' => 0,
        'rows_to_delete' => 0,
        'rows_to_insert' => 0,
    ];
    $noData = [];
    $partial = [];
    $withoutParts = [];
    $missingShare = [];
    $multiProject = [];
    $yearTotals = [];
    $skippedParts = [];

    $countRows = $pdo->prepare('SELECT COUNT(*) FROM part_volume_by_year WHERE part_id = ?');

    $query = $pdo->query(
        'SELECT id, sap_number, alias, free_text, designation,
                sonar_part_code, sonar_volume_share,
                sonar_part_code_2, sonar_volume_share_2,
                sonar_part_code_3, sonar_volume_share_3,
                sonar_part_code_4, sonar_volume_share_4
         FROM part_designations
         ORDER BY COALESCE(sap_number, alias, designation, free_text), id'
    );
    foreach ($query as $row) {
        $slots = [];
        foreach (write_designation_sonar_existing_slots($row) as [$code, $share]) {
            if ($code !== null) {
                $slots[] = [$code, $share];
            }
        }
        $id = (int) $row['id'];
        $label = detail_label($row, $mode);
        $designationProjects = array_values(array_unique(array_column($partsByDesignation[$id] ?? [], 'project')));
        $dbRow = static fn(string $reason, array $missing = []): array => [
            'designation_id' => $id,
            'sap' => (string) ($row['sap_number'] ?? ''),
            'alias' => (string) ($row['alias'] ?? ''),
            'free_text' => (string) ($row['free_text'] ?? ''),
            'label' => $label,
            'codes' => implode(' + ', array_map(
                static fn(array $s): string => $s[0] . ($s[1] !== null ? ' × ' . rtrim(rtrim(number_format($s[1], 4, '.', ''), '0'), '.') . '%' : ''),
                $slots
            )),
            'reason' => $reason,
            'missing_codes' => implode(', ', $missing),
            'projects' => $designationProjects,
        ];
        if ($slots === []) {
            $designationsWithoutCode++;
            $dbUnmatched[] = $dbRow('no_code');
            continue;
        }
        $summary['designations_with_sonar']++;

        $years = [];
        $slotInfo = [];
        $found = 0;
        $missingCodes = [];
        $noShare = false;
        foreach ($slots as [$code, $share]) {
            $key = sonar_volumes_upper(sonar_volumes_normalize_code($code));
            $assignedCodes[$key] = true;
            $fileYears = $volumes[$key] ?? null;
            if ($share === null) {
                $noShare = true;
            }
            $slotInfo[] = ['code' => $code, 'share' => $share, 'found' => $fileYears !== null];
            if ($fileYears === null) {
                $missingCodes[] = $code;
                continue;
            }
            if ($share === null) {
                continue;
            }
            $found++;
            foreach ($fileYears as $year => $sum) {
                $years[$year] = ($years[$year] ?? 0.0) + $sum * $share / 100.0;
            }
        }
        if ($noShare) {
            $summary['designations_missing_share']++;
            $missingShare[] = ['designation_id' => $id, 'label' => $label];
        }
        if ($found === 0 || $years === []) {
            $summary['designations_no_data']++;
            $noData[] = ['designation_id' => $id, 'label' => $label, 'codes' => array_column($slotInfo, 'code')];
            $anyExcluded = false;
            foreach ($slots as [$code]) {
                if (isset($codesInfo[sonar_volumes_upper(sonar_volumes_normalize_code($code))])) {
                    $anyExcluded = true;
                }
            }
            $presentInVolumes = count($missingCodes) < count($slots);
            $dbUnmatched[] = $dbRow($presentInVolumes ? 'no_share' : ($anyExcluded ? 'status_excluded' : 'not_in_file'), $missingCodes);
            continue;
        }
        ksort($years);
        foreach ($years as $year => $value) {
            // Wolumeny z pliku zaokrąglamy w dół do liczb całkowitych (po przemnożeniu przez udział).
            $years[$year] = (float) floor($value + 1e-9);
        }
        $summary['designations_matched']++;
        if ($missingCodes !== []) {
            $summary['designations_partial']++;
            $partial[] = ['designation_id' => $id, 'label' => $label, 'missing_codes' => $missingCodes];
            $dbUnmatched[] = $dbRow('partial', $missingCodes);
        }

        $parts = $partsByDesignation[$id] ?? [];
        if ($parts === []) {
            $summary['designations_without_parts']++;
            $withoutParts[] = ['designation_id' => $id, 'label' => $label];
        }
        $applied = array_values(array_filter($parts, static fn(array $p): bool => $p['apply']));
        foreach ($parts as $part) {
            if (!$part['apply']) {
                $summary['parts_skipped_project_status']++;
                $skippedParts[] = ['label' => $label, 'project' => $part['project'], 'project_status' => $part['project_status']];
            }
        }
        $projectIds = array_values(array_unique(array_column($applied, 'project_id')));
        // Ten sam detal w kilku projektach: użytkownik wybiera lata (per część), które mają być nadpisane.
        $isMulti = count($projectIds) > 1;
        $plannedParts = [];
        $multiParts = [];
        foreach ($applied as $part) {
            $grid = sonar_volumes_year_grid($part, $years, $currentYear);
            $summary['years_before_sop'] = ($summary['years_before_sop'] ?? 0) + count($grid['before_sop']);
            $part['grid'] = $grid['values'];
            $part['before'] = [];
            foreach (array_keys($grid['values']) as $y) {
                $part['before'][$y] = sonar_volumes_before_value($ctx, $part, $y);
            }
            $part['delete_all_future'] = !$isMulti;
            if ($isMulti) {
                $options = [];
                $write = [];
                foreach ($grid['values'] as $y => $after) {
                    $selected = isset($selectedYears[$part['part_id']][$y]);
                    $options[] = ['year' => $y, 'before' => $part['before'][$y], 'after' => $after, 'selected' => $selected];
                    if ($selected) {
                        $write[$y] = $after;
                    }
                }
                $part['write'] = $write;
                $multiParts[] = [
                    'part_id' => $part['part_id'],
                    'project_id' => $part['project_id'],
                    'project' => $part['project'],
                    'project_status' => $part['project_status'],
                    'side' => $part['side'],
                    'eop_text' => $part['eop_text'],
                    'year_options' => $options,
                    'selected_years' => count($write),
                ];
            } else {
                $part['write'] = $grid['values'];
            }
            $plannedParts[] = $part;
        }
        if ($isMulti) {
            $multiProject[] = [
                'designation_id' => $id,
                'label' => $label,
                'sap' => (string) ($row['sap_number'] ?? ''),
                'alias' => (string) ($row['alias'] ?? ''),
                'free_text' => (string) ($row['free_text'] ?? ''),
                'codes' => implode(' + ', array_column($slotInfo, 'code')),
                'parts' => $multiParts,
            ];
        }
        $items[] = [
            'designation_id' => $id,
            'label' => $label,
            'sap' => (string) ($row['sap_number'] ?? ''),
            'alias' => (string) ($row['alias'] ?? ''),
            'free_text' => (string) ($row['free_text'] ?? ''),
            'slots' => $slotInfo,
            'years' => $years,
            'parts' => $plannedParts,
        ];
    }

    // --- EOP: tylko przedłużanie (na podstawie ostatniego zapisywanego roku z wolumenem > 0), nigdy skracanie ---
    $projectInfo = [];
    foreach ($items as $item) {
        foreach ($item['parts'] as $part) {
            $pid = $part['project_id'];
            $projectInfo[$pid] ??= [
                'project' => $part['project'],
                'sop_text' => $part['sop_text'],
                'eop_text' => $part['eop_text'],
                'eop_year' => $part['eop_year'],
                'max_year' => null,
            ];
            foreach ($part['write'] as $y => $v) {
                if ($v > 0) {
                    $projectInfo[$pid]['max_year'] = max($projectInfo[$pid]['max_year'] ?? $y, $y);
                }
            }
        }
    }
    $projectUpdates = [];
    foreach ($projectInfo as $pid => $info) {
        if ($info['eop_year'] !== null && $info['max_year'] !== null && $info['max_year'] > $info['eop_year']) {
            $projectUpdates[$pid] = [
                'project_id' => $pid,
                'project' => $info['project'],
                'old_sop' => $info['sop_text'],
                'old_eop' => $info['eop_text'],
                'old_eop_year' => $info['eop_year'],
                'eop_year' => $info['max_year'],
                'new_sop' => null,
                'new_eop' => format_sop_eop('12.' . $info['max_year']),
            ];
        }
    }

    $diffRows = [];
    $diffYearSet = [];
    $partsChanged = 0;
    $partsZeroed = 0;
    foreach ($items as $index => $item) {
        $keptParts = [];
        foreach ($item['parts'] as $part) {
            $pid = $part['project_id'];
            // Nie-duplikaty: lata do nowego EOP projektu bez wartości w pliku dostają zera.
            if ($part['delete_all_future'] && isset($projectUpdates[$pid]) && $part['write'] !== []) {
                for ($y = max(array_keys($part['write'])) + 1; $y <= $projectUpdates[$pid]['eop_year']; $y++) {
                    $part['write'][$y] = 0.0;
                }
            }
            if ($part['write'] === [] && !$part['delete_all_future']) {
                continue;
            }
            if ($part['write'] === []) {
                $summary['parts_skipped_no_years'] = ($summary['parts_skipped_no_years'] ?? 0) + 1;
                $skippedParts[] = [
                    'label' => $item['label'],
                    'project' => $part['project'],
                    'project_status' => 'brak lat do nadpisania (EOP ' . $part['eop_text'] . ')',
                ];
                continue;
            }
            ksort($part['write']);
            $part['keep_rows'] = sonar_volumes_keep_rows($ctx, $part, $currentYear);
            $keptParts[] = $part;

            $existing = $ctx['partVolumes'][$part['part_id']] ?? [];
            $toDelete = 0;
            foreach (array_keys($existing) as $y) {
                if ($part['delete_all_future'] ? $y >= $currentYear : isset($part['write'][$y])) {
                    $toDelete++;
                }
            }
            $summary['parts_to_update']++;
            $summary['rows_to_delete'] += $toDelete;
            $summary['rows_to_insert'] += count($part['write']);
            foreach ($part['write'] as $y => $value) {
                $yearTotals[$y] = ($yearTotals[$y] ?? 0.0) + $value;
                $diffYearSet[$y] = true;
            }

            // Wiersz raportu różnic (przed / po).
            $changed = false;
            $zeroed = false;
            foreach (array_keys($part['write']) as $y) {
                $b = array_key_exists($y, $part['before']) ? $part['before'][$y] : sonar_volumes_before_value($ctx, $part, $y);
                $part['before'][$y] = $b;
            }
            foreach ($part['grid'] as $y => $_v) {
                $diffYearSet[$y] = true;
            }
            foreach ($part['write'] as $y => $value) {
                $b = $part['before'][$y];
                if ($b !== null && $b > 0.005 && $value < 0.005) {
                    $zeroed = true;
                }
                if (abs(($b ?? 0.0) - $value) > 0.005) {
                    $changed = true;
                }
            }
            $partsChanged += $changed ? 1 : 0;
            $partsZeroed += $zeroed ? 1 : 0;
            $flags = [];
            if (isset($projectUpdates[$pid])) {
                $flags[] = 'Przedłużono EOP';
            }
            if ($zeroed) {
                $flags[] = 'Wolumen skasowany (zera)';
            }
            if ($changed) {
                $flags[] = 'Zmiana wolumenu';
            }
            if ($flags === []) {
                $flags[] = 'Bez zmian';
            }
            $diffRows[] = [
                'designation_id' => $item['designation_id'],
                'alias' => $item['alias'],
                'sap' => $item['sap'],
                'free_text' => $item['free_text'],
                'label' => $item['label'],
                'project' => $part['project'],
                'flags' => $flags,
                'eop_before' => $part['eop_text'],
                'eop_after' => isset($projectUpdates[$pid]) ? $projectUpdates[$pid]['new_eop'] : $part['eop_text'],
                'before' => $part['before'],
                'write' => $part['write'],
            ];
        }
        $items[$index]['parts'] = $keptParts;
    }
    $summary['parts_skipped_no_years'] = $summary['parts_skipped_no_years'] ?? 0;
    $summary['years_before_sop'] = $summary['years_before_sop'] ?? 0;

    ksort($diffYearSet);
    $diffYears = array_keys($diffYearSet);
    $diffReportRows = [];
    foreach ($diffRows as $r) {
        $years = [];
        foreach ($diffYears as $y) {
            $b = $r['before'][$y] ?? null;
            $years[$y] = [
                'before' => $b,
                'after' => array_key_exists($y, $r['write']) ? $r['write'][$y] : $b,
            ];
        }
        $diffReportRows[] = [
            'designation_id' => $r['designation_id'],
            'alias' => $r['alias'],
            'sap' => $r['sap'],
            'free_text' => $r['free_text'],
            'label' => $r['label'],
            'project' => $r['project'],
            'flags' => $r['flags'],
            'eop_before' => $r['eop_before'],
            'eop_after' => $r['eop_after'],
            'years' => $years,
        ];
    }
    usort(
        $diffReportRows,
        static fn(array $a, array $b): int => strcmp($a['project'], $b['project']) ?: strcmp($a['label'], $b['label'])
    );

    ksort($yearTotals);
    foreach ($yearTotals as $year => $value) {
        $yearTotals[$year] = round($value, 2);
    }
    $fileCodes = count($volumes);
    $limit = static fn(array $list): array => array_slice($list, 0, SONAR_VOLUMES_LIST_LIMIT);

    $fileUnmatched = [];
    $universe = $codesInfo !== [] ? $codesInfo : array_map(static fn($y) => ['code' => '', 'rows' => 0], $volumes);
    foreach ($universe as $key => $info) {
        if (isset($assignedCodes[$key])) {
            continue;
        }
        $fileUnmatched[] = $info + ['key' => $key];
    }
    $reasonCounts = [];
    foreach ($dbUnmatched as $entry) {
        $reasonCounts[$entry['reason']] = ($reasonCounts[$entry['reason']] ?? 0) + 1;
    }

    return [
        'items' => $items,
        'current_year' => $currentYear,
        'project_updates' => array_values($projectUpdates),
        'diff_years' => $diffYears,
        'diff_rows' => $diffReportRows,
        'report' => ['db_unmatched' => $dbUnmatched, 'file_unmatched' => $fileUnmatched],
        'summary' => $summary + [
            'current_year' => $currentYear,
            'eop_extended_projects' => count($projectUpdates),
            'parts_changed' => $partsChanged,
            'parts_zeroed' => $partsZeroed,
            'file_codes' => $fileCodes,
            'file_codes_all' => count($universe),
            'file_codes_assigned' => count($universe) - count($fileUnmatched),
            'file_codes_unassigned' => count($fileUnmatched),
            'designations_without_code' => $designationsWithoutCode,
            'db_unmatched' => count($dbUnmatched),
            'db_unmatched_reasons' => $reasonCounts,
            'multi_project_designations' => count($multiProject),
            'multi_project_unselected' => count(array_filter(
                $multiProject,
                static fn(array $m): bool => array_filter($m['parts'], static fn(array $p): bool => $p['selected_years'] > 0) === []
            )),
        ],
        'year_totals' => $yearTotals,
        'no_data' => $limit($noData),
        'partial' => $limit($partial),
        'without_parts' => $limit($withoutParts),
        'missing_share' => $limit($missingShare),
        'multi_project' => $multiProject,
        'skipped_parts' => $limit($skippedParts),
        'samples' => array_map(
            static fn(array $item): array => [
                'label' => $item['label'],
                'slots' => $item['slots'],
                'years' => $item['parts'] !== [] ? $item['parts'][0]['write'] : [],
                'projects' => array_values(array_unique(array_column($item['parts'], 'project'))),
            ],
            array_slice($items, 0, 20)
        ),
    ];
}

/**
 * Siatka lat nadpisywanych wolumenem z pliku dla części: od roku bieżącego (lub SOP projektu, jeśli późniejszy)
 * do EOP projektu lub ostatniego roku z pliku (co późniejsze). Lata minione (< rok bieżący) nie są ruszane.
 * Lata bez wartości w pliku dostają 0.
 *
 * @param array<string, mixed> $part
 * @param array<int, float> $fileYears
 * @return array{values: array<int, float>, before_sop: int[]}
 */
function sonar_volumes_year_grid(array $part, array $fileYears, int $currentYear): array
{
    $start = $currentYear;
    if ($part['sop_year'] !== null && $part['sop_year'] > $start) {
        $start = (int) $part['sop_year'];
    }
    $last = null;
    $beforeSop = [];
    foreach ($fileYears as $y => $v) {
        $y = (int) $y;
        if ($v <= 0 || $y < $currentYear) {
            continue;
        }
        if ($y < $start) {
            $beforeSop[] = $y;
            continue;
        }
        $last = $last === null ? $y : max($last, $y);
    }
    $end = max((int) ($part['eop_year'] ?? 0), (int) ($last ?? 0));
    $values = [];
    if ($end >= $start && $end - $start <= 100) {
        for ($y = $start; $y <= $end; $y++) {
            $values[$y] = (float) ($fileYears[$y] ?? 0.0);
        }
    }
    return ['values' => $values, 'before_sop' => $beforeSop];
}

/** Obecny (efektywny) roczny wolumen produkcyjny części w danym roku lub null, gdy brak. */
function sonar_volumes_before_value(array $ctx, array $part, int $year): ?float
{
    $effective = calc_effective_volume($ctx, (int) $part['project_id'], (int) $part['part_id'], $year, false);
    return $effective === null ? null : (float) $effective['volume_value'];
}

/**
 * Wiersze, które trzeba zachować po przełączeniu części w tryb „własna wartość”: dotychczasowe wolumeny
 * (z projektu / udziału / wartości domyślnej) lat, których import nie nadpisuje (lata miniona i niezaznaczone).
 *
 * @param array<string, mixed> $part
 * @return list<array{0:int,1:float,2:string,3:string}>
 */
function sonar_volumes_keep_rows(array $ctx, array $part, int $currentYear): array
{
    $row = $ctx['parts'][$part['part_id']] ?? [];
    $mode = (string) ($row['volume_mode'] ?? 'project');
    if ($mode === 'override' && ($row['default_volume_value'] ?? null) === null) {
        return [];
    }
    if ($part['sop_year'] === null) {
        return [];
    }
    $existing = $ctx['partVolumes'][$part['part_id']] ?? [];
    $from = max((int) $part['sop_year'], $currentYear - 60);
    $to = $part['delete_all_future'] ? $currentYear - 1 : max($currentYear - 1, (int) ($part['eop_year'] ?? 0));
    $rows = [];
    for ($y = $from; $y <= $to; $y++) {
        if (isset($existing[$y]) || isset($part['write'][$y])) {
            continue;
        }
        $effective = calc_effective_volume($ctx, (int) $part['project_id'], (int) $part['part_id'], $y, false);
        if ($effective === null || (float) $effective['volume_value'] <= 0) {
            continue;
        }
        $rows[] = [$y, (float) $effective['volume_value'], (string) $effective['volume_unit'], (string) $effective['volume_origin']];
    }
    return $rows;
}

/**
 * Zapisuje plan: przedłuża EOP projektów, nadpisuje wolumeny produkcyjne od roku bieżącego (lata minione bez zmian).
 * Zwraca liczbę zaktualizowanych części.
 *
 * @param array<string, mixed> $plan
 */
function sonar_volumes_apply_plan(PDO $pdo, array $plan, string $author): int
{
    $currentYear = (int) ($plan['current_year'] ?? date('Y'));
    $updatePart = $pdo->prepare(
        "UPDATE parts SET volume_mode = 'override', default_volume_value = NULL, default_volume_unit = NULL WHERE id = ?"
    );
    $deleteFuture = $pdo->prepare('DELETE FROM part_volume_by_year WHERE part_id = ? AND year >= ?');
    $deleteYear = $pdo->prepare('DELETE FROM part_volume_by_year WHERE part_id = ? AND year = ?');
    $insert = $pdo->prepare(
        "INSERT INTO part_volume_by_year (part_id, year, volume_value, volume_unit, volume_origin) VALUES (?, ?, ?, 'annual', 'manual_year')"
    );
    $insertKeep = $pdo->prepare(
        'INSERT INTO part_volume_by_year (part_id, year, volume_value, volume_unit, volume_origin) VALUES (?, ?, ?, ?, ?)'
    );
    $count = 0;

    // Najpierw przedłużenie EOP projektów (synchronizuje lata wolumenów projektu), potem zapis wolumenów SONAR.
    foreach ($plan['project_updates'] ?? [] as $update) {
        $projectId = (int) $update['project_id'];
        $stmt = $pdo->prepare('SELECT sop, eop, eop_original FROM projects WHERE id = ?');
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();
        if (!$project) {
            continue;
        }
        $newEop = (string) $update['new_eop'];
        $sop = (string) $project['sop'];
        $eopOriginal = $project['eop_original'] ?? $project['eop'];
        $pdo->prepare('UPDATE projects SET eop = ?, eop_original = ? WHERE id = ?')->execute([$newEop, $eopOriginal, $projectId]);
        try {
            $pdo->prepare('INSERT INTO project_eop_extensions (project_id, eop_before, eop_after) VALUES (?, ?, ?)')
                ->execute([$projectId, $project['eop'], $newEop]);
        } catch (Throwable) {
        }
        write_note(
            $pdo,
            $projectId,
            'Automatyczna zmiana: import wolumenów SONAR przedłużył EOP (poprzednia data ' . $project['eop'] . ', nowa data ' . $newEop . ').',
            $author
        );
        write_sync_volumes($pdo, $projectId, $sop, $newEop);
    }

    foreach ($plan['items'] as $item) {
        foreach ($item['parts'] as $part) {
            $partId = (int) $part['part_id'];
            $years = $part['write'];
            $yearKeys = array_keys($years);
            $range = $yearKeys === [] ? '' : (min($yearKeys) . '–' . max($yearKeys));
            $updatePart->execute([$partId]);
            if (!empty($part['delete_all_future'])) {
                $deleteFuture->execute([$partId, $currentYear]);
            } else {
                foreach ($yearKeys as $year) {
                    $deleteYear->execute([$partId, (int) $year]);
                }
            }
            foreach ($part['keep_rows'] ?? [] as [$year, $value, $unit, $origin]) {
                $deleteYear->execute([$partId, (int) $year]);
                $insertKeep->execute([$partId, (int) $year, (float) $value, $unit, $origin]);
            }
            foreach ($years as $year => $value) {
                $insert->execute([$partId, (int) $year, (float) $value]);
            }
            write_note(
                $pdo,
                (int) $part['project_id'],
                'Automatyczna zmiana: zastąpiono wolumeny produkcyjne detalu „' . $item['label'] . '” wolumenami SONAR ('
                . count($years) . ' lat: ' . $range . '; lata minione bez zmian).',
                $author,
                $partId
            );
            $count++;
        }
    }
    return $count;
}

/* ---------------------------------------------------------------------- */
/* Endpointy                                                              */
/* ---------------------------------------------------------------------- */

const SONAR_VOLUMES_REPORT_FILENAME = 'sonar_raport_niedopasowan.xlsx';
const DESIGNATIONS_MULTI_PROJECT_FILENAME = 'referencje_w_wielu_projektach.xlsx';

function sonar_volumes_reason_label(string $reason): string
{
    return match ($reason) {
        'no_code' => rl('brak numeru SONAR w bazie'),
        'not_in_file' => rl('numer SONAR nie występuje w pliku'),
        'status_excluded' => rl('numer SONAR jest w pliku tylko w wykluczonych statusach'),
        'no_share' => rl('brak udziału wolumenu SONAR'),
        'partial' => rl('część numerów SONAR nie występuje w pliku'),
        default => $reason,
    };
}

/** Zwraca ścieżkę wgranego pliku .xlsx (lub kończy żądanie błędem). */
function sonar_volumes_upload_path(): string
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 0 && $_POST === [] && $_FILES === []) {
        json_response(413, ['error' => 'Plik jest za duży dla limitu przesyłania PHP.']);
    }
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $message = $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
            ? 'Plik jest za duży dla limitu przesyłania PHP.'
            : 'Brak pliku .xlsx (pole formularza: file).';
        json_response(400, ['error' => $message]);
    }
    $path = (string) ($file['tmp_name'] ?? '');
    if ($path === '' || !is_file($path)) {
        json_response(400, ['error' => 'Brak pliku .xlsx (pole formularza: file).']);
    }
    return $path;
}

/** Konfiguracja zapisana w bazie, nadpisana ustawieniami wysłanymi z formularza (jeśli są). */
function sonar_volumes_request_config(PDO $pdo): array
{
    $cfg = sonar_volumes_load_config($pdo);
    $posted = (string) ($_POST['config'] ?? '');
    if ($posted !== '') {
        $decoded = json_decode($posted, true);
        [$cfg, $cfgError] = sonar_volumes_normalize_config(is_array($decoded) ? $decoded : null);
        if ($cfgError !== null) {
            json_response(400, ['error' => $cfgError]);
        }
    }
    return $cfg;
}

function sonar_volumes_read_or_fail(string $path, array $cfg): array
{
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
    try {
        return sonar_volumes_read($path, $cfg);
    } catch (Throwable $e) {
        json_response(400, ['error' => $e->getMessage()]);
    }
}

function sonar_volumes_import_run_request(PDO $pdo): void
{
    $auth = require_permission($pdo, 'admin_database.edit');
    $scanOnly = trim((string) ($_POST['scan_only'] ?? '')) === '1';
    $dryRun = $scanOnly || trim((string) ($_POST['dry_run'] ?? '')) === '1';
    if (!$dryRun) {
        $confirm = trim((string) ($_POST['confirm'] ?? ''));
        if (!sonar_volumes_confirm_ok($confirm)) {
            json_response(400, ['error' => 'Confirm import: send form field confirm with exactly ' . SONAR_VOLUMES_CONFIRM_PHRASE_EN . ' or ' . SONAR_VOLUMES_CONFIRM_PHRASE . '.']);
        }
    }
    $path = sonar_volumes_upload_path();
    $cfg = sonar_volumes_request_config($pdo);
    if ($scanOnly) {
        $cfg['statuses'] = [];
    }
    $read = sonar_volumes_read_or_fail($path, $cfg);

    if ($scanOnly) {
        json_response(200, ['ok' => true, 'scan' => true, 'dry_run' => true, 'file' => $read['stats']]);
    }
    if ($read['stats']['columns']['status'] !== null && $cfg['statuses'] === []) {
        json_response(400, ['error' => 'Wskaż statusy, których wolumeny mają być sumowane (np. In Production, Awarded).']);
    }
    if ($read['stats']['rows_used'] === 0) {
        json_response(400, ['error' => 'W pliku nie znaleziono żadnych poprawnych wierszy z wolumenami (po zastosowaniu filtrów).']);
    }

    // part_selection: {"<part_id>": [lata zaznaczone do nadpisania]} - dotyczy detali w kilku projektach.
    $selected = json_decode((string) ($_POST['part_selection'] ?? '{}'), true);
    $plan = sonar_volumes_build_plan($pdo, $read['volumes'], $cfg, $read['codes_info'], is_array($selected) ? $selected : []);
    if ($dryRun && trim((string) ($_POST['diff_xlsx'] ?? '')) === '1') {
        sonar_volumes_send_xlsx(sonar_volumes_diff_xlsx($plan, $cfg), rl(SONAR_VOLUMES_DIFF_FILENAME));
    }
    $response = [
        'project_updates' => $plan['project_updates'],
        'ok' => true,
        'dry_run' => $dryRun,
        'file' => $read['stats'],
        'summary' => $plan['summary'],
        'year_totals' => $plan['year_totals'],
        'no_data' => $plan['no_data'],
        'partial' => $plan['partial'],
        'without_parts' => $plan['without_parts'],
        'missing_share' => $plan['missing_share'],
        'multi_project' => $plan['multi_project'],
        'skipped_parts' => $plan['skipped_parts'],
        'samples' => $plan['samples'],
    ];
    if ($dryRun) {
        json_response(200, $response);
    }
    if ($plan['summary']['parts_to_update'] === 0) {
        json_response(400, ['error' => 'Żaden detal w projektach nie ma numeru SONAR występującego w pliku — nic do zastąpienia.']);
    }

    $author = user_login_label($auth['user']);
    $batch = date('Ymd_His');
    // Raporty niedopasowań opisują stan bazy sprzed importu — budujemy je przed zapisem.
    $mismatchBytes = null;
    $multiProjectBytes = null;
    try {
        $mismatchBytes = sonar_volumes_report_xlsx($pdo, $plan, $read, $cfg);
        $multiProjectBytes = sonar_volumes_multi_project_xlsx($pdo);
    } catch (Throwable) {
        // raporty dodatkowe nie blokują importu
    }

    $backupFile = data_import_try_backup();
    // Automatyczny scenariusz: zrzut wolumenów produkcyjnych sprzed importu (do porównań).
    try {
        $autoScenario = scenario_create_auto(
            $pdo,
            rl('Automatyczny zrzut wersji produkcyjnej sprzed importu wolumenów SONAR ({when}, {author}). Służy do porównania wolumenów i obciążenia przed / po imporcie.', ['when' => date('Y-m-d H:i'), 'author' => $author])
        );
    } catch (Throwable $e) {
        json_response(500, ['error' => 'Nie udało się utworzyć automatycznego scenariusza sprzed importu — import przerwany: ' . $e->getMessage()]);
    }
    $pdo->beginTransaction();
    try {
        $updated = sonar_volumes_apply_plan($pdo, $plan, $author);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Import nie doszedł do skutku — usuń zbędny scenariusz auto.
        $pdo->prepare('DELETE FROM scenarios WHERE id = ?')->execute([$autoScenario['id']]);
        json_response(500, ['error' => $e->getMessage()]);
    }
    $response['parts_updated'] = $updated;
    $response['auto_scenario'] = $autoScenario;
    $saved = [];
    $reportErrors = [];
    $store = static function (string $kind, string $description, callable $bytes) use ($pdo, $batch, $author, $autoScenario, &$saved, &$reportErrors): void {
        try {
            $saved[] = sonar_report_store($pdo, $batch, $kind, $description, $bytes(), $author, $autoScenario['id']);
        } catch (Throwable $e) {
            $reportErrors[] = (isset(SONAR_REPORT_KINDS[$kind]) ? rl(SONAR_REPORT_KINDS[$kind]['label']) : $kind) . ': ' . $e->getMessage();
        }
    };
    $store('diff', rl('Wolumeny każdego roku przed i po imporcie, EOP przed i po.'), static fn(): string => sonar_volumes_diff_xlsx($plan, $cfg));
    if ($mismatchBytes !== null) {
        $store('mismatch', rl('Detale z bazy bez odpowiednika w pliku i numery z pliku bez odpowiednika w bazie.'), static fn(): string => $mismatchBytes);
    }
    if ($multiProjectBytes !== null) {
        $store('multi_project', rl('Referencje występujące w wielu projektach (stan sprzed importu).'), static fn(): string => $multiProjectBytes);
    }
    $store('load_diff', rl('Maszyny z największymi różnicami obciążenia po imporcie (wzrosty i spadki). Stan przed: scenariusz {name}.', ['name' => $autoScenario['name']]), static function () use ($pdo, $autoScenario, $plan): string {
        [$yearFrom, $yearTo] = sonar_report_year_range($plan);
        $diff = sonar_report_load_diff($pdo, $autoScenario['id'], $yearFrom, $yearTo);
        return sonar_report_load_diff_xlsx($diff, ['imported_at' => date('Y-m-d H:i:s'), 'scenario_name' => $autoScenario['name']]);
    });
    $response['batch'] = $batch;
    $response['saved_reports'] = $saved;
    $response['report_errors'] = $reportErrors;
    $response['diff_report_file'] = null;
    foreach ($saved as $item) {
        if ($item['kind'] === 'diff') {
            $response['diff_report_file'] = $item['filename'];
        }
    }
    $response['backup_file'] = $backupFile;
    $response['backup_at'] = $backupFile !== null ? date('Y-m-d H:i:s') : null;
    json_response(200, $response);
}

/* ---------------------------------------------------------------------- */
/* Raport niedopasowań (baza ↔ plik) i lista referencji w wielu projektach */
/* ---------------------------------------------------------------------- */

function sonar_volumes_send_xlsx(string $bytes, string $filename): void
{
    header_remove('Content-Type');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

function sonar_volumes_report_request(PDO $pdo): void
{
    require_permission($pdo, 'admin_settings.view');
    $path = sonar_volumes_upload_path();
    $cfg = sonar_volumes_request_config($pdo);
    $read = sonar_volumes_read_or_fail($path, $cfg);
    $plan = sonar_volumes_build_plan($pdo, $read['volumes'], $cfg, $read['codes_info']);
    sonar_volumes_send_xlsx(sonar_volumes_report_xlsx($pdo, $plan, $read, $cfg), rl(SONAR_VOLUMES_REPORT_FILENAME));
}

const SONAR_VOLUMES_DIFF_FILENAME = 'sonar_raport_roznic.xlsx';

/** Raport różnic po imporcie: detal / projekt / EOP przed i po / wolumeny każdego roku przed i po. */
function sonar_volumes_diff_xlsx(array $plan, array $cfg): string
{
    $years = $plan['diff_years'];
    $headers = ['alias', 'sap', rl('opis'), rl('projekt'), rl('EOP przed'), rl('EOP po')];
    foreach ($years as $y) {
        $headers[] = rl('wolumen {year} przed', ['year' => $y]);
        $headers[] = rl('wolumen {year} po', ['year' => $y]);
    }
    $headers[] = rl('zmiana');
    $num = static fn(?float $v): int|string => $v === null ? '' : (int) round($v);
    $rows = [];
    $changedRows = 0;
    foreach ($plan['diff_rows'] as $r) {
        $row = [$r['alias'], $r['sap'], $r['free_text'], $r['project'], $r['eop_before'], $r['eop_after']];
        foreach ($years as $y) {
            $row[] = $num($r['years'][$y]['before'] ?? null);
            $row[] = $num($r['years'][$y]['after'] ?? null);
        }
        $row[] = implode('; ', array_map(static fn(string $flag): string => rl($flag), $r['flags']));
        $rows[] = $row;
        if ($r['flags'] !== ['Bez zmian']) {
            $changedRows++;
        }
    }
    $summary = $plan['summary'];
    $summaryRows = [
        [rl('Rok bieżący (od tego roku wolumeny są nadpisywane; lata wcześniejsze bez zmian)'), $plan['current_year']],
        [rl('Wybrane statusy z pliku'), $cfg['statuses'] === [] ? rl('wszystkie') : implode(', ', $cfg['statuses'])],
        [rl('Części (detal w projekcie) nadpisane'), $summary['parts_to_update']],
        [rl('Części ze zmianą wolumenu'), $summary['parts_changed']],
        [rl('Części z wyzerowanym (skasowanym) wolumenem'), $summary['parts_zeroed']],
        [rl('Projekty z przedłużonym EOP'), $summary['eop_extended_projects']],
        [rl('Lata z pliku przed SOP projektu (pominięte)'), $summary['years_before_sop']],
        [rl('Wiersze w arkuszu {sheet} ze zmianą', ['sheet' => rl('Roznice')]), $changedRows],
    ];
    foreach ($plan['project_updates'] as $u) {
        $summaryRows[] = [rl('Przedłużono EOP: {project}', ['project' => $u['project']]), $u['old_eop'] . ' → ' . $u['new_eop']];
    }
    return data_import_xlsx_build([
        ['name' => rl('Roznice'), 'headers' => $headers, 'rows' => $rows],
        ['name' => rl('Podsumowanie'), 'headers' => [rl('pozycja'), rl('wartosc')], 'rows' => $summaryRows],
    ]);
}

function sonar_volumes_reports_dir(): string
{
    return dirname(database_path()) . DIRECTORY_SEPARATOR . 'sonar_reports';
}

/** Zapisuje raport różnic na serwerze (po imporcie nie da się go już odtworzyć). Zwraca nazwę pliku lub null. */
function sonar_volumes_save_diff_report(array $plan, array $cfg): ?string
{
    try {
        $dir = sonar_volumes_reports_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $name = rl('sonar_roznice') . '_' . date('Ymd_His') . '.xlsx';
        if (@file_put_contents($dir . DIRECTORY_SEPARATOR . $name, sonar_volumes_diff_xlsx($plan, $cfg)) === false) {
            return null;
        }
        return $name;
    } catch (Throwable) {
        return null;
    }
}

function sonar_volumes_download_diff_report(PDO $pdo): void
{
    require_permission($pdo, 'admin_settings.view');
    $name = basename((string) ($_GET['file'] ?? ''));
    if (preg_match('/^[A-Za-z0-9_]+_\d{8}_\d{6}\.xlsx$/', $name) !== 1) {
        json_response(400, ['error' => 'Nieprawidłowa nazwa pliku raportu.']);
    }
    $path = sonar_volumes_reports_dir() . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path)) {
        json_response(404, ['error' => 'Nie znaleziono raportu różnic.']);
    }
    sonar_volumes_send_xlsx((string) file_get_contents($path), $name);
}

function sonar_volumes_report_xlsx(PDO $pdo, array $plan, array $read, array $cfg): string
{
    $dbRows = [];
    foreach ($plan['report']['db_unmatched'] as $entry) {
        $dbRows[] = [
            $entry['designation_id'],
            $entry['sap'],
            $entry['alias'],
            $entry['free_text'],
            $entry['codes'],
            sonar_volumes_reason_label($entry['reason']),
            $entry['missing_codes'],
            count($entry['projects']),
            implode('; ', $entry['projects']),
        ];
    }
    $fileRows = [];
    foreach ($plan['report']['file_unmatched'] as $info) {
        $statuses = [];
        foreach ($info['statuses'] ?? [] as $status => $count) {
            $statuses[] = ($status === '' ? '—' : $status) . ': ' . $count;
        }
        $fileRows[] = [
            (string) ($info['code'] ?? ''),
            (string) ($info['name'] ?? ''),
            (string) ($info['part_no'] ?? ''),
            (string) ($info['sap'] ?? ''),
            (int) ($info['rows'] ?? 0),
            isset($info['year_min']) ? ($info['year_min'] === $info['year_max'] ? (string) $info['year_min'] : $info['year_min'] . '–' . $info['year_max']) : '',
            round((float) ($info['volume_all'] ?? 0), 2),
            implode('; ', $statuses),
        ];
    }

    $summary = $plan['summary'];
    $designationsTotal = (int) $pdo->query('SELECT COUNT(*) FROM part_designations')->fetchColumn();
    $summaryRows = [
        [rl('Arkusz pliku'), $read['stats']['sheet']],
        [rl('Wiersz nagłówka'), $read['stats']['header_row']],
        [rl('Wiersze danych w pliku'), $read['stats']['rows_total']],
        [rl('Wiersze uwzględnione (po filtrze statusów)'), $read['stats']['rows_used']],
        [rl('Wybrane statusy'), $cfg['statuses'] === [] ? rl('wszystkie') : implode(', ', $cfg['statuses'])],
        [rl('Numery SONAR w pliku'), $summary['file_codes_all']],
        [rl('Referencje w bazie (lista detali)'), $designationsTotal],
        [rl('Referencje w bazie bez numeru SONAR'), $summary['designations_without_code']],
        [rl('Referencje z bazy bez odpowiednika w pliku (arkusz {sheet})', ['sheet' => rl('Baza_bez_odpowiednika')]), $summary['db_unmatched']],
        [rl('Numery z pliku bez odpowiednika w bazie (arkusz {sheet})', ['sheet' => rl('Plik_bez_odpowiednika')]), $summary['file_codes_unassigned']],
    ];

    return data_import_xlsx_build([
        ['name' => rl('Podsumowanie'), 'headers' => [rl('pozycja'), rl('wartosc')], 'rows' => $summaryRows],
        [
            'name' => rl('Baza_bez_odpowiednika'),
            'headers' => ['id', rl('numer_sap'), 'alias', rl('opis'), rl('numery_sonar_i_udzial'), rl('powod'), rl('brakujace_numery_w_pliku'), rl('liczba_projektow'), rl('projekty')],
            'rows' => $dbRows,
        ],
        [
            'name' => rl('Plik_bez_odpowiednika'),
            'headers' => ['sonar_part_code', 'sonar_part_name', 'customer_part_no', rl('sap_z_pliku'), rl('liczba_wierszy'), rl('lata'), rl('wolumen_suma_wierszy'), rl('statusy')],
            'rows' => $fileRows,
        ],
    ]);
}

function sonar_volumes_multi_project_xlsx(PDO $pdo): string
{
    $designations = [];
    foreach ($pdo->query(
        'SELECT id, sap_number, alias, free_text, designation,
                sonar_part_code, sonar_volume_share, sonar_part_code_2, sonar_volume_share_2,
                sonar_part_code_3, sonar_volume_share_3, sonar_part_code_4, sonar_volume_share_4
         FROM part_designations'
    ) as $row) {
        $designations[(int) $row['id']] = $row;
    }

    $byDesignation = [];
    foreach ($pdo->query(
        'SELECT pt.id AS part_id, pt.designation_id, pt.side, pt.volume_mode,
                p.id AS project_id, p.client, p.name AS project_name, p.status, p.sop, p.eop
         FROM parts pt
         JOIN projects p ON p.id = pt.project_id
         WHERE pt.designation_id IS NOT NULL
         ORDER BY p.client, p.name, pt.id'
    ) as $row) {
        $byDesignation[(int) $row['designation_id']][] = $row;
    }

    $sonarText = static function (array $row): string {
        $parts = [];
        foreach (write_designation_sonar_existing_slots($row) as [$code, $share]) {
            if ($code !== null) {
                $parts[] = $code . ($share !== null ? ' × ' . rtrim(rtrim(number_format($share, 4, '.', ''), '0'), '.') . '%' : '');
            }
        }
        return implode(' + ', $parts);
    };

    $summaryRows = [];
    $detailRows = [];
    foreach ($byDesignation as $designationId => $parts) {
        $projectIds = array_values(array_unique(array_map(static fn(array $p): int => (int) $p['project_id'], $parts)));
        if (count($projectIds) < 2 || !isset($designations[$designationId])) {
            continue;
        }
        $d = $designations[$designationId];
        $projectNames = [];
        foreach ($parts as $p) {
            $projectNames[(int) $p['project_id']] = trim((string) $p['client'] . ' / ' . (string) $p['project_name'] . ' [' . (string) $p['status'] . ']');
            $detailRows[] = [
                $designationId,
                (string) ($d['sap_number'] ?? ''),
                (string) ($d['alias'] ?? ''),
                (string) ($d['free_text'] ?? ''),
                (string) $p['client'],
                (string) $p['project_name'],
                (string) $p['status'],
                (string) $p['sop'],
                (string) $p['eop'],
                (string) ($p['side'] ?? ''),
                (string) $p['volume_mode'],
            ];
        }
        $summaryRows[] = [
            $designationId,
            (string) ($d['sap_number'] ?? ''),
            (string) ($d['alias'] ?? ''),
            (string) ($d['free_text'] ?? ''),
            $sonarText($d),
            count($projectIds),
            implode('; ', array_values($projectNames)),
        ];
    }
    usort($summaryRows, static fn(array $a, array $b): int => [$b[5], $a[1], $a[2]] <=> [$a[5], $b[1], $b[2]]);
    usort($detailRows, static fn(array $a, array $b): int => [$a[1], $a[2], $a[4], $a[5]] <=> [$b[1], $b[2], $b[4], $b[5]]);

    return data_import_xlsx_build([
        [
            'name' => rl('Referencje'),
            'headers' => ['id', rl('numer_sap'), 'alias', rl('opis'), rl('numery_sonar_i_udzial'), rl('liczba_projektow'), rl('projekty')],
            'rows' => $summaryRows,
        ],
        [
            'name' => rl('Szczegoly'),
            'headers' => [rl('id_detalu'), rl('numer_sap'), 'alias', rl('opis'), rl('klient'), rl('projekt'), rl('status_projektu'), 'sop', 'eop', rl('strona'), rl('tryb_wolumenu')],
            'rows' => $detailRows,
        ],
    ]);
}
