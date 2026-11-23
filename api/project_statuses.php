<?php
declare(strict_types=1);

/** Statusy wbudowane (kod zapisany w projects.status). Własne statusy mają kod custom_<id>. */
const PROJECT_STATUS_ACTIVE = 'active';

function project_status_row_out(array $row, bool $withCount = false): array
{
    $out = [
        'id' => (int) $row['id'],
        'code' => (string) $row['code'],
        'name' => (string) $row['name'],
        'sort_order' => (int) $row['sort_order'],
        'is_system' => (int) $row['is_system'] === 1 ? 1 : 0,
        'default_in_calculator' => (int) $row['default_in_calculator'] === 1 ? 1 : 0,
        'badge_label' => project_status_badge_label($row['badge_label'] ?? ''),
        'badge_color' => project_status_badge_color($row['badge_color'] ?? ''),
        'badge_position' => project_status_badge_position($row['badge_position'] ?? ''),
        'chart_color_prod' => project_status_chart_color($row['chart_color_prod'] ?? '', '#b8c400'),
        'chart_color_contract' => project_status_chart_color($row['chart_color_contract'] ?? '', '#f59b47'),
    ];
    if ($withCount) {
        $out['project_count'] = (int) ($row['project_count'] ?? 0);
    }
    return $out;
}

/** Lista statusów w kolejności ustawionej w administracji. */
function project_status_rows(PDO $pdo, bool $withCount = false): array
{
    $sql = $withCount
        ? 'SELECT ps.*, (SELECT COUNT(*) FROM projects p WHERE p.status = ps.code) AS project_count
           FROM project_statuses ps ORDER BY ps.sort_order, ps.id'
        : 'SELECT * FROM project_statuses ORDER BY sort_order, id';
    $rows = [];
    foreach ($pdo->query($sql) as $row) {
        $rows[] = project_status_row_out($row, $withCount);
    }
    return $rows;
}

/** Uzupełnia statusy wbudowane i kody używane przez projekty (np. po imporcie starej paczki bez arkusza project_statuses). */
function project_status_ensure_defaults(PDO $pdo): void
{
    $pdo->exec(
        "INSERT OR IGNORE INTO project_statuses (code, name, sort_order, is_system, default_in_calculator) VALUES
           ('active', 'Aktywny', 1, 1, 0),
           ('inactive', 'Nieaktywny', 2, 1, 0),
           ('RFQ', 'RFQ', 3, 1, 1)"
    );
    $next = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM project_statuses')->fetchColumn();
    $insert = $pdo->prepare('INSERT OR IGNORE INTO project_statuses (code, name, sort_order, is_system, default_in_calculator) VALUES (?, ?, ?, 0, 0)');
    foreach ($pdo->query('SELECT DISTINCT status FROM projects WHERE status NOT IN (SELECT code FROM project_statuses)')->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $insert->execute([(string) $code, (string) $code, ++$next]);
    }
    $pdo->exec(
        "UPDATE project_statuses
         SET badge_label = 'RFQ', badge_color = '#A4C400', badge_position = 'top-right'
         WHERE LOWER(code) = 'rfq' AND TRIM(COALESCE(badge_label, '')) = '' AND TRIM(COALESCE(badge_color, '')) = ''"
    );
}

function project_status_badge_label(mixed $raw): string
{
    $text = trim((string) ($raw ?? ''));
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, 3);
    }
    return substr($text, 0, 3);
}

function project_status_badge_color(mixed $raw): string
{
    $text = trim((string) ($raw ?? ''));
    return preg_match('/^#[0-9A-Fa-f]{6}$/', $text) === 1 ? strtolower($text) : '#a4c400';
}

function project_status_chart_color(mixed $raw, string $fallback): string
{
    $text = trim((string) ($raw ?? ''));
    return preg_match('/^#[0-9A-Fa-f]{6}$/', $text) === 1 ? strtolower($text) : $fallback;
}

function project_status_badge_position(mixed $raw): string
{
    $text = trim((string) ($raw ?? ''));
    return in_array($text, ['top-left', 'top-right', 'bottom-left', 'bottom-right'], true) ? $text : 'top-right';
}

