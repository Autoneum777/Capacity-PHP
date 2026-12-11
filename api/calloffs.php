<?php
declare(strict_types=1);

require_once __DIR__ . '/salesfcst.php';

function calloff_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM call_off_comparisons WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function calloff_public(array $row, int $count): array
{
    return [
        'id' => (int) $row['id'],
        'name' => $row['name'],
        'date_from' => $row['date_from'],
        'date_to' => $row['date_to'],
        'notes' => $row['notes'] ?? null,
        'source_filename' => $row['source_filename'] ?? null,
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
        'archived_at' => $row['archived_at'] ?? null,
        'volume_row_count' => $count,
    ];
}

function calloff_list(PDO $pdo): void
{
    require_permission($pdo, 'call_offs.view');
    $archived = ($_GET['archived'] ?? '') === '1' || strtolower((string) ($_GET['archived'] ?? '')) === 'true';
    $sql = 'SELECT c.*, (SELECT COUNT(*) FROM call_off_volumes v WHERE v.comparison_id = c.id) AS volume_row_count
            FROM call_off_comparisons c
            WHERE ' . ($archived ? 'c.archived_at IS NOT NULL' : 'c.archived_at IS NULL') . '
            ORDER BY c.created_at DESC';
    $rows = [];
    foreach ($pdo->query($sql) as $row) {
        $rows[] = calloff_public($row, (int) $row['volume_row_count']);
    }
    json_response(200, $rows);
}

function calloff_get(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.view');
    $row = calloff_row($pdo, $id);
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $count = $pdo->prepare('SELECT COUNT(*) AS rows, COUNT(DISTINCT sap_ref) AS saps, COUNT(DISTINCT part_id) AS parts, MIN(volume_date) AS min_date, MAX(volume_date) AS max_date FROM call_off_volumes WHERE comparison_id = ?');
    $count->execute([$id]);
    $stats = $count->fetch();
    $public = calloff_public($row, (int) ($stats['rows'] ?? 0));
    $lastImport = json_decode((string) ($row['last_import_json'] ?? ''), true);
    $public['source_file_available'] = salesfcst_source_path($id, $row['source_stored_filename'] ?? null) !== null;
    $public['unmatched_report_available'] = salesfcst_unmatched_path($id) !== null;
    $public['last_import'] = is_array($lastImport) ? $lastImport : null;
    $public['stats'] = [
        'row_count' => (int) ($stats['rows'] ?? 0),
        'sap_count' => (int) ($stats['saps'] ?? 0),
        'part_count' => (int) ($stats['parts'] ?? 0),
        'min_date' => $stats['min_date'] ?? null,
        'max_date' => $stats['max_date'] ?? null,
    ];
    json_response(200, $public);
}

function calloff_monthly(PDO $pdo, int $id, int $yearFrom, int $yearTo): array
{
    $stmt = $pdo->prepare(
        'SELECT part_id, year, month, SUM(quantity) AS qty
         FROM call_off_volumes
         WHERE comparison_id = ? AND part_id IS NOT NULL AND year BETWEEN ? AND ?
         GROUP BY part_id, year, month'
    );
    $stmt->execute([$id, $yearFrom, $yearTo]);
    $map = [];
    foreach ($stmt as $row) {
        $map[(int) $row['part_id']][(int) $row['year']][(int) $row['month']] = (float) $row['qty'];
    }
    return $map;
}

function calloff_month_span(array $monthly, int $year): ?array
{
    $from = 13;
    $to = 0;
    foreach ($monthly as $byYear) {
        foreach ($byYear[$year] ?? [] as $month => $qty) {
            if ($qty <= 0 || $month < 1 || $month > 12) {
                continue;
            }
            $from = min($from, (int) $month);
            $to = max($to, (int) $month);
        }
    }
    return $from <= $to ? ['from' => $from, 'to' => $to] : null;
}

function calloff_quantity(array $monthly, int $partId, int $year, int $month): float
{
    return (float) ($monthly[$partId][$year][$month] ?? 0);
}

