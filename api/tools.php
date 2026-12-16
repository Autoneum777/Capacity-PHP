<?php
declare(strict_types=1);

/** Narzędzia (słownik): numery, typ (faza procesu), opis, gniazdowość, wymiary. Wszystkie pola opcjonalne. */

function tool_text_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function tool_public_row(array $row): array
{
    $num = static fn(mixed $v): ?float => $v === null || $v === '' ? null : (float) $v;
    $int = static fn(mixed $v): ?int => $v === null || $v === '' ? null : (int) $v;
    return [
        'id' => (int) $row['id'],
        'number_1' => $row['number_1'] !== null ? (string) $row['number_1'] : null,
        'number_2' => $row['number_2'] !== null ? (string) $row['number_2'] : null,
        'phase_id' => $int($row['phase_id'] ?? null),
        'phase_auto' => (int) ($row['phase_auto'] ?? 0) === 1,
        'phase_name' => isset($row['phase_name']) && $row['phase_name'] !== '' ? (string) $row['phase_name'] : null,
        'description' => $row['description'] !== null ? (string) $row['description'] : null,
        'nests_count' => $int($row['nests_count']),
        'references_count' => $int($row['references_count'] ?? null),
        'width_mm' => $num($row['width_mm']),
        'depth_mm' => $num($row['depth_mm']),
        'height_mm' => $num($row['height_mm']),
        'weight_kg' => $num($row['weight_kg']),
        'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
        'operations_count' => (int) ($row['operations_count'] ?? 0),
        'created_at' => (string) $row['created_at'],
        'updated_at' => (string) $row['updated_at'],
    ];
}

/** Podgląd listy narzędzi: widok maszyn albo projektów (wybór narzędzi w operacji). */
const TOOL_VIEW_PERMISSIONS = ['machines.view', 'projects.view', 'projects.edit', 'calculator.view'];

const TOOL_SELECT = 'SELECT t.*, ph.name AS phase_name,
        (SELECT COUNT(*) FROM operation_tools ot WHERE ot.tool_id = t.id) AS operations_count
    FROM tools t LEFT JOIN process_phases ph ON ph.id = t.phase_id';

/** Etykieta narzędzia: numer wewnętrzny / SAP (albo #id, gdy oba puste). */
function tool_label_text(array $row): string
{
    $parts = [];
    foreach (['number_1', 'number_2'] as $key) {
        $value = trim((string) ($row[$key] ?? ''));
        if ($value !== '') {
            $parts[] = $value;
        }
    }
    return $parts === [] ? '#' . (int) $row['id'] : implode(' / ', $parts);
}

/**
 * Narzędzia przypisane do operacji: [operation_id => [ {id, number_1, number_2, phase_id, phase_name, label}, ... ]].
 *
 * @param int[] $operationIds
 * @return array<int, array<int, array<string, mixed>>>
 */