/** Znaczniki do narysowania na kafelku: kod statusu → opis, kolor, róg. Pusty opis = brak znacznika. */
function project_status_badge_map(PDO $pdo): array
{
    $map = [];
    foreach ($pdo->query('SELECT code, badge_label, badge_color, badge_position FROM project_statuses') as $row) {
        $label = project_status_badge_label($row['badge_label'] ?? '');
        if ($label === '') {
            continue;
        }
        $map[strtolower((string) $row['code'])] = [
            'code' => (string) $row['code'],
            'label' => $label,
            'color' => project_status_badge_color($row['badge_color'] ?? ''),
            'position' => project_status_badge_position($row['badge_position'] ?? ''),
        ];
    }
    return $map;
}

/** Status inny niż „active” (puste = brak informacji, nie liczy się jako inny). */
function project_status_is_other(mixed $status): bool
{
    $text = strtolower(trim((string) ($status ?? '')));
    return $text !== '' && $text !== PROJECT_STATUS_ACTIVE;
}

/** Zamienia kod/alias z requestu na kod z tabeli statusów. Pusta wartość = $fallback. */
function project_status_normalize(PDO $pdo, mixed $raw, string $fallback = PROJECT_STATUS_ACTIVE): string
{
    $text = trim((string) ($raw ?? ''));
    if ($text === '') {
        return $fallback;
    }
    $aliases = ['aktywne' => 'active', 'aktywny' => 'active', 'nieaktywne' => 'inactive', 'nieaktywny' => 'inactive'];
    $lower = strtolower($text);
    $wanted = $aliases[$lower] ?? $lower;
    foreach ($pdo->query('SELECT code FROM project_statuses') as $row) {
        if (strtolower((string) $row['code']) === $wanted) {
            return (string) $row['code'];
        }
    }
    json_response(400, ['error' => 'Nieznany status projektu.']);
}