/** Zamienia bucket detali (mapa project_id|label => wiersz) na posortowaną listę jak detail_breakdown w Kalkulatorze. */
function calloff_detail_breakdown_rows(array $bucket): array
{
    $rows = array_values($bucket);
    usort($rows, fn(array $a, array $b): int => $b['contribution_percent'] <=> $a['contribution_percent']);
    return $rows;
}

/** Łączy bucket materiałowy (kształt jak w calc_material_bucket_add) z innym buckietem — do sumowania miesięcy w roku. */
function calloff_merge_material_buckets(array &$target, array $source): void
{
    foreach ($source as $materialId => $entry) {
        if (!isset($target[$materialId])) {
            $target[$materialId] = [
                'material_alias' => $entry['material_alias'],
                'material_sap' => $entry['material_sap'],
                'material_width_mm' => $entry['material_width_mm'],
                'material_length_mm' => $entry['material_length_mm'],
                'material_grammage_kg_m2' => $entry['material_grammage_kg_m2'],
                'required' => 0.0,
                'details' => [],
            ];
        }
        $target[$materialId]['required'] += (float) $entry['required'];
        foreach ($entry['details'] as $key => $detail) {
            if (!isset($target[$materialId]['details'][$key])) {
                $target[$materialId]['details'][$key] = ['project_label' => $detail['project_label'], 'detail_label' => $detail['detail_label'], 'required' => 0.0];
            }
            $target[$materialId]['details'][$key]['required'] += (float) $detail['required'];
        }
    }
}

/**
 * Obciążenie z pliku SAP (Call offs) per maszyna/miesiąc. Dla maszyn „linia bazowa” liczy prawdziwe
 * zużycie materiału na podstawie ilości z pliku SAP (nie kopiuje wartości ze strony capacity bazowej) —
 * wymaga przekazania $baseline = baseline_bundle($pdo), żeby nie odpytywać bazy w każdym miesiącu.
 */
function calloff_machine_month_loads(PDO $pdo, int $year, int $month, array $monthly, array $statuses, array $types, ?array $onlyIds, array $baseline, string $mode): array
{
    // Call offs: detale „nieaktywne” też obciążają maszyny — wolumeny pochodzą z załadowanego pliku.
    $previous = calc_inactive_details_included();
    calc_inactive_details_included(true);
    try {
        return calloff_machine_month_loads_inner($pdo, $year, $month, $monthly, $statuses, $types, $onlyIds, $baseline, $mode);
    } finally {
        calc_inactive_details_included($previous);
    }
}

/** baseline_bundle z uwzględnieniem nieaktywnych detali (tylko Call offs). */
function calloff_baseline_bundle(PDO $pdo): array
{
    $previous = calc_inactive_details_included();
    calc_inactive_details_included(true);
    try {
        return baseline_bundle($pdo);
    } finally {
        calc_inactive_details_included($previous);
    }
}

