<?php
declare(strict_types=1);

/**
 * Raporty zapisywane przy imporcie wolumenów SONAR oraz raport różnic obciążenia maszyn
 * (stan sprzed importu = automatyczny scenariusz "RRRR-MM-DD auto", stan po imporcie = produkcja).
 */

const SONAR_REPORT_KINDS = [
    'diff' => ['prefix' => 'sonar_roznice', 'label' => 'Różnice wolumenów (przed / po)'],
    'mismatch' => ['prefix' => 'sonar_niedopasowania', 'label' => 'Niedopasowania baza ↔ plik SONAR'],
    'multi_project' => ['prefix' => 'sonar_detale_w_wielu_projektach', 'label' => 'Detale w wielu projektach'],
    'load_diff' => ['prefix' => 'sonar_roznice_obciazenia', 'label' => 'Różnice obciążenia maszyn (przed / po)'],
];

function sonar_report_dir(): string
{
    $dir = sonar_volumes_reports_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie udało się utworzyć folderu raportów SONAR.');
    }
    return $dir;
}

/** Zapisuje plik raportu i rejestruje go w bazie (Administracja → Załączniki). */
function sonar_report_store(PDO $pdo, string $batch, string $kind, string $description, string $bytes, string $author, ?int $autoScenarioId, ?string $fixedName = null): array
{
    $meta = SONAR_REPORT_KINDS[$kind];
    $name = $fixedName ?? ($meta['prefix'] . '_' . $batch . '.xlsx');
    $path = sonar_report_dir() . DIRECTORY_SEPARATOR . $name;
    if ($fixedName === null && @file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Nie udało się zapisać raportu: ' . $name);
    }
    $size = is_file($path) ? (int) filesize($path) : strlen($bytes);
    $pdo->prepare(
        'INSERT INTO sonar_import_reports (batch, kind, description, original_filename, stored_path, size_bytes, created_at, created_by, auto_scenario_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$batch, $kind, $description, $name, $name, $size, date('Y-m-d H:i:s'), $author, $autoScenarioId]);
    return ['id' => (int) $pdo->lastInsertId(), 'kind' => $kind, 'filename' => $name, 'label' => $meta['label'], 'size_bytes' => $size];
}

function sonar_report_num(mixed $value): float
{
    return is_numeric($value) ? (float) $value : 0.0;
}

/**
 * Obciążenie maszyn przed (scenariusz auto) i po imporcie (produkcja).
 * Zwraca ['years' => [...], 'machines' => [...], 'details' => [...]].
 */
function sonar_report_load_diff(PDO $pdo, int $beforeScenarioId, int $yearFrom, int $yearTo): array
{
    $row = scenario_row($pdo, $beforeScenarioId);
    if (!$row) {
        throw new RuntimeException('Nie znaleziono scenariusza sprzed importu.');
    }
    // Obie strony liczone tym samym silnikiem (widok produkcyjny: bez operacji projektów RFQ),
    // żeby różnice wynikały wyłącznie z zaimportowanych wolumenów.
    $beforeDb = scenario_memory_database($pdo, scenario_decode((string) $row['snapshot']), false);
    $afterDb = scenario_memory_database($pdo, scenario_export_live($pdo), false);
    $before = calculator_machines($beforeDb, $yearFrom, $yearTo, ['active'], [], null, false);
    $after = calculator_machines($afterDb, $yearFrom, $yearTo, ['active'], [], null, false);
    $index = static function (array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['machine_id']] = $row;
        }
        return $out;
    };
    $beforeBy = $index($before);
    $afterBy = $index($after);
    $ids = array_values(array_unique(array_merge(array_keys($beforeBy), array_keys($afterBy))));
    $years = range($yearFrom, $yearTo);

    $machines = [];
    foreach ($ids as $id) {
        $meta = $afterBy[$id] ?? $beforeBy[$id];
        $row = [
            'machine_id' => $id,
            'internal_number' => (string) ($meta['internal_number'] ?? ''),
            'type' => (string) ($meta['type'] ?? ''),
            'location' => (string) ($meta['location'] ?? ''),
            'years' => [],
            'max_up' => 0.0,
            'max_up_year' => null,
            'max_down' => 0.0,
            'max_down_year' => null,
            'sum_delta' => 0.0,
        ];
        foreach ($years as $year) {
            $b = sonar_report_num($beforeBy[$id]['years'][$year]['load_percent'] ?? 0);
            $a = sonar_report_num($afterBy[$id]['years'][$year]['load_percent'] ?? 0);
            $delta = $a - $b;
            $row['years'][$year] = ['before' => $b, 'after' => $a, 'delta' => $delta];
            $row['sum_delta'] += $delta;
            if ($delta > $row['max_up']) {
                $row['max_up'] = $delta;
                $row['max_up_year'] = $year;
            }
            if ($delta < $row['max_down']) {
                $row['max_down'] = $delta;
                $row['max_down_year'] = $year;
            }
        }
        $machines[] = $row;
    }
    usort($machines, static fn(array $x, array $y): int => strnatcasecmp($x['internal_number'], $y['internal_number']));

    // Szczegóły detali: tylko maszyny z największymi zmianami (TOP w obu kierunkach).
    $top = sonar_report_top($machines, 20);
    $topIds = [];
    foreach (array_merge($top['up'], $top['down']) as $m) {
        $topIds[$m['machine_id']] = true;
    }
    $details = [];
    foreach ($machines as $m) {
        if (!isset($topIds[$m['machine_id']])) {
            continue;
        }
        foreach ($years as $year) {
            if (abs($m['years'][$year]['delta']) < 0.5) {
                continue;
            }
            $beforeItems = [];
            foreach ($beforeBy[$m['machine_id']]['years'][$year]['detail_breakdown'] ?? [] as $item) {
                $beforeItems[$item['project_label'] . "\x1f" . $item['detail_label']] = sonar_report_num($item['contribution_percent']);
            }
            $afterItems = [];
            foreach ($afterBy[$m['machine_id']]['years'][$year]['detail_breakdown'] ?? [] as $item) {
                $afterItems[$item['project_label'] . "\x1f" . $item['detail_label']] = sonar_report_num($item['contribution_percent']);
            }
            foreach (array_unique(array_merge(array_keys($beforeItems), array_keys($afterItems))) as $key) {
                $b = $beforeItems[$key] ?? 0.0;
                $a = $afterItems[$key] ?? 0.0;
                if (abs($a - $b) < 0.01) {
                    continue;
                }
                [$project, $detail] = explode("\x1f", $key, 2);
                $details[] = [
                    'machine' => $m['internal_number'],
                    'type' => $m['type'],
                    'year' => $year,
                    'project' => $project,
                    'detail' => $detail,
                    'before' => $b,
                    'after' => $a,
                    'delta' => $a - $b,
                ];
            }
        }
    }
    usort($details, static function (array $x, array $y): int {
        $byMachine = strnatcasecmp($x['machine'], $y['machine']);
        if ($byMachine !== 0) {
            return $byMachine;
        }
        if ($x['year'] !== $y['year']) {
            return $x['year'] <=> $y['year'];
        }
        return abs($y['delta']) <=> abs($x['delta']);
    });

    return ['years' => $years, 'machines' => $machines, 'details' => $details];
}

