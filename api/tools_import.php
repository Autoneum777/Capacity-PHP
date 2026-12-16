<?php
declare(strict_types=1);

require_once __DIR__ . '/tools.php';
require_once __DIR__ . '/data_import.php';

/*
 * Administracja: eksport i import narzędzi (Excel).
 *
 * GET  /admin/tools-export.xlsx — wszystkie narzędzia (arkusz „Narzedzia” + instrukcja); plik jest też szablonem importu.
 * POST /admin/tools-import      — pola: file (.xlsx), confirm (IMPORTUJ_NARZEDZIA / IMPORT_TOOLS).
 *
 * Import tylko dodaje i aktualizuje (nic nie jest usuwane). Narzędzie jest rozpoznawane po kolumnie id,
 * a gdy id jest puste lub nieznane — po numerze wewnętrznym (bez względu na wielkość liter); w innym razie powstaje nowe.
 * Puste komórki czyszczą pole (plik z eksportu jest pełnym obrazem narzędzia). Typ = nazwa fazy procesu z listy w aplikacji.
 */

const TOOLS_IMPORT_CONFIRM_PHRASE = 'IMPORTUJ_NARZEDZIA';
const TOOLS_IMPORT_CONFIRM_PHRASE_EN = 'IMPORT_TOOLS';
const TOOLS_EXPORT_FILENAME = 'narzedzia.xlsx';
const TOOLS_EXPORT_SHEET = 'Narzedzia';
const TOOLS_EXPORT_HEADERS = [
    'id', 'numer_wewnetrzny', 'sap', 'typ_faza_procesu', 'opis', 'liczba_gniazd', 'liczba_referencji',
    'szerokosc_mm', 'glebokosc_mm', 'wysokosc_mm', 'waga_kg', 'uwagi',
];

function tools_import_instruction_rows(string $locale): array
{
    if ($locale === 'pl') {
        return [
            ['Arkusz Narzedzia: id (identyfikator narzędzia — NIE zmieniaj; puste = nowe narzędzie), numer_wewnetrzny, sap, typ_faza_procesu (nazwa fazy procesu z aplikacji, np. Formowanie), opis, liczba_gniazd (łącznie), liczba_referencji (z narzędzia), szerokosc_mm, glebokosc_mm, wysokosc_mm, waga_kg, uwagi. Żadne pole nie jest obowiązkowe.'],
            ['Narzędzie jest rozpoznawane po kolumnie id; gdy id jest puste lub nieznane — po numerze wewnętrznym; w innym razie powstaje nowe. Puste komórki czyszczą wartość pola. Liczba gniazd i referencji: liczba całkowita 1–999; wymiary i waga: liczby nieujemne (przecinek lub kropka).'],
            ['Import tylko dodaje/aktualizuje — nic nie jest usuwane. Wiersz z nieznaną fazą procesu lub niepoprawną liczbą jest pomijany i opisany w raporcie z importu. Potwierdzenie: IMPORTUJ_NARZEDZIA lub IMPORT_TOOLS.'],
        ];
    }
    if ($locale === 'de') {
        return [
            ['Blatt Narzedzia: id (Werkzeug-ID — NICHT ändern; leer = neues Werkzeug), numer_wewnetrzny (interne Nummer), sap, typ_faza_procesu (Name der Prozessphase aus der Anwendung, z. B. Formowanie), opis (Beschreibung), liczba_gniazd (Nester gesamt), liczba_referencji (Referenzen aus dem Werkzeug), szerokosc_mm, glebokosc_mm, wysokosc_mm, waga_kg, uwagi (Bemerkungen). Kein Feld ist Pflicht.'],
            ['Ein Werkzeug wird über id erkannt; ist id leer/unbekannt — über die interne Nummer; sonst wird ein neues angelegt. Leere Zellen leeren das Feld. Nester und Referenzen: ganze Zahl 1–999; Maße und Gewicht: nichtnegative Zahlen (Komma oder Punkt).'],
            ['Der Import fügt nur hinzu/aktualisiert — nichts wird gelöscht. Zeilen mit unbekannter Prozessphase oder ungültiger Zahl werden übersprungen und im Importbericht aufgeführt. Bestätigung: IMPORT_TOOLS oder IMPORTUJ_NARZEDZIA.'],
        ];
    }
    return [
        ['Sheet Narzedzia: id (tool id — do NOT change; empty = new tool), numer_wewnetrzny (internal number), sap, typ_faza_procesu (name of a process phase from the application, e.g. Formowanie), opis (description), liczba_gniazd (total nests), liczba_referencji (references from the tool), szerokosc_mm, glebokosc_mm, wysokosc_mm, waga_kg, uwagi (notes). No field is required.'],
        ['A tool is matched by id; if id is empty/unknown — by internal number; otherwise a new tool is created. Empty cells clear the field. Nests and references: integer 1–999; dimensions and weight: non-negative numbers (comma or dot).'],
        ['The import only adds/updates — nothing is deleted. A row with an unknown process phase or an invalid number is skipped and listed in the import report. Confirmation: IMPORT_TOOLS or IMPORTUJ_NARZEDZIA.'],
    ];
}