function calloff_machine_month_loads_inner(PDO $pdo, int $year, int $month, array $monthly, array $statuses, array $types, ?array $onlyIds, array $baseline, string $mode): array
{
    $machines = calculator_filtered_machines($pdo, $statuses, $types, $onlyIds);
    if ($machines === []) {
        return [];
    }
    $ops = calculator_merge_ops(calculator_operations($pdo, array_keys($machines)), calculator_rfq_operations($pdo));
    $ops = calculator_merge_ops($ops, $baseline['ops']);
    $ctx = calc_context($pdo);
    $baseSettings = calc_settings($pdo, $year);
    $shares = calc_allocation_shares($ctx['opVolumes'][$year] ?? [], $ctx['parentById'], $ctx['childrenByParent'], $year, $month, $baseSettings);
    $loads = [];
    $details = [];
    foreach ($machines as $machineId => $machine) {
        $isBaselineMachine = (int) ($machine['is_baseline'] ?? 0) === 1;
        $settings = baseline_volume_settings($baseSettings, $machine);
        $machineOee = isset($machine['oee_override']) && is_numeric($machine['oee_override']) ? (float) $machine['oee_override'] : null;
        $availability = calc_machine_availability($machine, $settings, $machineOee);
        $required = 0.0;
        $byClient = [];
        $materialBucket = [];
        $detailBucket = [];
        if ($isBaselineMachine) {
            foreach (baseline_external_rows($machine, $year, $baseline) as $materialRow) {
                $required += (float) $materialRow['required_seconds'];
                calc_material_bucket_add($materialBucket, $materialRow, '', 'Wolumen zewnętrzny');
            }
        }
        foreach ($ops[$machineId] ?? [] as $op) {
            $partId = (int) ($op['part_id'] ?? 0);
            $qty = calloff_quantity($monthly, $partId, $year, $month);
            $share = (float) ($shares[(int) $op['operation_id']] ?? 1);
            if ($qty <= 0 || $share <= 0) {
                continue;
            }
            $weekly = calc_volume_to_weekly($qty * $share, 'monthly', $settings);
            $demand = calc_operation_demand($machine, $op, $weekly, $baseline['materials']);
            $seconds = (float) $demand['seconds'];
            $required += $seconds;
            $client = trim((string) ($op['project_client'] ?? ''));
            $client = $client !== '' ? $client : '—';
            $projectId = (int) ($op['project_id'] ?? 0);
            $label = trim((string) ($op['detail_alias'] ?? $op['detail_sap_number'] ?? $op['detail_designation'] ?? ''));
            if ($label === '') {
                $label = 'detal #' . $partId;
            }
            if (!isset($byClient[$client]['projects'][$projectId])) {
                $byClient[$client]['projects'][$projectId] = ['project_name' => (string) ($op['project_name'] ?? ''), 'required' => 0.0, 'details' => []];
            }
            $byClient[$client]['required'] = ($byClient[$client]['required'] ?? 0) + $seconds;
            $byClient[$client]['projects'][$projectId]['required'] += $seconds;
            $byClient[$client]['projects'][$projectId]['details'][$label] = ($byClient[$client]['projects'][$projectId]['details'][$label] ?? 0) + $seconds;
            $detailLabel = detail_label([
                'sap_number' => $op['detail_sap_number'] ?? null,
                'alias' => $op['detail_alias'] ?? null,
                'free_text' => $op['detail_free_text'] ?? null,
                'designation' => $op['detail_designation'] ?? null,
                'id' => $partId,
            ], $mode);
            $detailKey = $projectId . '|' . $detailLabel;
            if (!isset($detailBucket[$detailKey])) {
                $detailBucket[$detailKey] = [
                    'project_label' => calc_project_label($op),
                    'detail_label' => $detailLabel,
                    'required' => 0.0,
                    'volume' => 0.0,
                    'has_rfq' => false,
                ];
            }
            $detailBucket[$detailKey]['required'] += $seconds;
            $detailBucket[$detailKey]['volume'] += $weekly;
            if (strtoupper((string) ($op['project_status'] ?? '')) === 'RFQ') {
                $detailBucket[$detailKey]['has_rfq'] = true;
            }
            if ($isBaselineMachine) {
                $projectLabel = trim($client . ' / ' . (string) ($op['project_name'] ?? ''));
                foreach ($demand['materials'] as $materialRow) {
                    calc_material_bucket_add($materialBucket, $materialRow, $projectLabel, $label);
                }
            }
        }
        $loads[$machineId] = $availability > 0 ? (int) round(($required / $availability) * 100) : ($required > 0 ? 100 : 0);
        $details[$machineId] = ['required' => $required, 'availability' => $availability, 'clients' => $byClient];
        $details[$machineId]['detail_breakdown'] = [];
        foreach ($detailBucket as $detailKey => $entry) {
            $details[$machineId]['detail_breakdown'][$detailKey] = [
                'project_label' => $entry['project_label'],
                'detail_label' => $entry['detail_label'],
                'contribution_percent' => $availability > 0 ? ($entry['required'] / $availability) * 100 : 0.0,
                'volume_quantity' => $entry['volume'],
                'has_rfq' => $entry['has_rfq'],
            ];
        }
        if ($isBaselineMachine) {
            $details[$machineId]['material_bucket'] = $materialBucket;
        }
    }
    return ['loads' => $loads, 'details' => $details];
}