/** @return array{up: array, down: array} */
function sonar_report_top(array $machines, int $limit): array
{
    $up = array_values(array_filter($machines, static fn(array $m): bool => $m['max_up'] > 0.0));
    usort($up, static fn(array $x, array $y): int => $y['max_up'] <=> $x['max_up']);
    $down = array_values(array_filter($machines, static fn(array $m): bool => $m['max_down'] < 0.0));
    usort($down, static fn(array $x, array $y): int => $x['max_down'] <=> $y['max_down']);
    return ['up' => array_slice($up, 0, $limit), 'down' => array_slice($down, 0, $limit)];
}

function sonar_report_load_diff_xlsx(array $diff, array $meta): string
{
    $years = $diff['years'];
    $machines = $diff['machines'];
    $round = static fn(float $v): float => round($v, 1);
    $top = sonar_report_top($machines, 20);

    $changed = 0;
    $up = 0;
    $down = 0;
    foreach ($machines as $m) {
        if ($m['max_up'] > 0.0) {
            $up++;
        }
        if ($m['max_down'] < 0.0) {
            $down++;
        }
        if ($m['max_up'] > 0.0 || $m['max_down'] < 0.0) {
            $changed++;
        }
    }

    $overview = [
        ['Informacje', 'Data i godzina importu', $meta['imported_at'], '', '', '', ''],
        ['Informacje', 'Stan „przed”: scenariusz', $meta['scenario_name'], '', '', '', ''],
        ['Informacje', 'Stan „po”', 'Wersja produkcyjna po imporcie SONAR', '', '', '', ''],
        ['Informacje', 'Zakres lat', $years[0] . '–' . $years[count($years) - 1], '', '', '', ''],
        ['Informacje', 'Miara', 'Obciążenie maszyny w %, średnia roczna; zmiana w punktach procentowych (pp)', '', '', '', ''],
        ['Podsumowanie', 'Maszyn porównanych (aktywnych)', count($machines), '', '', '', ''],
        ['Podsumowanie', 'Maszyn ze zmianą obciążenia', $changed, '', '', '', ''],
        ['Podsumowanie', 'Maszyn ze wzrostem obciążenia w którymś roku', $up, '', '', '', ''],
        ['Podsumowanie', 'Maszyn ze spadkiem obciążenia w którymś roku', $down, '', '', '', ''],
        ['Podsumowanie', 'Maszyn bez zmian', count($machines) - $changed, '', '', '', ''],
    ];
    $position = 1;
    foreach ($top['down'] as $m) {
        $y = $m['max_down_year'];
        $overview[] = [
            'TOP spadki #' . $position++,
            $m['internal_number'],
            $m['type'],
            $y,
            $round($m['years'][$y]['before']),
            $round($m['years'][$y]['after']),
            $round($m['years'][$y]['delta']),
        ];
    }
    $position = 1;
    foreach ($top['up'] as $m) {
        $y = $m['max_up_year'];
        $overview[] = [
            'TOP wzrosty #' . $position++,
            $m['internal_number'],
            $m['type'],
            $y,
            $round($m['years'][$y]['before']),
            $round($m['years'][$y]['after']),
            $round($m['years'][$y]['delta']),
        ];
    }

    $machineHeaders = ['maszyna', 'typ', 'lokalizacja'];
    foreach ($years as $y) {
        $machineHeaders[] = $y . ' przed %';
        $machineHeaders[] = $y . ' po %';
        $machineHeaders[] = $y . ' zmiana pp';
    }
    array_push($machineHeaders, 'największy wzrost pp', 'rok wzrostu', 'największy spadek pp', 'rok spadku');
    $machineRows = [];
    foreach ($machines as $m) {
        $row = [$m['internal_number'], $m['type'], $m['location']];
        foreach ($years as $y) {
            $row[] = $round($m['years'][$y]['before']);
            $row[] = $round($m['years'][$y]['after']);
            $row[] = $round($m['years'][$y]['delta']);
        }
        array_push(
            $row,
            $m['max_up'] > 0 ? $round($m['max_up']) : '',
            $m['max_up_year'] ?? '',
            $m['max_down'] < 0 ? $round($m['max_down']) : '',
            $m['max_down_year'] ?? ''
        );
        $machineRows[] = $row;
    }

    $detailRows = [];
    foreach ($diff['details'] as $d) {
        $detailRows[] = [$d['machine'], $d['type'], $d['year'], $d['project'], $d['detail'], $round($d['before']), $round($d['after']), $round($d['delta'])];
    }

    return data_import_xlsx_build([
        ['name' => 'Ogol', 'headers' => ['sekcja', 'pozycja', 'typ / wartość', 'rok', 'przed %', 'po %', 'zmiana pp'], 'rows' => $overview],
        ['name' => 'Maszyny_lata', 'headers' => $machineHeaders, 'rows' => $machineRows],
        [
            'name' => 'Detale_TOP_maszyn',
            'headers' => ['maszyna', 'typ', 'rok', 'projekt', 'detal', 'udział przed %', 'udział po %', 'zmiana pp'],
            'rows' => $detailRows,
        ],
    ]);
}