function tools_export_response(PDO $pdo): void
{
    $locale = import_request_locale();
    $rows = [];
    foreach (tool_rows($pdo) as $tool) {
        $rows[] = [
            $tool['id'],
            (string) ($tool['number_1'] ?? ''),
            (string) ($tool['number_2'] ?? ''),
            (string) ($tool['phase_name'] ?? ''),
            (string) ($tool['description'] ?? ''),
            $tool['nests_count'] ?? '',
            $tool['references_count'] ?? '',
            $tool['width_mm'] ?? '',
            $tool['depth_mm'] ?? '',
            $tool['height_mm'] ?? '',
            $tool['weight_kg'] ?? '',
            (string) ($tool['notes'] ?? ''),
        ];
    }
    $bytes = data_import_xlsx_build([
        ['name' => TOOLS_EXPORT_SHEET, 'headers' => TOOLS_EXPORT_HEADERS, 'rows' => $rows],
        ['name' => BUNDLE_README_SHEET, 'headers' => [import_readme_header($locale)], 'rows' => tools_import_instruction_rows($locale)],
    ]);
    header_remove('Content-Type');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . TOOLS_EXPORT_FILENAME . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
}

function tools_import_confirm_ok(string $confirm): bool
{
    return $confirm === TOOLS_IMPORT_CONFIRM_PHRASE || $confirm === TOOLS_IMPORT_CONFIRM_PHRASE_EN;
}

/** Liczba z komórki (przecinek lub kropka). Zwraca [wartość|null, błąd?]. */
function tools_import_number(mixed $cell, string $label, bool $integer): array
{
    $text = str_replace([' ', "\u{00A0}"], '', data_import_str($cell));
    if ($text === '') {
        return [null, false];
    }
    $text = str_replace(',', '.', $text);
    if (!is_numeric($text)) {
        return [null, true];
    }
    $value = (float) $text;
    if ($integer) {
        if ($value != floor($value) || $value < 1 || $value > 999) {
            return [null, true];
        }
        return [(int) $value, false];
    }
    if ($value < 0 || $value > 1_000_000) {
        return [null, true];
    }
    return [$value, false];
}

/**
 * Importuje jeden wiersz. Zwraca 'created' | 'updated' | 'unchanged' | 'skipped' | 'empty'; powody pominięć trafiają do $errors.
 *
 * @param array<string, int> $phaseIds nazwa fazy (małe litery) => id
 * @param array<int, bool> $existingIds
 * @param array<string, int> $byNumber numer wewnętrzny (małe litery) => id
 */