/**
 * $pdo = baza ze strukturą (produkcja albo kopia scenariusza), $volumesPdo = baza z wolumenami Call offs
 * (kopia scenariusza ich nie zawiera — bez tego widok scenariusza z Call offs kończył się błędem SQL).
 */
function calloff_year_loads(PDO $pdo, int $id, int $yearFrom, int $yearTo, array $statuses, array $types, ?array $onlyIds, ?PDO $volumesPdo = null): array
{
    $monthly = calloff_monthly($volumesPdo ?? $pdo, $id, $yearFrom, $yearTo);
    $baseline = calloff_baseline_bundle($pdo);
    $mode = reference_mode($pdo);
    $byYear = [];
    $materialBreakdownByYear = [];
    $detailBreakdownByYear = [];
    for ($year = $yearFrom; $year <= $yearTo; $year++) {
        $span = calloff_month_span($monthly, $year);
        $sums = [];
        $counts = [];
        $yearBuckets = [];
        $availabilities = [];
        $detailSums = [];
        if ($span !== null) {
            for ($month = $span['from']; $month <= $span['to']; $month++) {
                $monthLoads = calloff_machine_month_loads($pdo, $year, $month, $monthly, $statuses, $types, $onlyIds, $baseline, $mode);
                foreach ($monthLoads['loads'] as $machineId => $load) {
                    $sums[$machineId] = ($sums[$machineId] ?? 0) + $load;
                    $counts[$machineId] = ($counts[$machineId] ?? 0) + 1;
                }
                foreach ($monthLoads['details'] as $machineId => $detail) {
                    $availabilities[$machineId] = (float) ($detail['availability'] ?? 0);
                    // Każdy miesiąc liczy się do średniej za rok (tak jak load_percent), nawet gdy w danym
                    // miesiącu detal nie występuje — inaczej średnia byłaby zawyżona.
                    foreach ($detail['detail_breakdown'] ?? [] as $detailKey => $row) {
                        if (!isset($detailSums[$machineId][$detailKey])) {
                            $detailSums[$machineId][$detailKey] = [
                                'project_label' => $row['project_label'],
                                'detail_label' => $row['detail_label'],
                                'percent_sum' => 0.0,
                                'volume_sum' => 0.0,
                                'has_rfq' => false,
                            ];
                        }
                        $detailSums[$machineId][$detailKey]['percent_sum'] += (float) $row['contribution_percent'];
                        $detailSums[$machineId][$detailKey]['volume_sum'] += (float) $row['volume_quantity'];
                        if ($row['has_rfq']) {
                            $detailSums[$machineId][$detailKey]['has_rfq'] = true;
                        }
                    }
                    if (!isset($detail['material_bucket'])) {
                        continue;
                    }
                    if (!isset($yearBuckets[$machineId])) {
                        $yearBuckets[$machineId] = [];
                    }
                    calloff_merge_material_buckets($yearBuckets[$machineId], $detail['material_bucket']);
                }
            }
        }
        $byYear[$year] = [];
        foreach ($sums as $machineId => $sum) {
            $byYear[$year][$machineId] = $counts[$machineId] > 0 ? (int) round($sum / $counts[$machineId]) : 0;
        }
        $materialBreakdownByYear[$year] = [];
        foreach ($yearBuckets as $machineId => $bucket) {
            $materialBreakdownByYear[$year][$machineId] = calc_material_breakdown($bucket, $availabilities[$machineId] ?? 0);
        }
        $detailBreakdownByYear[$year] = [];
        foreach ($detailSums as $machineId => $byKey) {
            $cnt = $counts[$machineId] ?? 0;
            $rows = [];
            foreach ($byKey as $entry) {
                $rows[] = [
                    'project_label' => $entry['project_label'],
                    'detail_label' => $entry['detail_label'],
                    'contribution_percent' => $cnt > 0 ? round($entry['percent_sum'] / $cnt, 2) : 0.0,
                    'volume_quantity' => $cnt > 0 ? round($entry['volume_sum'] / $cnt, 2) : 0.0,
                    'has_rfq' => $entry['has_rfq'],
                ];
            }
            $detailBreakdownByYear[$year][$machineId] = calloff_detail_breakdown_rows($rows);
        }
    }
    return ['loads' => $byYear, 'material_breakdown' => $materialBreakdownByYear, 'detail_breakdown' => $detailBreakdownByYear];
}