function operation_tools_map(PDO $pdo, array $operationIds): array
{
    $map = [];
    $operationIds = array_values(array_unique(array_map('intval', $operationIds)));
    foreach (array_chunk($operationIds, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $pdo->prepare(
            "SELECT ot.operation_id, t.id, t.number_1, t.number_2, t.phase_id, ph.name AS phase_name
             FROM operation_tools ot
             JOIN tools t ON t.id = ot.tool_id
             LEFT JOIN process_phases ph ON ph.id = t.phase_id
             WHERE ot.operation_id IN ($marks)
             ORDER BY COALESCE(t.number_1, '') COLLATE NOCASE, COALESCE(t.number_2, '') COLLATE NOCASE, t.id"
        );
        $stmt->execute($chunk);
        foreach ($stmt as $row) {
            $map[(int) $row['operation_id']][] = [
                'id' => (int) $row['id'],
                'number_1' => $row['number_1'] !== null ? (string) $row['number_1'] : null,
                'number_2' => $row['number_2'] !== null ? (string) $row['number_2'] : null,
                'phase_id' => $row['phase_id'] !== null ? (int) $row['phase_id'] : null,
                'phase_name' => $row['phase_name'] !== null ? (string) $row['phase_name'] : null,
                'label' => tool_label_text($row),
            ];
        }
    }
    return $map;
}

/** Lista id narzędzi z żądania (liczby dodatnie, bez duplikatów). */
function tool_request_ids(mixed $raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $ids = [];
    foreach ($raw as $value) {
        if (is_numeric($value) && (int) $value > 0) {
            $ids[(int) $value] = true;
        }
    }
    return array_keys($ids);
}

/** Zastępuje narzędzia operacji podaną listą (nieistniejące id → błąd 400). */
function operation_tools_replace(PDO $pdo, int $operationId, array $toolIds): void
{
    $toolIds = tool_request_ids($toolIds);
    if ($toolIds !== []) {
        $marks = implode(',', array_fill(0, count($toolIds), '?'));
        $check = $pdo->prepare("SELECT COUNT(*) FROM tools WHERE id IN ($marks)");
        $check->execute($toolIds);
        if ((int) $check->fetchColumn() !== count($toolIds)) {
            throw new InvalidArgumentException('Wybrane narzędzie nie istnieje (mogło zostać usunięte). Odśwież listę narzędzi.');
        }
    }
    $pdo->prepare('DELETE FROM operation_tools WHERE operation_id = ?')->execute([$operationId]);
    $insert = $pdo->prepare('INSERT INTO operation_tools (operation_id, tool_id) VALUES (?, ?)');
    foreach ($toolIds as $toolId) {
        $insert->execute([$operationId, $toolId]);
    }
}

/** Narzędzia bez typu dostają fazę procesu operacji, do której są przypisane (ustawiony typ nie jest nadpisywany). */
function operation_tools_apply_phase(PDO $pdo, int $operationId, int $phaseId): void
{
    if ($phaseId <= 0) {
        return;
    }
    $pdo->prepare(
        "UPDATE tools SET phase_id = ?, phase_auto = 1, updated_at = ?
         WHERE phase_id IS NULL AND id IN (SELECT tool_id FROM operation_tools WHERE operation_id = ?)"
    )->execute([$phaseId, date('Y-m-d H:i:s'), $operationId]);
}

function tool_rows(PDO $pdo): array
{
    $rows = [];
    foreach ($pdo->query(TOOL_SELECT . ' ORDER BY COALESCE(t.number_1, \'\') COLLATE NOCASE, COALESCE(t.number_2, \'\') COLLATE NOCASE, t.id') as $row) {
        $rows[] = tool_public_row($row);
    }
    return $rows;
}

function tool_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(TOOL_SELECT . ' WHERE t.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? tool_public_row($row) : null;
}

/** Tekst opcjonalny: pusty → NULL; za długi → błąd 400. */
function tool_optional_text(array $body, string $key, int $max, string $label): ?string
{
    $value = trim((string) ($body[$key] ?? ''));
    if ($value === '') {
        return null;
    }
    if (tool_text_len($value) > $max) {
        json_response(400, ['error' => $label . ' jest za długie (maks. ' . $max . ' znaków)']);
    }
    return $value;
}

/** Liczba opcjonalna (przecinek lub kropka): pusta → NULL; ujemna / nieliczbowa → błąd 400. */
function tool_optional_number(array $body, string $key, string $label): ?float
{
    $raw = $body[$key] ?? null;
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return null;
    }
    $text = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
    if (!is_numeric($text) || (float) $text < 0 || (float) $text > 1_000_000) {
        json_response(400, ['error' => $label . ': podaj liczbę nieujemną']);
    }
    return (float) $text;
}

/** Liczba całkowita opcjonalna 1..999: pusta → NULL. */
function tool_optional_count(array $body, string $key, string $label): ?int
{
    $raw = $body[$key] ?? null;
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return null;
    }
    if (!is_numeric($raw) || (float) $raw != floor((float) $raw) || (int) $raw < 1 || (int) $raw > 999) {
        json_response(400, ['error' => $label . ': podaj liczbę całkowitą od 1 do 999']);
    }
    return (int) $raw;
}