/** Zakres lat raportu obciążenia: od roku bieżącego do ostatniego roku z różnic wolumenów (max 15 lat). */
function sonar_report_year_range(array $plan): array
{
    $from = (int) ($plan['current_year'] ?? date('Y'));
    $to = $from;
    foreach ($plan['diff_years'] ?? [] as $y) {
        $to = max($to, (int) $y);
    }
    return [$from, min($to, $from + 14)];
}

/* ---------------------------------------------------------------------- */
/* Administracja → Załączniki: lista, pobieranie, usuwanie                */
/* ---------------------------------------------------------------------- */

function sonar_report_public(array $row): array
{
    $path = sonar_volumes_reports_dir() . DIRECTORY_SEPARATOR . basename((string) $row['stored_path']);
    return [
        'id' => (int) $row['id'],
        'batch' => (string) $row['batch'],
        'kind' => (string) $row['kind'],
        'kind_label' => SONAR_REPORT_KINDS[$row['kind']]['label'] ?? (string) $row['kind'],
        'description' => (string) $row['description'],
        'original_filename' => (string) $row['original_filename'],
        'size_bytes' => (int) $row['size_bytes'],
        'created_at' => (string) $row['created_at'],
        'created_by' => $row['created_by'] !== null ? (string) $row['created_by'] : null,
        'auto_scenario_id' => $row['auto_scenario_id'] !== null ? (int) $row['auto_scenario_id'] : null,
        'file_exists' => is_file($path),
    ];
}