function calloff_source(PDO $pdo): PDO
{
    $scenarioId = (int) ($_GET['scenarioId'] ?? 0);
    if ($scenarioId <= 0) {
        return $pdo;
    }
    $copy = scenario_calculator_database($pdo, $scenarioId);
    if ($copy === null) {
        json_response(404, ['error' => 'Scenariusz nie znaleziony']);
    }
    return $copy;
}

function calloff_calculator(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.view');
    json_response(200, calloff_calculator_payload($pdo, $id));
}

/** Kalkulator Call offs jako tablica (produkcja / scenariusz z ?scenarioId + pola call_off_* z pliku SAP). */
function calloff_calculator_payload(PDO $pdo, int $id): array
{
    $row = calloff_row($pdo, $id);
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $yearFrom = (int) ($_GET['yearFrom'] ?? substr((string) $row['date_from'], 0, 4));
    $yearTo = (int) ($_GET['yearTo'] ?? substr((string) $row['date_to'], 0, 4));
    $yearFrom = max(2000, min(2100, $yearFrom > 0 ? $yearFrom : (int) date('Y')));
    $yearTo = max($yearFrom, min(2100, $yearTo > 0 ? $yearTo : $yearFrom));
    if ($yearTo - $yearFrom > 15) {
        $yearTo = $yearFrom + 15;
    }
    $source = calloff_source($pdo);
    $contract = calculator_contract_flag();
    $types = calc_csv_list('types') ?: calc_csv_list('type');
    $statuses = calculator_statuses();
    $onlyIds = calculator_scope_ids($source);
    $payload = calculator_machines($source, $yearFrom, $yearTo, $statuses, $types, $onlyIds, $contract);
    $loadsResult = calloff_year_loads($source, $id, $yearFrom, $yearTo, $statuses, $types, $onlyIds, $pdo);
    $loads = $loadsResult['loads'];
    $materialBreakdownByYear = $loadsResult['material_breakdown'];
    $detailBreakdownByYear = $loadsResult['detail_breakdown'];
    foreach ($payload as &$machine) {
        $machineId = (int) $machine['machine_id'];
        foreach ($machine['years'] as $year => &$cell) {
            $load = (int) ($loads[(int) $year][$machineId] ?? 0);
            $cell['call_off_load_percent'] = $load;
            $cell['call_off_annual_load_percent'] = $load;
            $cell['call_off_annual_required_sec_per_week'] = 0;
            $cell['call_off_annual_availability_sec_per_week'] = 0;
            $cell['call_off_detail_breakdown'] = $detailBreakdownByYear[(int) $year][$machineId] ?? [];
            $cell['call_off_material_breakdown'] = $materialBreakdownByYear[(int) $year][$machineId] ?? [];
        }
        unset($cell);
    }
    unset($machine);
    $years = [];
    for ($year = $yearFrom; $year <= $yearTo; $year++) {
        if (calloff_month_span(calloff_monthly($pdo, $id, $year, $year), $year) !== null) {
            $years[] = $year;
        }
    }
    return [
        'comparisonId' => $id,
        'yearFrom' => $yearFrom,
        'yearTo' => $yearTo,
        'date_from' => $row['date_from'],
        'date_to' => $row['date_to'],
        'volumeYears' => $years,
        'machines' => $payload,
    ];
}

function calloff_period(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.view');
    json_response(200, calloff_period_payload($pdo, $id));
}