/** Faza procesu (typ narzędzia): pusta → NULL; nieistniejąca → błąd 400. */
function tool_optional_phase(PDO $pdo, array $body): ?int
{
    $raw = $body['phase_id'] ?? null;
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return null;
    }
    if (!is_numeric($raw) || (int) $raw < 1) {
        json_response(400, ['error' => 'Typ: wybierz fazę procesu z listy']);
    }
    $check = $pdo->prepare('SELECT id FROM process_phases WHERE id = ?');
    $check->execute([(int) $raw]);
    if (!$check->fetch()) {
        json_response(400, ['error' => 'Typ: wybrana faza procesu nie istnieje']);
    }
    return (int) $raw;
}

function tool_save(PDO $pdo, ?int $id): void
{
    $creating = $id === null;
    // Nowe narzędzie można utworzyć także z poziomu operacji (uprawnienie edycji projektów); edycja wymaga uprawnień do maszyn.
    if ($creating) {
        require_any_permission($pdo, ['machines.edit', 'projects.edit']);
    } else {
        require_permission($pdo, 'machines.edit');
    }
    $body = request_json();

    $values = [
        tool_optional_text($body, 'number_1', 100, 'Numer narzędzia wewnętrzny'),
        tool_optional_text($body, 'number_2', 100, 'SAP'),
        tool_optional_phase($pdo, $body),
        tool_optional_text($body, 'description', 2000, 'Opis'),
        tool_optional_count($body, 'nests_count', 'Liczba gniazd (łącznie)'),
        tool_optional_count($body, 'references_count', 'Liczba referencji z narzędzia'),
        tool_optional_number($body, 'width_mm', 'Szerokość'),
        tool_optional_number($body, 'depth_mm', 'Głębokość'),
        tool_optional_number($body, 'height_mm', 'Wysokość'),
        tool_optional_number($body, 'weight_kg', 'Waga'),
        tool_optional_text($body, 'notes', 4000, 'Uwagi'),
    ];
    $now = date('Y-m-d H:i:s');

    if ($creating) {
        $pdo->prepare(
            'INSERT INTO tools (number_1, number_2, phase_id, description, nests_count, references_count, width_mm, depth_mm, height_mm, weight_kg, notes, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$values, $now, $now]);
        $id = (int) $pdo->lastInsertId();
    } else {
        $check = $pdo->prepare('SELECT id FROM tools WHERE id = ?');
        $check->execute([$id]);
        if (!$check->fetch()) {
            json_response(404, ['error' => 'Nie znaleziono narzędzia']);
        }
        // Ręczna zmiana typu kasuje znacznik „typ nadany z fazy operacji”.
        $pdo->prepare('UPDATE tools SET phase_auto = 0 WHERE id = ? AND phase_id IS NOT ?')->execute([$id, $values[2]]);
        $pdo->prepare(
            'UPDATE tools SET number_1 = ?, number_2 = ?, phase_id = ?, description = ?, nests_count = ?, references_count = ?,
                    width_mm = ?, depth_mm = ?, height_mm = ?, weight_kg = ?, notes = ?, updated_at = ? WHERE id = ?'
        )->execute([...$values, $now, $id]);
    }
    json_response($creating ? 201 : 200, tool_row($pdo, (int) $id));
}

function handle_tools(string $method, string $path): bool
{
    if ($method === 'GET' && $path === '/admin/tools-export.xlsx') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        require_permission($pdo, 'admin_settings.view');
        tools_export_response($pdo);
        return true;
    }
    if ($method === 'POST' && $path === '/admin/tools-import') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        tools_import_run_request($pdo);
        return true;
    }

    if ($path === '/tools/phases' && $method === 'GET') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        require_any_permission($pdo, TOOL_VIEW_PERMISSIONS);
        $rows = [];
        foreach ($pdo->query('SELECT id, name FROM process_phases ORDER BY name COLLATE NOCASE') as $row) {
            $rows[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        json_response(200, $rows);
        return true;
    }

    // Pozycje „operacja × narzędzie” (dla filtra wymiarów w kalkulatorze): operacja z 2 narzędziami = 2 pozycje.
    if ($path === '/tools/operations' && $method === 'GET') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        require_any_permission($pdo, TOOL_VIEW_PERMISSIONS);
        $rows = [];
        foreach ($pdo->query(
            "SELECT ot.operation_id, ot.tool_id, t.number_1, t.number_2, t.width_mm, t.depth_mm, t.height_mm,
                    p.client, p.name AS project, p.status AS project_status,
                    COALESCE(NULLIF(pd.alias, ''), pt.designation) AS part_label, COALESCE(pd.sap_number, '') AS sap,
                    ph.name AS phase_name, m.internal_number AS machine
             FROM operation_tools ot
             JOIN tools t ON t.id = ot.tool_id
             JOIN operations o ON o.id = ot.operation_id
             JOIN parts pt ON pt.id = o.part_id
             JOIN projects p ON p.id = o.project_id
             JOIN machines m ON m.id = o.machine_id
             JOIN process_phases ph ON ph.id = o.phase_id
             LEFT JOIN part_designations pd ON pd.id = pt.designation_id
             WHERE o.is_active = 1
             ORDER BY p.client COLLATE NOCASE, p.name COLLATE NOCASE, o.id, t.id"
        ) as $r) {
            $num = static fn(mixed $v): ?float => $v === null || $v === '' ? null : (float) $v;
            $rows[] = [
                'operation_id' => (int) $r['operation_id'],
                'tool_id' => (int) $r['tool_id'],
                'tool_label' => tool_label_text(['id' => $r['tool_id'], 'number_1' => $r['number_1'], 'number_2' => $r['number_2']]),
                'width_mm' => $num($r['width_mm']),
                'depth_mm' => $num($r['depth_mm']),
                'height_mm' => $num($r['height_mm']),
                'client' => (string) $r['client'],
                'project' => (string) $r['project'],
                'project_status' => (string) $r['project_status'],
                'part_label' => (string) $r['part_label'],
                'sap' => (string) $r['sap'],
                'phase_name' => (string) $r['phase_name'],
                'machine' => (string) $r['machine'],
            ];
        }
        json_response(200, $rows);
        return true;
    }

    if ($path === '/tools') {
        if ($method === 'GET') {
            $pdo = open_database();
            bootstrap_admin($pdo);
            require_any_permission($pdo, TOOL_VIEW_PERMISSIONS);
            json_response(200, tool_rows($pdo));
            return true;
        }
        if ($method === 'POST') {
            $pdo = open_database();
            bootstrap_admin($pdo);
            tool_save($pdo, null);
            return true;
        }
        return false;
    }

    if (preg_match('#^/tools/(\d+)$#', $path, $match) !== 1) {
        return false;
    }
    $id = (int) $match[1];
    if ($method === 'GET') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        require_any_permission($pdo, TOOL_VIEW_PERMISSIONS);
        $row = tool_row($pdo, $id);
        if ($row === null) {
            json_response(404, ['error' => 'Nie znaleziono narzędzia']);
        }
        json_response(200, $row);
        return true;
    }
    if ($method === 'PUT') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        tool_save($pdo, $id);
        return true;
    }
    if ($method === 'DELETE') {
        $pdo = open_database();
        bootstrap_admin($pdo);
        require_permission($pdo, 'machines.edit');
        $check = $pdo->prepare('SELECT id FROM tools WHERE id = ?');
        $check->execute([$id]);
        if (!$check->fetch()) {
            json_response(404, ['error' => 'Nie znaleziono narzędzia']);
        }
        $pdo->prepare('DELETE FROM tools WHERE id = ?')->execute([$id]);
        write_no_content();
        return true;
    }
    return false;
}

require_once __DIR__ . '/tools_import.php';