/** Kody statusów z parametru ?statuses=… (puste = bez filtra). */
function query_project_statuses(PDO $pdo): array
{
    $raw = trim((string) ($_GET['statuses'] ?? $_GET['status'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $known = [];
    foreach ($pdo->query('SELECT code FROM project_statuses') as $row) {
        $known[strtolower((string) $row['code'])] = (string) $row['code'];
    }
    $aliases = ['aktywne' => 'active', 'aktywny' => 'active', 'nieaktywne' => 'inactive', 'nieaktywny' => 'inactive'];
    $out = [];
    foreach (preg_split('/[,;]+/', $raw) ?: [] as $part) {
        $token = strtolower(trim($part));
        $token = $aliases[$token] ?? $token;
        if (isset($known[$token])) {
            $out[] = $known[$token];
        }
    }
    return array_values(array_unique($out));
}

function admin_project_status_save(PDO $pdo, array $body, ?int $id): array
{
    $existing = null;
    if ($id !== null) {
        $stmt = $pdo->prepare('SELECT * FROM project_statuses WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            json_response(404, ['error' => 'Not found']);
        }
    }
    $isSystem = $existing !== null && (int) $existing['is_system'] === 1;
    $name = array_key_exists('name', $body) ? trim((string) $body['name']) : (string) ($existing['name'] ?? '');
    if ($isSystem) {
        $name = (string) $existing['name'];
    }
    if ($name === '') {
        json_response(400, ['error' => 'Podaj nazwę statusu.']);
    }
    $dup = $pdo->prepare('SELECT 1 FROM project_statuses WHERE LOWER(name) = LOWER(?) AND id <> ?');
    $dup->execute([$name, $id ?? 0]);
    if ($dup->fetchColumn()) {
        json_response(400, ['error' => 'Status o takiej nazwie już istnieje']);
    }
    $default = array_key_exists('default_in_calculator', $body)
        ? (($body['default_in_calculator'] === true || $body['default_in_calculator'] === 1 || $body['default_in_calculator'] === '1') ? 1 : 0)
        : (int) ($existing['default_in_calculator'] ?? 0);
    $isActive = $existing !== null && strtolower((string) $existing['code']) === PROJECT_STATUS_ACTIVE;
    if ($isActive) {
        $default = 0;
    }
    $badgeLabel = $isActive ? '' : (array_key_exists('badge_label', $body) ? project_status_badge_label($body['badge_label']) : project_status_badge_label($existing['badge_label'] ?? ''));
    $badgeColor = $isActive ? '#A4C400' : (array_key_exists('badge_color', $body) ? project_status_badge_color($body['badge_color']) : project_status_badge_color($existing['badge_color'] ?? ''));
    $badgePosition = $isActive ? 'top-right' : (array_key_exists('badge_position', $body) ? project_status_badge_position($body['badge_position']) : project_status_badge_position($existing['badge_position'] ?? ''));
    $chartProd = array_key_exists('chart_color_prod', $body)
        ? project_status_chart_color($body['chart_color_prod'], '#b8c400')
        : project_status_chart_color($existing['chart_color_prod'] ?? '', '#b8c400');
    $chartContract = array_key_exists('chart_color_contract', $body)
        ? project_status_chart_color($body['chart_color_contract'], '#f59b47')
        : project_status_chart_color($existing['chart_color_contract'] ?? '', '#f59b47');
    if ($id === null) {
        $next = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM project_statuses')->fetchColumn();
        $pdo->prepare('INSERT INTO project_statuses (code, name, sort_order, is_system, default_in_calculator, badge_label, badge_color, badge_position, chart_color_prod, chart_color_contract) VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?)')
            ->execute(['tmp_' . bin2hex(random_bytes(6)), $name, $next, $default, $badgeLabel, $badgeColor, $badgePosition, $chartProd, $chartContract]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE project_statuses SET code = ? WHERE id = ?')->execute(['custom_' . $id, $id]);
    } else {
        $pdo->prepare('UPDATE project_statuses SET name = ?, default_in_calculator = ?, badge_label = ?, badge_color = ?, badge_position = ?, chart_color_prod = ?, chart_color_contract = ? WHERE id = ?')
            ->execute([$name, $default, $badgeLabel, $badgeColor, $badgePosition, $chartProd, $chartContract, $id]);
    }
    $stmt = $pdo->prepare('SELECT * FROM project_statuses WHERE id = ?');
    $stmt->execute([$id]);
    return project_status_row_out($stmt->fetch());
}

/** Przesuwa status o jedną pozycję w górę/dół i numeruje kolejność od nowa. */
function admin_project_status_move(PDO $pdo, int $id, string $direction): array
{
    $ids = array_map('intval', $pdo->query('SELECT id FROM project_statuses ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN));
    $index = array_search($id, $ids, true);
    if ($index === false) {
        json_response(404, ['error' => 'Not found']);
    }
    $target = $direction === 'up' ? $index - 1 : $index + 1;
    if ($target >= 0 && $target < count($ids)) {
        [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
    }
    $update = $pdo->prepare('UPDATE project_statuses SET sort_order = ? WHERE id = ?');
    $pdo->beginTransaction();
    foreach ($ids as $position => $statusId) {
        $update->execute([$position + 1, $statusId]);
    }
    $pdo->commit();
    return project_status_rows($pdo, true);
}

function admin_project_status_delete(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('SELECT code, is_system FROM project_statuses WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(404, ['error' => 'Not found']);
    }
    if ((int) $row['is_system'] === 1) {
        json_response(400, ['error' => 'Nie można usunąć statusu wbudowanego (Aktywny, Nieaktywny, RFQ).']);
    }
    $used = $pdo->prepare('SELECT COUNT(*) FROM projects WHERE status = ?');
    $used->execute([$row['code']]);
    if ((int) $used->fetchColumn() > 0) {
        json_response(400, ['error' => 'Nie można usunąć: istnieją projekty z tym statusem. Najpierw zmień ich status.']);
    }
    $pdo->prepare('DELETE FROM project_statuses WHERE id = ?')->execute([$id]);
}