/** Rozbicie miesiąc/tydzień Call offs jako tablica (patrz calloff_calculator_payload). */
function calloff_period_payload(PDO $pdo, int $id): array
{
    $row = calloff_row($pdo, $id);
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $year = (int) ($_GET['year'] ?? 0);
    if ($year < 2000 || $year > 2100) {
        json_response(400, ['error' => 'Invalid year']);
    }
    $source = calloff_source($pdo);
    $savedScenario = $_GET['scenarioId'] ?? null;
    unset($_GET['scenarioId']);
    $base = calculator_period_breakdown($source);
    if ($savedScenario !== null) {
        $_GET['scenarioId'] = $savedScenario;
    }
    $monthly = calloff_monthly($pdo, $id, $year, $year);
    $types = calc_csv_list('types') ?: calc_csv_list('type');
    $statuses = calculator_statuses();
    $onlyIds = calculator_scope_ids($source);
    $baseline = calloff_baseline_bundle($source);
    $mode = reference_mode($source);
    $byMonth = [];
    $materialBreakdownByMonth = [];
    $detailBreakdownByMonth = [];
    for ($month = 1; $month <= 12; $month++) {
        $monthResult = calloff_machine_month_loads($source, $year, $month, $monthly, $statuses, $types, $onlyIds, $baseline, $mode);
        $byMonth[$month] = $monthResult['loads'];
        $materialBreakdownByMonth[$month] = [];
        $detailBreakdownByMonth[$month] = [];
        foreach ($monthResult['details'] as $machineId => $detail) {
            $detailBreakdownByMonth[$month][$machineId] = calloff_detail_breakdown_rows($detail['detail_breakdown'] ?? []);
            if (!isset($detail['material_bucket'])) {
                continue;
            }
            $materialBreakdownByMonth[$month][$machineId] = calc_material_breakdown($detail['material_bucket'], (float) ($detail['availability'] ?? 0));
        }
    }
    foreach ($base['machines'] as &$machine) {
        $machineId = (int) $machine['machine_id'];
        foreach ($machine['months'] as $month => &$cell) {
            $load = (int) ($byMonth[(int) $month][$machineId] ?? 0);
            $cell['call_off_load_percent'] = $load;
            $cell['call_off_detail_breakdown'] = $detailBreakdownByMonth[(int) $month][$machineId] ?? [];
            $cell['call_off_material_breakdown'] = $materialBreakdownByMonth[(int) $month][$machineId] ?? [];
            foreach ($cell['weeks'] as &$week) {
                $week['call_off_load_percent'] = $load;
                $week['call_off_detail_breakdown'] = $cell['call_off_detail_breakdown'];
                $week['call_off_material_breakdown'] = $materialBreakdownByMonth[(int) $month][$machineId] ?? [];
            }
            unset($week);
        }
        unset($cell);
    }
    unset($machine);
    return $base;
}

function calloff_markers(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.view');
    if (!calloff_row($pdo, $id)) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $savedScenario = $_GET['scenarioId'] ?? null;
    unset($_GET['scenarioId']);
    $markers = calculator_sop_eop_markers(calloff_source($pdo));
    if ($savedScenario !== null) {
        $_GET['scenarioId'] = $savedScenario;
    }
    json_response(200, $markers);
}