function sonar_report_handle_request(string $method, string $path, PDO $pdo): bool
{
    if ($method === 'GET' && $path === '/admin/sonar-import-reports') {
        require_permission($pdo, 'admin_attachments.view');
        $rows = [];
        foreach ($pdo->query('SELECT * FROM sonar_import_reports ORDER BY created_at DESC, id DESC') as $row) {
            $rows[] = sonar_report_public($row);
        }
        json_response(200, ['reports' => $rows]);
    }
    if (preg_match('#^/admin/sonar-import-reports/(\d+)/download$#', $path, $match) === 1 && $method === 'GET') {
        require_permission($pdo, 'admin_attachments.download');
        $row = sonar_report_row($pdo, (int) $match[1]);
        $file = sonar_volumes_reports_dir() . DIRECTORY_SEPARATOR . basename((string) $row['stored_path']);
        if (!is_file($file)) {
            json_response(404, ['error' => 'Plik raportu nie istnieje na serwerze.']);
        }
        sonar_volumes_send_xlsx((string) file_get_contents($file), (string) $row['original_filename']);
    }
    if (preg_match('#^/admin/sonar-import-reports/(\d+)$#', $path, $match) === 1 && $method === 'DELETE') {
        require_permission($pdo, 'admin_database.edit');
        $row = sonar_report_row($pdo, (int) $match[1]);
        $file = sonar_volumes_reports_dir() . DIRECTORY_SEPARATOR . basename((string) $row['stored_path']);
        if (is_file($file)) {
            @unlink($file);
        }
        $pdo->prepare('DELETE FROM sonar_import_reports WHERE id = ?')->execute([(int) $row['id']]);
        write_no_content();
    }
    return false;
}

function sonar_report_row(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM sonar_import_reports WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono raportu.']);
    }
    return $row;
}
