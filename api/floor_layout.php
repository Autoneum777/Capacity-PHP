<?php
declare(strict_types=1);

require_once __DIR__ . '/capacity.php';

function floor_layout_dir(): string
{
    $dir = admin_site_root() . DIRECTORY_SEPARATOR . 'layout';
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie udało się utworzyć katalogu layout.');
    }
    return $dir;
}

function floor_layout_pdf_path_for(string $versionId): string
{
    $safe = floor_layout_safe_id($versionId);
    return floor_layout_dir() . DIRECTORY_SEPARATOR . $safe . '.pdf';
}

function floor_layout_legacy_pdf_path(): string
{
    return floor_layout_dir() . DIRECTORY_SEPARATOR . 'floor-plan.pdf';
}

function floor_layout_safe_id(string $id): string
{
    $id = trim($id);
    if ($id === '' || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id) !== 1) {
        throw new InvalidArgumentException('Nieprawidłowy identyfikator wersji layoutu.');
    }
    return $id;
}

function floor_layout_require_view(PDO $pdo): array
{
    return require_any_permission($pdo, ['admin_settings.view', 'admin_data_viz.view']);
}

function floor_layout_require_edit(PDO $pdo): array
{
    return require_permission($pdo, 'admin_settings.edit');
}

function floor_layout_catalog_raw(PDO $pdo): ?array
{
    $raw = trim((string) ($pdo->query("SELECT value FROM admin_settings WHERE key = 'floor_layout_catalog'")->fetchColumn() ?: ''));
    if ($raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function floor_layout_legacy_regions(PDO $pdo): array
{
    $raw = trim((string) ($pdo->query("SELECT value FROM admin_settings WHERE key = 'floor_layout_regions'")->fetchColumn() ?: ''));
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function floor_layout_version_data_key(string $versionId): string
{
    return 'floor_layout_version_' . floor_layout_safe_id($versionId);
}

function floor_layout_default_load_visual(): array
{
    return [
        'colorize_load_cells' => true,
        'ok_enabled' => true,
        'ok_from' => 0.0,
        'ok_to' => 79.99,
        'ok_color' => '#c8e6c9',
        'warn_enabled' => true,
        'warn_from' => 80.0,
        'warn_to' => 99.99,
        'warn_color' => '#fff9c4',
        'danger_enabled' => true,
        'danger_from' => 100.0,
        'danger_to' => 1000000.0,
        'danger_color' => '#ffcdd2',
    ];
}

function floor_layout_sanitize_hex_color(mixed $value, string $fallback): string
{
    $s = trim((string) $value);
    return preg_match('/^#[0-9A-Fa-f]{6}$/', $s) === 1 ? $s : $fallback;
}

function floor_layout_sanitize_load_visual(?array $in): array
{
    $base = floor_layout_default_load_visual();
    if (!is_array($in)) {
        return $base;
    }
    $out = $base;
    foreach (['colorize_load_cells', 'ok_enabled', 'warn_enabled', 'danger_enabled'] as $flag) {
        if (array_key_exists($flag, $in)) {
            $out[$flag] = filter_var($in[$flag], FILTER_VALIDATE_BOOLEAN);
        }
    }
    foreach (['ok_from', 'ok_to', 'warn_from', 'warn_to', 'danger_from', 'danger_to'] as $num) {
        if (array_key_exists($num, $in)) {
            $out[$num] = (float) $in[$num];
        }
    }
    foreach (['ok_color' => 'ok_color', 'warn_color' => 'warn_color', 'danger_color' => 'danger_color'] as $key => $fallbackKey) {
        if (array_key_exists($key, $in)) {
            $out[$key] = floor_layout_sanitize_hex_color($in[$key], (string) $base[$fallbackKey]);
        }
    }
    return $out;
}

function floor_layout_sanitize_line_label_font_size(mixed $value, float $fallback = 20.0): float
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    return max(10.0, min(72.0, (float) $value));
}

function floor_layout_default_fill_defaults(): array
{
    return [
        'fillColor' => '#2196f3',
        'fillOpacity' => 0.35,
        'lineLabelFontSize' => 20.0,
        'lineLabelColor' => '#111111',
        'loadVisual' => floor_layout_default_load_visual(),
    ];
}

function floor_layout_read_version_data(PDO $pdo, string $versionId): array
{
    $key = floor_layout_version_data_key($versionId);
    $emptyDefaults = floor_layout_default_fill_defaults();
    $raw = trim((string) ($pdo->query('SELECT value FROM admin_settings WHERE key = ' . $pdo->quote($key))->fetchColumn() ?: ''));
    if ($raw === '') {
        return ['regions' => [], 'defaults' => $emptyDefaults];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['regions' => [], 'defaults' => $emptyDefaults];
    }
    $defaults = is_array($data['defaults'] ?? null) ? $data['defaults'] : [];
    return [
        'regions' => is_array($data['regions'] ?? null) ? $data['regions'] : [],
        'defaults' => [
            'fillColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($defaults['fillColor'] ?? '')) === 1
                ? (string) $defaults['fillColor']
                : '#2196f3',
            'fillOpacity' => max(0.05, min(1, (float) ($defaults['fillOpacity'] ?? 0.35))),
            'lineLabelFontSize' => floor_layout_sanitize_line_label_font_size($defaults['lineLabelFontSize'] ?? null),
            'lineLabelColor' => floor_layout_sanitize_hex_color($defaults['lineLabelColor'] ?? '', '#111111'),
            'loadVisual' => floor_layout_sanitize_load_visual(is_array($defaults['loadVisual'] ?? null) ? $defaults['loadVisual'] : null),
        ],
    ];
}

function floor_layout_write_version_data(PDO $pdo, string $versionId, array $regions, ?array $defaults): void
{
    $existing = floor_layout_read_version_data($pdo, $versionId);
    if ($defaults !== null) {
        $existing['defaults'] = $defaults;
    }
    $existing['regions'] = $regions;
    admin_set($pdo, floor_layout_version_data_key($versionId), json_encode($existing, JSON_UNESCAPED_UNICODE));
}

function floor_layout_migrate_legacy(PDO $pdo): void
{
    if (floor_layout_catalog_raw($pdo) !== null) {
        return;
    }
    $regions = floor_layout_legacy_regions($pdo);
    $legacyPdf = floor_layout_legacy_pdf_path();
    $hasLegacy = $regions !== [] || is_file($legacyPdf);
    if (!$hasLegacy) {
        admin_set($pdo, 'floor_layout_catalog', json_encode(['defaultVersionId' => '', 'versions' => []], JSON_UNESCAPED_UNICODE));
        return;
    }
    $id = 'v1';
    $now = admin_now();
    $defaults = [
        'fillColor' => trim((string) ($pdo->query("SELECT value FROM admin_settings WHERE key = 'floor_layout_default_fill'")->fetchColumn() ?: '#2196f3')),
        'fillOpacity' => (float) ($pdo->query("SELECT value FROM admin_settings WHERE key = 'floor_layout_default_opacity'")->fetchColumn() ?: 0.35),
    ];
    if (preg_match('/^#[0-9A-Fa-f]{6}$/', $defaults['fillColor']) !== 1) {
        $defaults['fillColor'] = '#2196f3';
    }
    $defaults['fillOpacity'] = max(0.05, min(1, $defaults['fillOpacity']));
    $defaults['loadVisual'] = floor_layout_default_load_visual();
    floor_layout_write_version_data($pdo, $id, $regions, $defaults);
    if (is_file($legacyPdf)) {
        $target = floor_layout_pdf_path_for($id);
        if (!is_file($target)) {
            @copy($legacyPdf, $target);
        }
    }
    admin_set(
        $pdo,
        'floor_layout_catalog',
        json_encode([
            'defaultVersionId' => $id,
            'versions' => [
                [
                    'id' => $id,
                    'name' => 'Layout 1',
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE)
    );
}

function floor_layout_catalog(PDO $pdo): array
{
    floor_layout_migrate_legacy($pdo);
    $cat = floor_layout_catalog_raw($pdo);
    if ($cat === null) {
        return ['defaultVersionId' => '', 'versions' => []];
    }
    $versions = [];
    foreach ($cat['versions'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        try {
            floor_layout_safe_id($id);
        } catch (InvalidArgumentException) {
            continue;
        }
        $versions[] = [
            'id' => $id,
            'name' => trim((string) ($row['name'] ?? $id)) ?: $id,
            'createdAt' => (string) ($row['createdAt'] ?? ''),
            'updatedAt' => (string) ($row['updatedAt'] ?? ''),
            'hasPdf' => is_file(floor_layout_pdf_path_for($id)),
        ];
    }
    $default = trim((string) ($cat['defaultVersionId'] ?? ''));
    if ($default !== '' && !in_array($default, array_column($versions, 'id'), true)) {
        $default = $versions[0]['id'] ?? '';
    }
    return ['defaultVersionId' => $default, 'versions' => $versions];
}

function floor_layout_save_catalog(PDO $pdo, array $catalog): void
{
    admin_set($pdo, 'floor_layout_catalog', json_encode($catalog, JSON_UNESCAPED_UNICODE));
}

function floor_layout_resolve_version_id(PDO $pdo, ?string $requested): string
{
    $cat = floor_layout_catalog($pdo);
    $requested = trim((string) $requested);
    if ($requested !== '') {
        foreach ($cat['versions'] as $v) {
            if ($v['id'] === $requested) {
                return $requested;
            }
        }
        json_response(404, ['error' => 'Nie znaleziono wersji layoutu.']);
    }
    $default = $cat['defaultVersionId'];
    if ($default !== '') {
        return $default;
    }
    if ($cat['versions'] !== []) {
        return (string) $cat['versions'][0]['id'];
    }
    json_response(404, ['error' => 'Brak zdefiniowanych wersji layoutu.']);
}

function floor_layout_sanitize_regions(array $regions): array
{
    $clean = [];
    foreach ($regions as $region) {
        if (!is_array($region)) {
            continue;
        }
        $line = trim((string) ($region['lineNumber'] ?? ''));
        $row = [
            'id' => trim((string) ($region['id'] ?? uniqid('r', true))),
            'lineNumber' => $line,
            'page' => max(0, (int) ($region['page'] ?? 0)),
            'x' => max(0, min(1, (float) ($region['x'] ?? 0))),
            'y' => max(0, min(1, (float) ($region['y'] ?? 0))),
            'w' => max(0.001, min(1, (float) ($region['w'] ?? 0.05))),
            'h' => max(0.001, min(1, (float) ($region['h'] ?? 0.05))),
            'fillColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($region['fillColor'] ?? '')) === 1
                ? (string) $region['fillColor']
                : '#2196f3',
            'fillOpacity' => max(0.05, min(1, (float) ($region['fillOpacity'] ?? 0.35))),
        ];
        if (array_key_exists('lineLabelFontSize', $region) && $region['lineLabelFontSize'] !== '' && $region['lineLabelFontSize'] !== null) {
            $row['lineLabelFontSize'] = floor_layout_sanitize_line_label_font_size($region['lineLabelFontSize']);
        }
        if (array_key_exists('lineLabelColor', $region)) {
            $c = floor_layout_sanitize_hex_color($region['lineLabelColor'], '');
            if ($c !== '') {
                $row['lineLabelColor'] = $c;
            }
        }
        $clean[] = $row;
    }
    return $clean;
}

function floor_layout_version_payload(PDO $pdo, string $versionId): array
{
    $data = floor_layout_read_version_data($pdo, $versionId);
    return [
        'versionId' => $versionId,
        'hasPdf' => is_file(floor_layout_pdf_path_for($versionId)),
        'regions' => $data['regions'],
        'defaults' => $data['defaults'],
    ];
}

function floor_layout_max_type_average_load(array $machines): array
{
    if ($machines === []) {
        return ['load_percent' => 0, 'max_type_count' => 0];
    }
    $byType = [];
    foreach ($machines as $row) {
        if (!is_array($row)) {
            continue;
        }
        $type = trim((string) ($row['type'] ?? ''));
        if ($type === '') {
            $type = '—';
        }
        $load = (float) ($row['load_percent'] ?? 0);
        if (!isset($byType[$type])) {
            $byType[$type] = ['sum' => 0.0, 'count' => 0];
        }
        $byType[$type]['sum'] += $load;
        $byType[$type]['count']++;
    }
    $bestAvg = 0.0;
    $bestCount = 0;
    foreach ($byType as $bucket) {
        if ($bucket['count'] <= 0) {
            continue;
        }
        $avg = $bucket['sum'] / $bucket['count'];
        if ($avg > $bestAvg) {
            $bestAvg = $avg;
            $bestCount = (int) $bucket['count'];
        }
    }
    return ['load_percent' => (int) round($bestAvg), 'max_type_count' => $bestCount];
}

function floor_layout_merge_line_details(array $lines): array
{
    $bucket = [];
    foreach ($lines as $line) {
        foreach ($line['details'] ?? [] as $item) {
            $key = ($item['project_label'] ?? '') . '|' . ($item['detail_label'] ?? '');
            if (!isset($bucket[$key])) {
                $bucket[$key] = $item;
                continue;
            }
            $bucket[$key]['contribution_percent'] = round(
                ((float) $bucket[$key]['contribution_percent'] + (float) ($item['contribution_percent'] ?? 0)) * 100
            ) / 100;
        }
    }
    $details = array_values($bucket);
    usort($details, fn(array $a, array $b): int => ((float) ($b['contribution_percent'] ?? 0)) <=> ((float) ($a['contribution_percent'] ?? 0)));
    return $details;
}

function floor_layout_line_capacity(PDO $pdo): void
{
    floor_layout_require_view($pdo);
    $pdo = calculator_source($pdo);
    $year = (int) ($_GET['year'] ?? date('Y'));
    $contract = ($_GET['useContractualVolumes'] ?? '') === '1' || strtolower((string) ($_GET['useContractualVolumes'] ?? '')) === 'true';
    $machines = calculator_machines($pdo, $year, $year, calculator_statuses(), [], null, $contract);
    $byLine = [];
    foreach ($machines as $machine) {
        $loc = trim((string) ($machine['location'] ?? ''));
        if ($loc === '' || $loc === '—') {
            continue;
        }
        $cell = $machine['years'][$year] ?? null;
        if ($cell === null) {
            continue;
        }
        if (!isset($byLine[$loc])) {
            $byLine[$loc] = [
                'line' => $loc,
                'machines' => [],
                'details' => [],
            ];
        }
        $byLine[$loc]['machines'][] = [
            'type' => (string) ($machine['type'] ?? ''),
            'load_percent' => (int) ($cell['load_percent'] ?? 0),
        ];
        foreach ($cell['detail_breakdown'] ?? [] as $detail) {
            $byLine[$loc]['details'][] = $detail;
        }
    }
    $out = [];
    foreach ($byLine as $line => $row) {
        $agg = floor_layout_max_type_average_load($row['machines']);
        $out[$line] = [
            'line' => $line,
            'load_percent' => $agg['load_percent'],
            'max_type_count' => $agg['max_type_count'],
            'detail_breakdown' => floor_layout_merge_line_details([$row]),
        ];
    }
    json_response(200, ['year' => $year, 'lines' => $out]);
}

function floor_layout_line_options(PDO $pdo): void
{
    floor_layout_require_edit($pdo);
    $source = calculator_source($pdo);
    $lines = [];
    foreach ($source->query("SELECT DISTINCT location FROM machines WHERE location IS NOT NULL AND TRIM(location) != '' ORDER BY location") as $row) {
        $line = trim((string) ($row['location'] ?? ''));
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    json_response(200, ['lines' => $lines]);
}

function floor_layout_serve_pdf(PDO $pdo, string $versionId): void
{
    floor_layout_require_view($pdo);
    $path = floor_layout_pdf_path_for($versionId);
    if (!is_file($path)) {
        json_response(404, ['error' => 'Brak pliku layoutu PDF.']);
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: inline; filename="floor-plan.pdf"');
    readfile($path);
    exit;
}

function floor_layout_touch_version(PDO $pdo, string $versionId): void
{
    $cat = floor_layout_catalog_raw($pdo) ?? ['defaultVersionId' => '', 'versions' => []];
    $now = admin_now();
    foreach ($cat['versions'] as &$row) {
        if (is_array($row) && (string) ($row['id'] ?? '') === $versionId) {
            $row['updatedAt'] = $now;
        }
    }
    unset($row);
    floor_layout_save_catalog($pdo, $cat);
}

function floor_layout_handle(string $method, string $path): bool
{
    if (!str_starts_with($path, '/admin/floor-layout')) {
        return false;
    }
    $pdo = open_database();
    bootstrap_admin($pdo);

    if ($method === 'GET' && $path === '/admin/floor-layout/versions') {
        floor_layout_require_view($pdo);
        json_response(200, floor_layout_catalog($pdo));
    }

    if ($method === 'GET' && $path === '/admin/floor-layout') {
        floor_layout_require_view($pdo);
        $versionId = floor_layout_resolve_version_id($pdo, $_GET['versionId'] ?? null);
        $payload = floor_layout_version_payload($pdo, $versionId);
        $payload['catalog'] = floor_layout_catalog($pdo);
        json_response(200, $payload);
    }

    if ($method === 'GET' && $path === '/admin/floor-layout/pdf') {
        $versionId = floor_layout_resolve_version_id($pdo, $_GET['versionId'] ?? null);
        floor_layout_serve_pdf($pdo, $versionId);
    }

    if ($method === 'GET' && $path === '/admin/floor-layout/lines') {
        floor_layout_line_options($pdo);
    }

    if ($method === 'GET' && $path === '/admin/floor-layout/line-capacity') {
        floor_layout_line_capacity($pdo);
    }

    if ($method === 'POST' && $path === '/admin/floor-layout/versions') {
        floor_layout_require_edit($pdo);
        $body = request_json();
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            $name = 'Layout ' . (count(floor_layout_catalog($pdo)['versions']) + 1);
        }
        $id = 'v' . bin2hex(random_bytes(4));
        $now = admin_now();
        $cat = floor_layout_catalog($pdo);
        $storedVersions = [];
        foreach ($cat['versions'] as $v) {
            $storedVersions[] = [
                'id' => $v['id'],
                'name' => $v['name'],
                'createdAt' => $v['createdAt'] ?: $now,
                'updatedAt' => $v['updatedAt'] ?: $now,
            ];
        }
        $storedVersions[] = ['id' => $id, 'name' => $name, 'createdAt' => $now, 'updatedAt' => $now];
        $defaultId = $cat['defaultVersionId'] !== '' ? $cat['defaultVersionId'] : $id;
        floor_layout_save_catalog($pdo, ['defaultVersionId' => $defaultId, 'versions' => $storedVersions]);
        floor_layout_write_version_data($pdo, $id, [], floor_layout_default_fill_defaults());
        json_response(201, ['catalog' => floor_layout_catalog($pdo), ...floor_layout_version_payload($pdo, $id)]);
    }

    if ($method === 'PUT' && preg_match('#^/admin/floor-layout/versions/([a-zA-Z0-9_-]+)$#', $path, $match) === 1) {
        floor_layout_require_edit($pdo);
        $versionId = floor_layout_safe_id($match[1]);
        $body = request_json();
        $cat = floor_layout_catalog_raw($pdo);
        if ($cat === null) {
            json_response(404, ['error' => 'Brak katalogu layoutów.']);
        }
        $found = false;
        foreach ($cat['versions'] as &$row) {
            if (!is_array($row) || (string) ($row['id'] ?? '') !== $versionId) {
                continue;
            }
            $found = true;
            if (array_key_exists('name', $body)) {
                $row['name'] = trim((string) $body['name']) ?: $versionId;
            }
            $row['updatedAt'] = admin_now();
        }
        unset($row);
        if (!$found) {
            json_response(404, ['error' => 'Nie znaleziono wersji layoutu.']);
        }
        if (admin_flag($body['setAsDefault'] ?? false)) {
            $cat['defaultVersionId'] = $versionId;
        }
        floor_layout_save_catalog($pdo, $cat);
        json_response(200, ['catalog' => floor_layout_catalog($pdo)]);
    }

    if ($method === 'DELETE' && preg_match('#^/admin/floor-layout/versions/([a-zA-Z0-9_-]+)$#', $path, $match) === 1) {
        floor_layout_require_edit($pdo);
        $versionId = floor_layout_safe_id($match[1]);
        $cat = floor_layout_catalog($pdo);
        if (count($cat['versions']) <= 1) {
            json_response(400, ['error' => 'Nie można usunąć jedynej wersji layoutu.']);
        }
        $next = array_values(array_filter($cat['versions'], fn(array $v): bool => $v['id'] !== $versionId));
        $catalog = ['defaultVersionId' => $cat['defaultVersionId'], 'versions' => []];
        foreach ($next as $v) {
            $catalog['versions'][] = ['id' => $v['id'], 'name' => $v['name'], 'createdAt' => $v['createdAt'], 'updatedAt' => $v['updatedAt']];
        }
        if ($cat['defaultVersionId'] === $versionId) {
            $catalog['defaultVersionId'] = $catalog['versions'][0]['id'] ?? '';
        }
        floor_layout_save_catalog($pdo, $catalog);
        $pdo->prepare('DELETE FROM admin_settings WHERE key = ?')->execute([floor_layout_version_data_key($versionId)]);
        $pdf = floor_layout_pdf_path_for($versionId);
        if (is_file($pdf)) {
            @unlink($pdf);
        }
        json_response(200, ['catalog' => floor_layout_catalog($pdo)]);
    }

    if ($method === 'PUT' && $path === '/admin/floor-layout') {
        floor_layout_require_edit($pdo);
        $body = request_json();
        $versionId = floor_layout_resolve_version_id($pdo, $body['versionId'] ?? ($_GET['versionId'] ?? null));
        $regions = null;
        if (array_key_exists('regions', $body)) {
            $regions = floor_layout_sanitize_regions(is_array($body['regions']) ? $body['regions'] : []);
        }
        $defaults = null;
        if (isset($body['defaults']) && is_array($body['defaults'])) {
            $color = (string) ($body['defaults']['fillColor'] ?? '');
            $defaults = floor_layout_read_version_data($pdo, $versionId)['defaults'];
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1) {
                $defaults['fillColor'] = $color;
            }
            if (array_key_exists('fillOpacity', $body['defaults'])) {
                $defaults['fillOpacity'] = max(0.05, min(1, (float) $body['defaults']['fillOpacity']));
            }
            if (array_key_exists('loadVisual', $body['defaults']) && is_array($body['defaults']['loadVisual'])) {
                $defaults['loadVisual'] = floor_layout_sanitize_load_visual($body['defaults']['loadVisual']);
            }
            if (array_key_exists('lineLabelFontSize', $body['defaults'])) {
                $defaults['lineLabelFontSize'] = floor_layout_sanitize_line_label_font_size($body['defaults']['lineLabelFontSize']);
            }
            if (array_key_exists('lineLabelColor', $body['defaults'])) {
                $defaults['lineLabelColor'] = floor_layout_sanitize_hex_color($body['defaults']['lineLabelColor'], '#111111');
            }
        }
        if ($regions !== null) {
            floor_layout_write_version_data($pdo, $versionId, $regions, $defaults);
        } elseif ($defaults !== null) {
            floor_layout_write_version_data($pdo, $versionId, floor_layout_read_version_data($pdo, $versionId)['regions'], $defaults);
        }
        if (admin_flag($body['setAsDefault'] ?? false)) {
            $cat = floor_layout_catalog_raw($pdo) ?? ['defaultVersionId' => '', 'versions' => []];
            $cat['defaultVersionId'] = $versionId;
            floor_layout_save_catalog($pdo, $cat);
        }
        floor_layout_touch_version($pdo, $versionId);
        $payload = floor_layout_version_payload($pdo, $versionId);
        $payload['catalog'] = floor_layout_catalog($pdo);
        json_response(200, $payload);
    }

    if ($method === 'POST' && $path === '/admin/floor-layout/pdf') {
        floor_layout_require_edit($pdo);
        $versionId = floor_layout_resolve_version_id($pdo, $_GET['versionId'] ?? null);
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            json_response(400, ['error' => 'Nie przesłano pliku PDF.']);
        }
        $name = (string) ($file['name'] ?? '');
        $mime = (string) ($file['type'] ?? '');
        if (!preg_match('/\.pdf$/i', $name) && stripos($mime, 'pdf') === false) {
            json_response(400, ['error' => 'Dozwolony jest wyłącznie plik PDF.']);
        }
        try {
            floor_layout_dir();
        } catch (RuntimeException $e) {
            json_response(500, ['error' => $e->getMessage()]);
        }
        $target = floor_layout_pdf_path_for($versionId);
        if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
            json_response(500, ['error' => 'Nie udało się zapisać pliku PDF.']);
        }
        floor_layout_touch_version($pdo, $versionId);
        $payload = floor_layout_version_payload($pdo, $versionId);
        $payload['catalog'] = floor_layout_catalog($pdo);
        json_response(200, $payload);
    }

    json_response(404, ['error' => 'not_found']);
    return true;
}