function calloff_breakdown(PDO $pdo, array $machines, int $year, ?int $month): array
{
    $comparisonId = (int) ($_GET['callOffComparisonId'] ?? 0);
    if ($comparisonId <= 0 || $machines === []) {
        return ['load_percent' => null, 'clients' => []];
    }
    $monthly = calloff_monthly($pdo, $comparisonId, $year, $year);
    $span = calloff_month_span($monthly, $year);
    if ($span === null) {
        return ['load_percent' => 0, 'clients' => []];
    }
    $monthFrom = $month ?? $span['from'];
    $monthTo = $month ?? $span['to'];
    $types = calc_csv_list('types') ?: calc_csv_list('type');
    $statuses = calculator_statuses();
    $onlyIds = array_map('intval', array_keys($machines));
    $baseline = calloff_baseline_bundle($pdo);
    $mode = reference_mode($pdo);
    $sum = 0;
    $count = 0;
    $clients = [];
    for ($item = $monthFrom; $item <= $monthTo; $item++) {
        $result = calloff_machine_month_loads($pdo, $year, $item, $monthly, $statuses, $types, $onlyIds, $baseline, $mode);
        foreach ($result['loads'] as $load) {
            $sum += $load;
            $count++;
        }
        if ($month !== null) {
            foreach ($result['details'] as $detail) {
                $availability = (float) ($detail['availability'] ?? 0);
                foreach ($detail['clients'] as $client => $node) {
                    if (!isset($clients[$client])) {
                        $clients[$client] = ['required' => 0.0, 'projects' => []];
                    }
                    $clients[$client]['required'] += (float) ($node['required'] ?? 0);
                    $clients[$client]['availability'] = ($clients[$client]['availability'] ?? 0) + $availability;
                    foreach ($node['projects'] as $projectId => $project) {
                        if (!isset($clients[$client]['projects'][$projectId])) {
                            $clients[$client]['projects'][$projectId] = $project;
                            $clients[$client]['projects'][$projectId]['availability'] = $availability;
                        } else {
                            $clients[$client]['projects'][$projectId]['required'] += $project['required'];
                        }
                    }
                }
            }
        }
    }
    $toLoad = function (float $seconds, float $availability): float {
        if ($availability <= 0) {
            return $seconds > 0 ? 100.0 : 0.0;
        }
        return round(($seconds / $availability) * 10000) / 100;
    };
    $clientRows = [];
    foreach ($clients as $client => $node) {
        $projects = [];
        foreach ($node['projects'] as $projectId => $project) {
            $details = [];
            foreach ($project['details'] as $label => $required) {
                $details[] = [
                    'detail_label' => $label,
                    'load_percent' => $toLoad((float) $required, (float) ($project['availability'] ?? $node['availability'] ?? 0)),
                    'share_percent' => (float) ($node['required'] ?? 0) > 0 ? round(((float) $required / (float) $node['required']) * 10000) / 100 : 0,
                    'has_rfq' => false,
                ];
            }
            $projects[] = [
                'project_id' => $projectId,
                'project_name' => $project['project_name'],
                'load_percent' => $toLoad((float) $project['required'], (float) ($project['availability'] ?? $node['availability'] ?? 0)),
                'share_percent' => 0,
                'details' => $details,
            ];
        }
        $clientRows[] = [
            'client' => $client,
            'load_percent' => $toLoad((float) $node['required'], (float) ($node['availability'] ?? 0)),
            'share_percent' => 0,
            'projects' => $projects,
        ];
    }
    return [
        'load_percent' => $count > 0 ? (int) round($sum / $count) : 0,
        'clients' => $clientRows,
    ];
}

function calloff_uploaded_file(): array
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 0 && $_POST === [] && $_FILES === []) {
        json_response(413, ['error' => 'Plik jest za duży dla limitu przesyłania PHP (post_max_size/upload_max_filesize na serwerze).']);
    }
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            json_response(413, ['error' => 'Plik jest za duży dla limitu przesyłania PHP (post_max_size/upload_max_filesize na serwerze).']);
        }
        json_response(400, ['error' => 'Brak pliku SalesFcst (pole: file)']);
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        json_response(400, ['error' => 'Brak pliku SalesFcst (pole: file)']);
    }
    $name = trim((string) ($file['name'] ?? ''));
    return ['tmp' => $tmp, 'name' => $name !== '' ? $name : 'SalesFcst.xlsx'];
}

function calloff_create(PDO $pdo): void
{
    require_permission($pdo, 'call_offs.edit');
    $name = trim((string) ($_POST['name'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    if ($name === '') {
        json_response(400, ['error' => 'Nazwa jest wymagana']);
    }
    $file = calloff_uploaded_file();
    try {
        $sheet = salesfcst_rows_from_file($file['tmp']);
        $range = salesfcst_detect_range($sheet);
    } catch (RuntimeException $error) {
        json_response(400, ['error' => $error->getMessage()]);
    }
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO call_off_comparisons (name, date_from, date_to, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$name, $range['date_from'], $range['date_to'], $notes !== '' ? $notes : null, $now, $now]);
        $id = (int) $pdo->lastInsertId();
        $import = salesfcst_import($pdo, $id, $file['tmp'], $file['name'], $range['date_from'], $range['date_to'], $sheet);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof RuntimeException) {
            json_response(400, ['error' => $error->getMessage()]);
        }
        json_response(400, ['error' => 'Błąd tworzenia porównania: ' . $error->getMessage()]);
    }
    $row = calloff_row($pdo, $id);
    $public = calloff_public($row, 0);
    $public['last_import'] = $import;
    json_response(201, $public);
}