function tools_import_row(PDO $pdo, array $row, int $rowNum, array $phaseIds, array &$existingIds, array &$byNumber, array &$errors): string
{
    $get = static fn(string $key): mixed => $row[$key] ?? null;
    $number1 = data_import_str($get('numer_wewnetrzny'));
    $number2 = data_import_str($get('sap'));
    $description = data_import_str($get('opis'));
    $notes = data_import_str($get('uwagi'));
    $phaseName = data_import_str($get('typ_faza_procesu'));

    $rowIsEmpty = true;
    foreach (TOOLS_EXPORT_HEADERS as $header) {
        if (data_import_str($get($header)) !== '') {
            $rowIsEmpty = false;
            break;
        }
    }
    if ($rowIsEmpty) {
        return 'empty';
    }

    foreach ([['numer_wewnetrzny', $number1, 100], ['sap', $number2, 100], ['opis', $description, 2000], ['uwagi', $notes, 4000]] as [$label, $value, $max]) {
        if (tool_text_len($value) > $max) {
            $errors[] = "Narzędzia, wiersz {$rowNum}: pole {$label} jest za długie (maks. {$max} znaków) — pominięto.";
            return 'skipped';
        }
    }

    $phaseId = null;
    if ($phaseName !== '') {
        $phaseId = $phaseIds[mb_strtolower($phaseName)] ?? null;
        if ($phaseId === null) {
            $errors[] = "Narzędzia, wiersz {$rowNum}: nieznana faza procesu „{$phaseName}” — pominięto.";
            return 'skipped';
        }
    }

    $numbers = [];
    foreach ([
        ['liczba_gniazd', true], ['liczba_referencji', true],
        ['szerokosc_mm', false], ['glebokosc_mm', false], ['wysokosc_mm', false], ['waga_kg', false],
    ] as [$header, $integer]) {
        [$value, $bad] = tools_import_number($get($header), $header, $integer);
        if ($bad) {
            $errors[] = "Narzędzia, wiersz {$rowNum}: niepoprawna wartość w kolumnie {$header} — pominięto.";
            return 'skipped';
        }
        $numbers[$header] = $value;
    }

    $values = [
        $number1 !== '' ? $number1 : null,
        $number2 !== '' ? $number2 : null,
        $phaseId,
        $description !== '' ? $description : null,
        $numbers['liczba_gniazd'],
        $numbers['liczba_referencji'],
        $numbers['szerokosc_mm'],
        $numbers['glebokosc_mm'],
        $numbers['wysokosc_mm'],
        $numbers['waga_kg'],
        $notes !== '' ? $notes : null,
    ];

    $toolId = null;
    $idText = preg_replace('/\.0+$/', '', data_import_str($get('id'))) ?? '';
    if ($idText !== '' && ctype_digit($idText) && isset($existingIds[(int) $idText])) {
        $toolId = (int) $idText;
    } elseif ($number1 !== '' && isset($byNumber[mb_strtolower($number1)])) {
        $toolId = $byNumber[mb_strtolower($number1)];
    }

    $now = date('Y-m-d H:i:s');
    if ($toolId === null) {
        $pdo->prepare(
            'INSERT INTO tools (number_1, number_2, phase_id, description, nests_count, references_count, width_mm, depth_mm, height_mm, weight_kg, notes, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$values, $now, $now]);
        $newId = (int) $pdo->lastInsertId();
        $existingIds[$newId] = true;
        if ($number1 !== '') {
            $byNumber[mb_strtolower($number1)] = $newId;
        }
        return 'created';
    }

    $current = $pdo->prepare(
        'SELECT number_1, number_2, phase_id, description, nests_count, references_count, width_mm, depth_mm, height_mm, weight_kg, notes
         FROM tools WHERE id = ?'
    );
    $current->execute([$toolId]);
    $old = array_values($current->fetch() ?: []);
    $same = count($old) === count($values);
    foreach ($values as $i => $value) {
        $was = $old[$i] ?? null;
        $equal = ($value === null || $was === null)
            ? ($value === null && $was === null)
            : (is_numeric($value) && is_numeric($was) ? abs((float) $value - (float) $was) < 1e-9 : (string) $value === (string) $was);
        if (!$equal) {
            $same = false;
            break;
        }
    }
    if ($same) {
        return 'unchanged';
    }
    $pdo->prepare('UPDATE tools SET phase_auto = 0 WHERE id = ? AND phase_id IS NOT ?')->execute([$toolId, $values[2]]);
    $pdo->prepare(
        'UPDATE tools SET number_1 = ?, number_2 = ?, phase_id = ?, description = ?, nests_count = ?, references_count = ?,
                width_mm = ?, depth_mm = ?, height_mm = ?, weight_kg = ?, notes = ?, updated_at = ? WHERE id = ?'
    )->execute([...$values, $now, $toolId]);
    if ($number1 !== '') {
        $byNumber[mb_strtolower($number1)] = $toolId;
    }
    return 'updated';
}

function tools_import_run_request(PDO $pdo): void
{
    require_permission($pdo, 'admin_database.edit');
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 0 && $_POST === [] && $_FILES === []) {
        json_response(413, ['error' => 'Plik jest za duży dla limitu przesyłania PHP.']);
    }
    $confirm = data_import_str($_POST['confirm'] ?? null);
    if (!tools_import_confirm_ok($confirm)) {
        json_response(400, ['error' => 'Confirm import: send form field confirm with exactly ' . TOOLS_IMPORT_CONFIRM_PHRASE_EN . ' or ' . TOOLS_IMPORT_CONFIRM_PHRASE . '.']);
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
    try {
        $sheets = bundle_read_xlsx($path);
    } catch (Throwable $e) {
        json_response(400, ['error' => $e->getMessage()]);
    }
    $rows = $sheets[TOOLS_EXPORT_SHEET] ?? null;
    if (!is_array($rows)) {
        json_response(400, ['error' => 'W pliku nie znaleziono arkusza „' . TOOLS_EXPORT_SHEET . '”.']);
    }

    $phaseIds = [];
    foreach ($pdo->query('SELECT id, name FROM process_phases') as $phase) {
        $phaseIds[mb_strtolower(trim((string) $phase['name']))] = (int) $phase['id'];
    }
    $existingIds = [];
    $byNumber = [];
    foreach ($pdo->query('SELECT id, number_1 FROM tools ORDER BY id') as $tool) {
        $existingIds[(int) $tool['id']] = true;
        $number = trim((string) ($tool['number_1'] ?? ''));
        if ($number !== '' && !isset($byNumber[mb_strtolower($number)])) {
            $byNumber[mb_strtolower($number)] = (int) $tool['id'];
        }
    }

    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'empty' => 0];
    $errors = [];
    $backupFile = data_import_try_backup();

    $pdo->beginTransaction();
    try {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $result = tools_import_row($pdo, $row, $i + 2, $phaseIds, $existingIds, $byNumber, $errors);
            $counts[$result]++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(500, ['error' => $e->getMessage()]);
    }

    json_response(200, [
        'ok' => true,
        'created' => $counts['created'],
        'updated' => $counts['updated'],
        'unchanged' => $counts['unchanged'],
        'skipped' => $counts['skipped'],
        'errors' => $errors,
        'backup_file' => $backupFile,
        'backup_at' => $backupFile !== null ? date('Y-m-d H:i:s') : null,
    ]);
}