function calloff_import(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.edit');
    $row = calloff_row($pdo, $id);
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    if (trim((string) ($row['archived_at'] ?? '')) !== '') {
        json_response(400, ['error' => 'Porównanie jest zarchiwizowane — import wyłączony.']);
    }
    $file = calloff_uploaded_file();
    $pdo->beginTransaction();
    try {
        $import = salesfcst_import($pdo, $id, $file['tmp'], $file['name'], (string) $row['date_from'], (string) $row['date_to']);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof RuntimeException) {
            json_response(400, ['error' => $error->getMessage()]);
        }
        json_response(400, ['error' => 'Błąd importu pliku']);
    }
    json_response(200, $import);
}

function calloff_send_file(string $path, string $downloadName, string $type): void
{
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

function calloff_download_source(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.download');
    $row = calloff_row($pdo, $id);
    if (!$row) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $path = salesfcst_source_path($id, $row['source_stored_filename'] ?? null);
    if ($path === null) {
        json_response(404, ['error' => 'Brak zapisanego pliku źródłowego']);
    }
    $name = trim((string) ($row['source_filename'] ?? ''));
    calloff_send_file($path, $name !== '' ? $name : 'SalesFcst.xlsx', 'application/octet-stream');
}

function calloff_download_unmatched(PDO $pdo, int $id): void
{
    require_permission($pdo, 'call_offs.download');
    if (!calloff_row($pdo, $id)) {
        json_response(404, ['error' => 'Nie znaleziono porównania']);
    }
    $path = salesfcst_unmatched_path($id);
    if ($path === null) {
        json_response(404, ['error' => 'Brak raportu niedopasowanych referencji']);
    }
    calloff_send_file($path, rl('unmatched.csv'), 'text/csv; charset=UTF-8');
}

function handle_calloffs(string $method, string $path): bool
{
    if (!str_starts_with($path, '/call-offs')) {
        return false;
    }
    $pdo = open_database();
    bootstrap_admin($pdo);
    if ($method === 'POST' && $path === '/call-offs') {
        calloff_create($pdo);
    }
    if ($method === 'POST' && preg_match('#^/call-offs/(\d+)/import-sales-fcst$#', $path, $match) === 1) {
        calloff_import($pdo, (int) $match[1]);
    }
    if ($method === 'GET' && preg_match('#^/call-offs/(\d+)/source-file$#', $path, $match) === 1) {
        calloff_download_source($pdo, (int) $match[1]);
    }
    if ($method === 'GET' && preg_match('#^/call-offs/(\d+)/unmatched-report$#', $path, $match) === 1) {
        calloff_download_unmatched($pdo, (int) $match[1]);
    }
    if ($method !== 'GET') {
        return false;
    }
    if ($path === '/call-offs') {
        calloff_list($pdo);
    }
    if (preg_match('#^/call-offs/(\d+)$#', $path, $match) === 1) {
        calloff_get($pdo, (int) $match[1]);
    }
    if (preg_match('#^/call-offs/(\d+)/calculator$#' , $path, $match) === 1) {
        calloff_calculator($pdo, (int) $match[1]);
    }
    if (preg_match('#^/call-offs/(\d+)/calculator/period-breakdown$#', $path, $match) === 1) {
        calloff_period($pdo, (int) $match[1]);
    }
    if (preg_match('#^/call-offs/(\d+)/calculator/sop-eop-markers$#', $path, $match) === 1) {
        calloff_markers($pdo, (int) $match[1]);
    }
    return false;
}
