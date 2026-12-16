<?php
declare(strict_types=1);

require_once __DIR__ . '/data_import.php';
require_once __DIR__ . '/report_i18n.php';

/*
 * Administracja → Raporty: katalog gotowych raportów (Excel), z których użytkownik zaznacza checkboxami
 * te, których potrzebuje. Wynik: jeden skoroszyt (arkusz na raport) albo ZIP z osobnym plikiem na raport.
 *
 * GET  /admin/reports           — katalog raportów + dostępne statusy do filtrów
 * POST /admin/reports/download  — {ids: [...], project_statuses: [...], machine_statuses: [...], mode: 'workbook'|'zip'}
 */

const REPORTS_WORKBOOK_FILENAME = 'capacity_raporty.xlsx';
const REPORTS_ZIP_FILENAME = 'capacity_raporty.zip';

function reports_group_labels(): array
{
    return [
        'machines' => 'Maszyny',
        'designations' => 'Detale',
        'projects' => 'Projekty',
        'operations' => 'Operacje',
        'tools' => 'Narzędzia',
        'volumes' => 'Wolumeny',
        'other' => 'Inne',
    ];
}

/**
 * @return array<string, array{group:string,title:string,description:string,columns:string[],uses:string[],build:callable}>
 */
function reports_catalog(): array
{
    return [
        'machines_list' => [
            'group' => 'machines',
            'title' => 'Lista maszyn ze statusami',
            'description' => 'Wszystkie maszyny: numer, typ, status, lokalizacja, parametry oraz liczba aktywnych operacji i projektów.',
            'columns' => ['numer wewnętrzny', 'SAP', 'typ', 'status', 'lokalizacja', 'wykorzystanie', 'OEE', 'wymiary', 'baseline', 'liczba operacji', 'liczba projektów'],
            'uses' => ['machines', 'projects'],
            'build' => 'reports_build_machines_list',
        ],
        'machines_status_matrix' => [
            'group' => 'machines',
            'title' => 'Maszyny: typ × status (zestawienie)',
            'description' => 'Liczba maszyn w każdym typie, rozbita na statusy active / inactive / RFQ.',
            'columns' => ['typ', 'active', 'inactive', 'RFQ', 'razem'],
            'uses' => ['machines'],
            'build' => 'reports_build_machines_matrix',
        ],
        'machines_unused' => [
            'group' => 'machines',
            'title' => 'Maszyny bez operacji (wolne)',
            'description' => 'Maszyny, do których nie jest przypisana żadna aktywna operacja.',
            'columns' => ['numer wewnętrzny', 'SAP', 'typ', 'status', 'lokalizacja'],
            'uses' => ['machines', 'projects'],
            'build' => 'reports_build_machines_unused',
        ],
        'machines_projects' => [
            'group' => 'machines',
            'title' => 'Maszyny i projekty, które na nich pracują',
            'description' => 'Dla każdej pary maszyna × projekt: liczba operacji, detali i faz procesu.',
            'columns' => ['maszyna', 'typ', 'status maszyny', 'klient', 'projekt', 'status projektu', 'liczba operacji', 'liczba detali', 'fazy'],
            'uses' => ['machines', 'projects'],
            'build' => 'reports_build_machines_projects',
        ],
        'machines_alternatives' => [
            'group' => 'machines',
            'title' => 'Maszyny alternatywne',
            'description' => 'Pary maszyn zdefiniowane jako alternatywa dla siebie.',
            'columns' => ['maszyna', 'typ', 'status', 'alternatywa', 'typ alternatywy', 'status alternatywy'],
            'uses' => ['machines'],
            'build' => 'reports_build_machines_alternatives',
        ],
        'designations_projects' => [
            'group' => 'designations',
            'title' => 'Lista detali i projektów, do których należą',
            'description' => 'Jeden wiersz = detal w projekcie: SAP, alias, opis, strona, projekt, status, SOP/EOP, tryb wolumenu.',
            'columns' => ['SAP', 'alias', 'opis', 'strona', 'klient', 'projekt', 'status projektu', 'SOP', 'EOP', 'tryb wolumenu', 'liczba operacji', 'status detalu'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_projects',
        ],
        'designations_summary' => [
            'group' => 'designations',
            'title' => 'Detale: liczba i lista projektów',
            'description' => 'Jeden wiersz = detal z katalogu: w ilu projektach występuje i w jakich (także detale bez projektu).',
            'columns' => ['SAP', 'alias', 'opis', 'status detalu', 'liczba projektów', 'projekty'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_summary',
        ],
        'designations_unassigned' => [
            'group' => 'designations',
            'title' => 'Detale niepodpięte do żadnego projektu',
            'description' => 'Detale z katalogu, które nie występują w żadnym projekcie.',
            'columns' => ['SAP', 'alias', 'opis', 'numer SONAR'],
            'uses' => [],
            'build' => 'reports_build_designations_unassigned',
        ],
        'designations_nests' => [
            'group' => 'designations',
            'title' => 'Detale: projekt, operacja i liczba gniazd',
            'description' => 'Jeden wiersz = aktywna operacja detalu w projekcie: faza, maszyna, liczba gniazd, czas cyklu, parametry alternatywne.',
            'columns' => ['SAP', 'alias', 'opis', 'klient', 'projekt', 'status projektu', 'faza', 'maszyna', 'typ maszyny', 'gniazda', 'czas cyklu [s]', 'alt. gniazda', 'alt. czas cyklu [s]', 'status detalu'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_nests',
        ],
        'designations_nests_summary' => [
            'group' => 'designations',
            'title' => 'Detal w projekcie: gniazda wg faz (zwięźle)',
            'description' => 'Jeden wiersz = detal w projekcie; gniazda pogrupowane po fazach (np. „Tłoczenie: 4; Montaż: 2”).',
            'columns' => ['SAP', 'alias', 'opis', 'klient', 'projekt', 'status projektu', 'liczba operacji', 'min gniazd', 'maks gniazd', 'gniazda wg faz'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_nests_summary',
        ],
        'designations_joint' => [
            'group' => 'designations',
            'title' => 'Detale: operacje, czas cyklu, gniazda i sety',
            'description' => 'Jeden wiersz = detal w aktywnej operacji projektu: SAP, klient, statusy, projekt, faza, maszyna, czas cyklu i gniazda. Set (wspólna operacja 2+ detali) daje wiersz dla każdego detalu; kolumna „w secie z innym detalem” pokazuje, czy detal dzieli operację z innym.',
            'columns' => ['SAP', 'alias', 'opis', 'klient', 'projekt', 'status projektu', 'status detalu', 'faza', 'maszyna', 'czas cyklu [s]', 'gniazda', 'typ operacji', 'w secie z innym detalem', 'detale w secie'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_joint',
        ],
        'designations_sets_merged' => [
            'group' => 'designations',
            'title' => 'Detale: operacje w jednym wierszu (sety scalone)',
            'description' => 'Jeden wiersz = operacja. Set (2+ detali w jednej operacji) jest w jednym wierszu: SAP, alias i opis połączone znakiem „+”, czas cyklu i gniazda jako średnia z detali setu (w secie są takie same).',
            'columns' => ['SAP', 'alias', 'opis', 'klient', 'projekt', 'status projektu', 'status detalu', 'faza', 'maszyna', 'czas cyklu [s]', 'gniazda', 'typ operacji', 'liczba detali'],
            'uses' => ['projects'],
            'build' => 'reports_build_designations_sets_merged',
        ],
        'designations_sonar' => [
            'group' => 'designations',
            'title' => 'Detale: numery SONAR i udziały',
            'description' => 'Numery SONAR (do 4) z udziałami oraz informacja o braku numeru lub udziału.',
            'columns' => ['SAP', 'alias', 'opis', 'SONAR 1 / udział', 'SONAR 2 / udział', 'SONAR 3 / udział', 'SONAR 4 / udział', 'uwaga'],
            'uses' => [],
            'build' => 'reports_build_designations_sonar',
        ],
        'parts_without_operations' => [
            'group' => 'designations',
            'title' => 'Detale w projektach bez operacji',
            'description' => 'Detale przypisane do projektu, dla których nie utworzono jeszcze żadnej aktywnej operacji.',
            'columns' => ['SAP', 'alias', 'opis', 'strona', 'klient', 'projekt', 'status projektu'],
            'uses' => ['projects'],
            'build' => 'reports_build_parts_without_operations',
        ],
        'projects_list' => [
            'group' => 'projects',
            'title' => 'Lista projektów',
            'description' => 'Projekty ze statusem, SOP, EOP (także pierwotnym), liczbą detali, operacji, maszyn i załączników.',
            'columns' => ['klient', 'projekt', 'status', 'SOP', 'EOP', 'EOP pierwotny', 'liczba detali', 'liczba operacji', 'liczba maszyn', 'załączniki'],
            'uses' => ['projects'],
            'build' => 'reports_build_projects_list',
        ],
        'projects_empty' => [
            'group' => 'projects',
            'title' => 'Projekty bez detali lub bez operacji',
            'description' => 'Projekty, w których brakuje detali albo żaden detal nie ma operacji.',
            'columns' => ['klient', 'projekt', 'status', 'SOP', 'EOP', 'liczba detali', 'liczba operacji', 'uwaga'],
            'uses' => ['projects'],
            'build' => 'reports_build_projects_empty',
        ],
        'projects_eop_extensions' => [
            'group' => 'projects',
            'title' => 'Historia przedłużeń EOP',
            'description' => 'Wszystkie zarejestrowane przedłużenia EOP projektów (EOP przed, po, data).',
            'columns' => ['klient', 'projekt', 'status', 'EOP przed', 'EOP po', 'data'],
            'uses' => ['projects'],
            'build' => 'reports_build_eop_extensions',
        ],
        'operations_full' => [
            'group' => 'operations',
            'title' => 'Pełna lista operacji',
            'description' => 'Wszystkie operacje: projekt, detal, faza, maszyna, czas cyklu, gniazda, OEE, obciążenie, wolumen bazowy.',
            'columns' => ['klient', 'projekt', 'status projektu', 'SAP', 'alias', 'opis', 'strona', 'faza', 'maszyna', 'typ maszyny', 'czas cyklu [s]', 'gniazda', 'OEE', '% obciążenia', 'wolumen', 'jednostka', 'OPF', 'aktywna', 'status detalu', 'narzędzia'],
            'uses' => ['projects'],
            'build' => 'reports_build_operations_full',
        ],
        'tools_list' => [
            'group' => 'tools',
            'title' => 'Lista narzędzi',
            'description' => 'Wszystkie narzędzia: numer wewnętrzny, SAP, typ (faza procesu), opis, liczba gniazd i referencji, wymiary, waga, uwagi oraz liczba operacji, do których są przypisane.',
            'columns' => ['numer wewnętrzny', 'SAP', 'typ (faza procesu)', 'opis', 'liczba gniazd', 'liczba referencji', 'szerokość [mm]', 'głębokość [mm]', 'wysokość [mm]', 'waga [kg]', 'uwagi', 'liczba operacji'],
            'uses' => [],
            'build' => 'reports_build_tools_list',
        ],
        'tools_operations' => [
            'group' => 'tools',
            'title' => 'Narzędzia i operacje, do których są przypisane',
            'description' => 'Jeden wiersz = narzędzie przypisane do operacji: dane narzędzia oraz projekt, detal, faza, maszyna i gniazda operacji.',
            'columns' => ['narzędzie: numer wewnętrzny', 'narzędzie: SAP', 'narzędzie: typ', 'klient', 'projekt', 'status projektu', 'SAP', 'alias', 'opis', 'faza', 'maszyna', 'typ maszyny', 'gniazda', 'aktywna'],
            'uses' => ['projects'],
            'build' => 'reports_build_tools_operations',
        ],
        'operations_alternative' => [
            'group' => 'operations',
            'title' => 'Operacje z parametrami alternatywnymi',
            'description' => 'Operacje, które mają zdefiniowany alternatywny czas cyklu / gniazda / OEE oraz czy kalkulator ich używa.',
            'columns' => ['klient', 'projekt', 'SAP', 'alias', 'faza', 'maszyna', 'czas cyklu', 'alt. czas cyklu', 'gniazda', 'alt. gniazda', 'OEE', 'alt. OEE', 'w kalkulatorze', 'komentarz'],
            'uses' => ['projects'],
            'build' => 'reports_build_operations_alternative',
        ],
        'volumes_parts' => [
            'group' => 'volumes',
            'title' => 'Wolumeny produkcyjne detali (rok bieżący i następne)',
            'description' => 'Efektywny roczny wolumen produkcyjny każdego detala w projekcie, kolumna na każdy rok (tylko w okresie SOP–EOP).',
            'columns' => ['SAP', 'alias', 'opis', 'klient', 'projekt', 'status projektu', 'tryb wolumenu', 'EOP', '… kolumna na każdy rok'],
            'uses' => ['projects'],
            'build' => 'reports_build_volumes_parts',
        ],
        'volumes_projects' => [
            'group' => 'volumes',
            'title' => 'Wolumeny projektów (produkcyjne i kontraktowe)',
            'description' => 'Wolumeny roczne projektów (z tabel projektu), kolumna na każdy rok od roku bieżącego.',
            'columns' => ['klient', 'projekt', 'status projektu', 'typ wolumenu', '… kolumna na każdy rok'],
            'uses' => ['projects'],
            'build' => 'reports_build_volumes_projects',
        ],
        'attachments' => [
            'group' => 'other',
            'title' => 'Załączniki projektów',
            'description' => 'Lista plików dołączonych do projektów: opis, plik, rozmiar, data i autor.',
            'columns' => ['klient', 'projekt', 'status projektu', 'opis', 'plik', 'rozmiar [KB]', 'data', 'autor', 'udostępniony'],
            'uses' => ['projects'],
            'build' => 'reports_build_attachments',
        ],
    ];
}

/* ---------------------------------------------------------------------- */
/* Pomocnicze                                                             */
/* ---------------------------------------------------------------------- */

/** @param string[] $values */
function reports_in(PDO $pdo, string $column, array $values): string
{
    if ($values === []) {
        return '1=1';
    }
    return $column . ' IN (' . implode(',', array_map(static fn(string $v): string => $pdo->quote($v), $values)) . ')';
}

function reports_clean_list(mixed $raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $v) {
        $v = trim((string) $v);
        if ($v !== '') {
            $out[$v] = true;
        }
    }
    return array_keys($out);
}

function reports_date_text(mixed $value): string
{
    return trim((string) ($value ?? ''));
}

function reports_num(mixed $value): int|float|string
{
    if ($value === null || $value === '') {
        return '';
    }
    if (!is_numeric($value)) {
        return (string) $value;
    }
    $f = (float) $value;
    return abs($f - round($f)) < 1e-9 ? (int) round($f) : round($f, 4);
}

function reports_part_status(mixed $value): string
{
    return (string) $value === 'inactive' ? rl('nieaktywny') : rl('aktywny');
}

function reports_project_filter(PDO $pdo, array $filters, string $col = 'p.status'): string
{
    return reports_in($pdo, $col, $filters['project_statuses']);
}

function reports_project_label(array $row): string
{
    return trim((string) $row['client'] . ' / ' . (string) $row['project'], ' /');
}

/** Wspólna część SELECT: dane detalu (z katalogu lub z oznaczenia części). */
const REPORTS_PART_COLUMNS =
    "COALESCE(pd.sap_number, '') AS sap,
     COALESCE(NULLIF(pd.alias, ''), pt.designation) AS alias,
     COALESCE(pd.free_text, '') AS free_text";

/* ---------------------------------------------------------------------- */
/* Maszyny                                                                */
/* ---------------------------------------------------------------------- */

function reports_build_machines_list(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $mf = reports_in($pdo, 'm.status', $f['machine_statuses']);
    $rows = [];
    foreach ($pdo->query(
        "SELECT m.internal_number, m.sap_number, m.type, m.status, m.location, m.machine_usage, m.oee_override,
                m.width_mm, m.depth_mm, m.height_mm, m.stroke_mm, m.is_baseline,
                (SELECT COUNT(*) FROM operations o JOIN projects p ON p.id = o.project_id
                  WHERE o.machine_id = m.id AND o.is_active = 1 AND COALESCE((SELECT dd.status FROM parts pp JOIN part_designations dd ON dd.id = pp.designation_id WHERE pp.id = o.part_id), 'active') = 'active' AND $pf) AS ops,
                (SELECT COUNT(DISTINCT o.project_id) FROM operations o JOIN projects p ON p.id = o.project_id
                  WHERE o.machine_id = m.id AND o.is_active = 1 AND COALESCE((SELECT dd.status FROM parts pp JOIN part_designations dd ON dd.id = pp.designation_id WHERE pp.id = o.part_id), 'active') = 'active' AND $pf) AS projects
         FROM machines m WHERE $mf ORDER BY m.type, m.internal_number"
    ) as $r) {
        $dims = array_filter([$r['width_mm'], $r['depth_mm'], $r['height_mm']], static fn($v) => $v !== null && $v !== '');
        $rows[] = [
            (string) $r['internal_number'], (string) $r['sap_number'], (string) $r['type'], (string) $r['status'],
            (string) $r['location'], reports_num($r['machine_usage']), reports_num($r['oee_override']),
            $dims === [] ? '' : implode(' × ', array_map('reports_num', $dims)),
            (int) $r['is_baseline'] === 1 ? rl('tak') : '',
            (int) $r['ops'], (int) $r['projects'],
        ];
    }
    return [
        'headers' => ['numer_wewnetrzny', 'sap', 'typ', 'status', 'lokalizacja', 'wykorzystanie', 'oee', 'wymiary_mm (szer × gł × wys)', 'baseline', 'liczba_operacji', 'liczba_projektow'],
        'rows' => $rows,
    ];
}

function reports_build_machines_matrix(PDO $pdo, array $f): array
{
    $mf = reports_in($pdo, 'm.status', $f['machine_statuses']);
    $matrix = [];
    foreach ($pdo->query("SELECT m.type, m.status, COUNT(*) AS n FROM machines m WHERE $mf GROUP BY m.type, m.status ORDER BY m.type") as $r) {
        $matrix[(string) $r['type']][(string) $r['status']] = (int) $r['n'];
    }
    $rows = [];
    $totals = ['active' => 0, 'inactive' => 0, 'RFQ' => 0];
    foreach ($matrix as $type => $byStatus) {
        $line = [$type];
        $sum = 0;
        foreach (['active', 'inactive', 'RFQ'] as $status) {
            $n = $byStatus[$status] ?? 0;
            $line[] = $n;
            $sum += $n;
            $totals[$status] += $n;
        }
        $line[] = $sum;
        $rows[] = $line;
    }
    $rows[] = [rl('RAZEM'), $totals['active'], $totals['inactive'], $totals['RFQ'], array_sum($totals)];
    return ['headers' => ['typ', 'active', 'inactive', 'RFQ', 'razem'], 'rows' => $rows];
}

function reports_build_machines_unused(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $mf = reports_in($pdo, 'm.status', $f['machine_statuses']);
    $rows = [];
    foreach ($pdo->query(
        "SELECT m.internal_number, m.sap_number, m.type, m.status, m.location FROM machines m
         WHERE $mf AND NOT EXISTS (
            SELECT 1 FROM operations o JOIN projects p ON p.id = o.project_id
            WHERE o.machine_id = m.id AND o.is_active = 1 AND COALESCE((SELECT dd.status FROM parts pp JOIN part_designations dd ON dd.id = pp.designation_id WHERE pp.id = o.part_id), 'active') = 'active' AND $pf)
         ORDER BY m.type, m.internal_number"
    ) as $r) {
        $rows[] = [(string) $r['internal_number'], (string) $r['sap_number'], (string) $r['type'], (string) $r['status'], (string) $r['location']];
    }
    return ['headers' => ['numer_wewnetrzny', 'sap', 'typ', 'status', 'lokalizacja'], 'rows' => $rows];
}

function reports_build_machines_projects(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $mf = reports_in($pdo, 'm.status', $f['machine_statuses']);
    $rows = [];
    foreach ($pdo->query(
        "SELECT m.internal_number, m.type, m.status AS machine_status, p.client, p.name AS project, p.status AS project_status,
                COUNT(*) AS ops, COUNT(DISTINCT o.part_id) AS parts, GROUP_CONCAT(DISTINCT ph.name) AS phases
         FROM operations o
         JOIN machines m ON m.id = o.machine_id
         JOIN projects p ON p.id = o.project_id
         JOIN process_phases ph ON ph.id = o.phase_id
         WHERE o.is_active = 1 AND COALESCE((SELECT dd.status FROM parts pp JOIN part_designations dd ON dd.id = pp.designation_id WHERE pp.id = o.part_id), 'active') = 'active' AND $pf AND $mf
         GROUP BY m.id, p.id ORDER BY m.type, m.internal_number, p.client, p.name"
    ) as $r) {
        $rows[] = [
            (string) $r['internal_number'], (string) $r['type'], (string) $r['machine_status'], (string) $r['client'],
            (string) $r['project'], (string) $r['project_status'], (int) $r['ops'], (int) $r['parts'], str_replace(',', ', ', (string) $r['phases']),
        ];
    }
    return ['headers' => ['maszyna', 'typ', 'status_maszyny', 'klient', 'projekt', 'status_projektu', 'liczba_operacji', 'liczba_detali', 'fazy'], 'rows' => $rows];
}

function reports_build_machines_alternatives(PDO $pdo, array $f): array
{
    $mf = reports_in($pdo, 'm.status', $f['machine_statuses']);
    $rows = [];
    foreach ($pdo->query(
        "SELECT m.internal_number, m.type, m.status, a.internal_number AS alt_number, a.type AS alt_type, a.status AS alt_status
         FROM machine_alternatives ma
         JOIN machines m ON m.id = ma.machine_id
         JOIN machines a ON a.id = ma.alternative_machine_id
         WHERE $mf ORDER BY m.type, m.internal_number, a.internal_number"
    ) as $r) {
        $rows[] = [(string) $r['internal_number'], (string) $r['type'], (string) $r['status'], (string) $r['alt_number'], (string) $r['alt_type'], (string) $r['alt_status']];
    }
    return ['headers' => ['maszyna', 'typ', 'status', 'alternatywa', 'typ_alternatywy', 'status_alternatywy'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Detale                                                                 */
/* ---------------------------------------------------------------------- */

function reports_build_designations_projects(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        'SELECT ' . REPORTS_PART_COLUMNS . ", pt.side, pt.volume_mode, COALESCE(pd.status, 'active') AS part_status, p.client, p.name AS project, p.status AS project_status, p.sop, p.eop,
                (SELECT COUNT(*) FROM operations o WHERE o.part_id = pt.id AND o.is_active = 1) AS ops
         FROM parts pt
         JOIN projects p ON p.id = pt.project_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf ORDER BY p.client, p.name, alias, pt.id"
    ) as $r) {
        $rows[] = [
            (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'], (string) $r['side'], (string) $r['client'], (string) $r['project'],
            (string) $r['project_status'], format_sop_eop($r['sop']), format_sop_eop($r['eop']), (string) $r['volume_mode'], (int) $r['ops'], reports_part_status($r['part_status']),
        ];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'strona', 'klient', 'projekt', 'status_projektu', 'sop', 'eop', 'tryb_wolumenu', 'liczba_operacji', 'status_detalu'], 'rows' => $rows];
}

function reports_build_designations_summary(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $byDesignation = [];
    foreach ($pdo->query(
        "SELECT pt.designation_id, p.id AS pid, p.client, p.name AS project, p.status
         FROM parts pt JOIN projects p ON p.id = pt.project_id
         WHERE pt.designation_id IS NOT NULL AND $pf ORDER BY p.client, p.name"
    ) as $r) {
        $byDesignation[(int) $r['designation_id']][(int) $r['pid']] = trim((string) $r['client'] . ' / ' . (string) $r['project'], ' /') . ' [' . $r['status'] . ']';
    }
    $rows = [];
    foreach ($pdo->query("SELECT id, sap_number, COALESCE(NULLIF(alias, ''), designation) AS alias, free_text, status FROM part_designations ORDER BY COALESCE(sap_number, alias), id") as $r) {
        $projects = $byDesignation[(int) $r['id']] ?? [];
        $rows[] = [(string) $r['sap_number'], (string) $r['alias'], (string) $r['free_text'], reports_part_status($r['status']), count($projects), implode('; ', $projects)];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'status_detalu', 'liczba_projektow', 'projekty'], 'rows' => $rows];
}

function reports_build_designations_unassigned(PDO $pdo, array $f): array
{
    $rows = [];
    foreach ($pdo->query(
        "SELECT pd.sap_number, COALESCE(NULLIF(pd.alias, ''), pd.designation) AS alias, pd.free_text, pd.sonar_part_code FROM part_designations pd
         WHERE NOT EXISTS (SELECT 1 FROM parts pt WHERE pt.designation_id = pd.id)
         ORDER BY COALESCE(pd.sap_number, pd.alias), pd.id"
    ) as $r) {
        $rows[] = [(string) $r['sap_number'], (string) $r['alias'], (string) $r['free_text'], (string) $r['sonar_part_code']];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'numer_sonar'], 'rows' => $rows];
}

function reports_build_designations_nests(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        'SELECT ' . REPORTS_PART_COLUMNS . ", p.client, p.name AS project, p.status AS project_status, ph.name AS phase,
                m.internal_number AS machine, m.type AS machine_type, o.nests_count, o.cycle_time_seconds, o.alt_nests_count, o.alt_cycle_time_seconds, COALESCE(pd.status, 'active') AS part_status
         FROM operations o
         JOIN parts pt ON pt.id = o.part_id
         JOIN projects p ON p.id = o.project_id
         JOIN machines m ON m.id = o.machine_id
         JOIN process_phases ph ON ph.id = o.phase_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE o.is_active = 1 AND $pf ORDER BY p.client, p.name, alias, ph.name, o.id"
    ) as $r) {
        $rows[] = [
            (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'], (string) $r['client'], (string) $r['project'], (string) $r['project_status'],
            (string) $r['phase'], (string) $r['machine'], (string) $r['machine_type'], (int) $r['nests_count'], reports_num($r['cycle_time_seconds']),
            reports_num($r['alt_nests_count']), reports_num($r['alt_cycle_time_seconds']), reports_part_status($r['part_status']),
        ];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'klient', 'projekt', 'status_projektu', 'faza', 'maszyna', 'typ_maszyny', 'gniazda', 'czas_cyklu_s', 'alt_gniazda', 'alt_czas_cyklu_s', 'status_detalu'], 'rows' => $rows];
}

function reports_build_designations_nests_summary(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $groups = [];
    foreach ($pdo->query(
        'SELECT pt.id AS part_id, ' . REPORTS_PART_COLUMNS . ", p.client, p.name AS project, p.status AS project_status, ph.name AS phase, o.nests_count
         FROM operations o
         JOIN parts pt ON pt.id = o.part_id
         JOIN projects p ON p.id = o.project_id
         JOIN process_phases ph ON ph.id = o.phase_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE o.is_active = 1 AND $pf ORDER BY p.client, p.name, alias, ph.name, o.id"
    ) as $r) {
        $key = (int) $r['part_id'];
        $groups[$key] ??= ['row' => $r, 'nests' => [], 'phases' => []];
        $groups[$key]['nests'][] = (int) $r['nests_count'];
        $groups[$key]['phases'][] = (string) $r['phase'] . ': ' . (int) $r['nests_count'];
    }
    $rows = [];
    foreach ($groups as $g) {
        $r = $g['row'];
        $rows[] = [
            (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'], (string) $r['client'], (string) $r['project'], (string) $r['project_status'],
            count($g['nests']), min($g['nests']), max($g['nests']), implode('; ', $g['phases']),
        ];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'klient', 'projekt', 'status_projektu', 'liczba_operacji', 'min_gniazd', 'maks_gniazd', 'gniazda_wg_faz'], 'rows' => $rows];
}

/** Etykieta detalu: alias (SAP), gdy SAP różni się od aliasu. */
function reports_part_label(array $p): string
{
    $alias = (string) $p['alias'];
    $sap = (string) $p['sap'];
    return $sap !== '' && $sap !== $alias ? $alias . ' (' . $sap . ')' : $alias;
}

/**
 * Dane detali (katalog) oraz członkowie setów aktywnych operacji — wspólne dla raportów o setach.
 *
 * @return array{0: array<int, array>, 1: array<int, int[]>} [detale wg part_id, części setu wg operation_id]
 */
function reports_parts_and_set_members(PDO $pdo, string $pf): array
{
    $parts = [];
    foreach ($pdo->query(
        'SELECT pt.id AS part_id, ' . REPORTS_PART_COLUMNS . ", pt.side, COALESCE(pd.status, 'active') AS part_status
         FROM parts pt
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id"
    ) as $r) {
        $parts[(int) $r['part_id']] = $r;
    }

    $members = [];
    foreach ($pdo->query(
        "SELECT osm.operation_id, osm.part_id
         FROM operation_set_members osm
         JOIN operations o ON o.id = osm.operation_id
         JOIN projects p ON p.id = o.project_id
         WHERE o.is_active = 1 AND o.is_set = 1 AND $pf
         ORDER BY osm.operation_id, osm.part_id"
    ) as $r) {
        $members[(int) $r['operation_id']][] = (int) $r['part_id'];
    }
    return [$parts, $members];
}

/**
 * Operacje aktywne z danymi projektu, fazy i maszyny (zwykłe i sety — set to jeden wiersz tabeli operations).
 *
 * @return iterable<array>
 */
function reports_active_operations(PDO $pdo, string $pf): iterable
{
    return $pdo->query(
        "SELECT o.id AS op_id, o.part_id, o.is_set, o.cycle_time_seconds, o.nests_count,
                p.client, p.name AS project, p.status AS project_status, ph.name AS phase, m.internal_number AS machine
         FROM operations o
         JOIN projects p ON p.id = o.project_id
         JOIN machines m ON m.id = o.machine_id
         JOIN process_phases ph ON ph.id = o.phase_id
         WHERE o.is_active = 1 AND $pf
         ORDER BY p.client, p.name, ph.name, m.internal_number, o.id"
    );
}
/**
 * Detal → operacja (faza + maszyna) z czasem cyklu i gniazdami.
 * Operacja zwykła dotyczy jednego detalu. Set (is_set = 1) to jedna operacja wspólna dla 2+ detali:
 * każdy detal z setu dostaje wiersz, a „w secie z innym detalem” = tak; „detale w secie” wymienia pozostałe.
 */
function reports_build_designations_joint(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    [$parts, $members] = reports_parts_and_set_members($pdo, $pf);

    $rows = [];
    foreach (reports_active_operations($pdo, $pf) as $op) {
        $isSet = (int) $op['is_set'] === 1;
        $ids = $isSet ? ($members[(int) $op['op_id']] ?? []) : [(int) $op['part_id']];
        $shared = count($ids) >= 2;
        foreach ($ids as $partId) {
            $part = $parts[$partId] ?? null;
            if ($part === null) {
                continue;
            }
            $others = [];
            foreach ($ids as $otherId) {
                if ($otherId !== $partId && isset($parts[$otherId])) {
                    $others[] = reports_part_label($parts[$otherId]);
                }
            }
            $rows[] = [
                (string) $part['sap'], (string) $part['alias'], (string) $part['free_text'], (string) $op['client'], (string) $op['project'],
                (string) $op['project_status'], reports_part_status($part['part_status']), (string) $op['phase'], (string) $op['machine'],
                reports_num($op['cycle_time_seconds']), (int) $op['nests_count'],
                $shared ? rl('set') : rl('pojedyncza'),
                $shared ? rl('tak') : rl('nie'),
                implode('; ', $others),
            ];
        }
    }
    return [
        'headers' => ['sap', 'alias', 'opis', 'klient', 'projekt', 'status_projektu', 'status_detalu', 'faza', 'maszyna', 'czas_cyklu_s', 'gniazda', 'typ_operacji', 'w_secie_z_innym_detalem', 'detale_w_secie'],
        'rows' => $rows,
    ];
}

/**
 * Operacje w jednym wierszu: set (2+ detali w jednej operacji) jest scalony — SAP, alias i opis połączone „ + ”.
 * Czas cyklu i gniazda to wartości operacji; set ma jedną operację, więc średnia z detali setu jest zawsze równa tej wartości
 * (liczona jawnie, gdyby wartości kiedyś się różniły). Klient i projekt są wspólne dla całej operacji.
 */
function reports_build_designations_sets_merged(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    [$parts, $members] = reports_parts_and_set_members($pdo, $pf);
    $avg = static function (array $values): int|float|string {
        $values = array_values(array_filter($values, static fn($v): bool => $v !== '' && $v !== null));
        return $values === [] ? '' : reports_num(array_sum(array_map('floatval', $values)) / count($values));
    };
    $join = static function (array $values): string {
        $values = array_map(static fn($v): string => trim((string) $v) === '' ? '—' : trim((string) $v), $values);
        return implode(' + ', $values);
    };

    $rows = [];
    foreach (reports_active_operations($pdo, $pf) as $op) {
        $ids = (int) $op['is_set'] === 1 ? ($members[(int) $op['op_id']] ?? []) : [(int) $op['part_id']];
        $ids = array_values(array_filter($ids, static fn(int $id): bool => isset($parts[$id])));
        if ($ids === []) {
            continue;
        }
        $isSet = count($ids) >= 2;
        $statuses = array_values(array_unique(array_map(static fn(int $id): string => reports_part_status($parts[$id]['part_status']), $ids)));
        $rows[] = [
            $isSet ? $join(array_map(static fn(int $id): string => (string) $parts[$id]['sap'], $ids)) : (string) $parts[$ids[0]]['sap'],
            $isSet ? $join(array_map(static fn(int $id): string => (string) $parts[$id]['alias'], $ids)) : (string) $parts[$ids[0]]['alias'],
            $isSet ? $join(array_map(static fn(int $id): string => (string) $parts[$id]['free_text'], $ids)) : (string) $parts[$ids[0]]['free_text'],
            (string) $op['client'], (string) $op['project'], (string) $op['project_status'],
            implode(' + ', $statuses), (string) $op['phase'], (string) $op['machine'],
            $avg(array_fill(0, count($ids), $op['cycle_time_seconds'])),
            $avg(array_fill(0, count($ids), $op['nests_count'])),
            $isSet ? rl('set') : rl('pojedyncza'),
            count($ids),
        ];
    }
    return [
        'headers' => ['sap', 'alias', 'opis', 'klient', 'projekt', 'status_projektu', 'status_detalu', 'faza', 'maszyna', 'czas_cyklu_s', 'gniazda', 'typ_operacji', 'liczba_detali'],
        'rows' => $rows,
    ];
}
function reports_build_designations_sonar(PDO $pdo, array $f): array
{
    $rows = [];
    $pairs = static function (array $r, string $n, string $s): string {
        $code = trim((string) ($r[$n] ?? ''));
        if ($code === '') {
            return '';
        }
        $share = $r[$s] ?? null;
        return $code . ' / ' . ($share === null || $share === '' ? '?' : rtrim(rtrim(number_format((float) $share, 4, '.', ''), '0'), '.') . '%');
    };
    foreach ($pdo->query(
        "SELECT sap_number, COALESCE(NULLIF(alias, ''), designation) AS alias, free_text, sonar_part_code, sonar_volume_share, sonar_part_code_2, sonar_volume_share_2,
                sonar_part_code_3, sonar_volume_share_3, sonar_part_code_4, sonar_volume_share_4
         FROM part_designations ORDER BY COALESCE(sap_number, alias), id"
    ) as $r) {
        $note = '';
        if (trim((string) $r['sonar_part_code']) === '') {
            $note = rl('brak numeru SONAR');
        } else {
            foreach ([['sonar_part_code', 'sonar_volume_share'], ['sonar_part_code_2', 'sonar_volume_share_2'], ['sonar_part_code_3', 'sonar_volume_share_3'], ['sonar_part_code_4', 'sonar_volume_share_4']] as [$c, $s]) {
                if (trim((string) ($r[$c] ?? '')) !== '' && ($r[$s] === null || $r[$s] === '')) {
                    $note = rl('brak udziału przy numerze SONAR');
                }
            }
        }
        $rows[] = [
            (string) $r['sap_number'], (string) $r['alias'], (string) $r['free_text'],
            $pairs($r, 'sonar_part_code', 'sonar_volume_share'), $pairs($r, 'sonar_part_code_2', 'sonar_volume_share_2'),
            $pairs($r, 'sonar_part_code_3', 'sonar_volume_share_3'), $pairs($r, 'sonar_part_code_4', 'sonar_volume_share_4'), $note,
        ];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'sonar_1_udzial', 'sonar_2_udzial', 'sonar_3_udzial', 'sonar_4_udzial', 'uwaga'], 'rows' => $rows];
}

function reports_build_parts_without_operations(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        'SELECT ' . REPORTS_PART_COLUMNS . ", pt.side, p.client, p.name AS project, p.status AS project_status
         FROM parts pt JOIN projects p ON p.id = pt.project_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf AND NOT EXISTS (SELECT 1 FROM operations o WHERE o.part_id = pt.id AND o.is_active = 1)
         ORDER BY p.client, p.name, alias"
    ) as $r) {
        $rows[] = [(string) $r['sap'], (string) $r['alias'], (string) $r['free_text'], (string) $r['side'], (string) $r['client'], (string) $r['project'], (string) $r['project_status']];
    }
    return ['headers' => ['sap', 'alias', 'opis', 'strona', 'klient', 'projekt', 'status_projektu'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Projekty                                                               */
/* ---------------------------------------------------------------------- */

function reports_build_projects_list(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        "SELECT p.client, p.name, p.status, p.sop, p.eop, p.eop_original,
                (SELECT COUNT(*) FROM parts pt WHERE pt.project_id = p.id) AS parts,
                (SELECT COUNT(*) FROM operations o WHERE o.project_id = p.id AND o.is_active = 1) AS ops,
                (SELECT COUNT(DISTINCT o.machine_id) FROM operations o WHERE o.project_id = p.id AND o.is_active = 1) AS machines,
                (SELECT COUNT(*) FROM project_attachments a WHERE a.project_id = p.id) AS attachments
         FROM projects p WHERE $pf ORDER BY p.client, p.name"
    ) as $r) {
        $rows[] = [
            (string) $r['client'], (string) $r['name'], (string) $r['status'], format_sop_eop($r['sop']), format_sop_eop($r['eop']),
            format_sop_eop($r['eop_original']), (int) $r['parts'], (int) $r['ops'], (int) $r['machines'], (int) $r['attachments'],
        ];
    }
    return ['headers' => ['klient', 'projekt', 'status', 'sop', 'eop', 'eop_pierwotny', 'liczba_detali', 'liczba_operacji', 'liczba_maszyn', 'zalaczniki'], 'rows' => $rows];
}

function reports_build_projects_empty(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        "SELECT p.client, p.name, p.status, p.sop, p.eop,
                (SELECT COUNT(*) FROM parts pt WHERE pt.project_id = p.id) AS parts,
                (SELECT COUNT(*) FROM operations o WHERE o.project_id = p.id AND o.is_active = 1) AS ops
         FROM projects p WHERE $pf ORDER BY p.client, p.name"
    ) as $r) {
        if ((int) $r['parts'] > 0 && (int) $r['ops'] > 0) {
            continue;
        }
        $rows[] = [
            (string) $r['client'], (string) $r['name'], (string) $r['status'], format_sop_eop($r['sop']), format_sop_eop($r['eop']),
            (int) $r['parts'], (int) $r['ops'], (int) $r['parts'] === 0 ? rl('brak detali') : rl('brak operacji'),
        ];
    }
    return ['headers' => ['klient', 'projekt', 'status', 'sop', 'eop', 'liczba_detali', 'liczba_operacji', 'uwaga'], 'rows' => $rows];
}

function reports_build_eop_extensions(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        "SELECT p.client, p.name, p.status, e.eop_before, e.eop_after, e.created_at
         FROM project_eop_extensions e JOIN projects p ON p.id = e.project_id
         WHERE $pf ORDER BY e.created_at DESC, e.id DESC"
    ) as $r) {
        $rows[] = [(string) $r['client'], (string) $r['name'], (string) $r['status'], format_sop_eop($r['eop_before']), format_sop_eop($r['eop_after']), reports_date_text($r['created_at'])];
    }
    return ['headers' => ['klient', 'projekt', 'status', 'eop_przed', 'eop_po', 'data'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Operacje                                                               */
/* ---------------------------------------------------------------------- */

function reports_build_operations_full(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    $operations = $pdo->query(
        'SELECT o.id AS operation_id, ' . REPORTS_PART_COLUMNS . ", pt.side, p.client, p.name AS project, p.status AS project_status, ph.name AS phase,
                m.internal_number AS machine, m.type AS machine_type, o.cycle_time_seconds, o.nests_count, o.oee_override, o.capacity_percent,
                o.volume_value, o.volume_unit, o.opf, o.is_active, COALESCE(pd.status, 'active') AS part_status
         FROM operations o
         JOIN parts pt ON pt.id = o.part_id
         JOIN projects p ON p.id = o.project_id
         JOIN machines m ON m.id = o.machine_id
         JOIN process_phases ph ON ph.id = o.phase_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf ORDER BY p.client, p.name, alias, ph.name, o.id"
    )->fetchAll();
    $toolsByOperation = operation_tools_map($pdo, array_map(static fn(array $r): int => (int) $r['operation_id'], $operations));
    foreach ($operations as $r) {
        $toolsText = implode(', ', array_map(
            static fn(array $tool): string => (string) $tool['label'],
            $toolsByOperation[(int) $r['operation_id']] ?? []
        ));
        $rows[] = [
            (string) $r['client'], (string) $r['project'], (string) $r['project_status'], (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'],
            (string) $r['side'], (string) $r['phase'], (string) $r['machine'], (string) $r['machine_type'], reports_num($r['cycle_time_seconds']),
            (int) $r['nests_count'], reports_num($r['oee_override']), reports_num($r['capacity_percent']), reports_num($r['volume_value']),
            (string) $r['volume_unit'], (int) $r['opf'] === 1 ? rl('tak') : '', (int) $r['is_active'] === 1 ? rl('tak') : rl('nie'), reports_part_status($r['part_status']), $toolsText,
        ];
    }
    return ['headers' => ['klient', 'projekt', 'status_projektu', 'sap', 'alias', 'opis', 'strona', 'faza', 'maszyna', 'typ_maszyny', 'czas_cyklu_s', 'gniazda', 'oee', 'procent_obciazenia', 'wolumen', 'jednostka', 'opf', 'aktywna', 'status_detalu', 'narzedzia'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Narzędzia                                                              */
/* ---------------------------------------------------------------------- */

function reports_build_tools_list(PDO $pdo, array $f): array
{
    $rows = [];
    foreach (tool_rows($pdo) as $tool) {
        $rows[] = [
            (string) ($tool['number_1'] ?? ''), (string) ($tool['number_2'] ?? ''), (string) ($tool['phase_name'] ?? ''), (string) ($tool['description'] ?? ''),
            reports_num($tool['nests_count']), reports_num($tool['references_count']),
            reports_num($tool['width_mm']), reports_num($tool['depth_mm']), reports_num($tool['height_mm']), reports_num($tool['weight_kg']),
            (string) ($tool['notes'] ?? ''), (int) $tool['operations_count'],
        ];
    }
    return [
        'headers' => ['numer_wewnetrzny', 'sap', 'typ_faza_procesu', 'opis', 'liczba_gniazd', 'liczba_referencji', 'szerokosc_mm', 'glebokosc_mm', 'wysokosc_mm', 'waga_kg', 'uwagi', 'liczba_operacji'],
        'rows' => $rows,
    ];
}

function reports_build_tools_operations(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        'SELECT t.number_1 AS tool_number, t.number_2 AS tool_sap, tph.name AS tool_type, ' . REPORTS_PART_COLUMNS . ",
                p.client, p.name AS project, p.status AS project_status, ph.name AS phase,
                m.internal_number AS machine, m.type AS machine_type, o.nests_count, o.is_active
         FROM operation_tools ot
         JOIN tools t ON t.id = ot.tool_id
         LEFT JOIN process_phases tph ON tph.id = t.phase_id
         JOIN operations o ON o.id = ot.operation_id
         JOIN parts pt ON pt.id = o.part_id
         JOIN projects p ON p.id = o.project_id
         JOIN machines m ON m.id = o.machine_id
         JOIN process_phases ph ON ph.id = o.phase_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf
         ORDER BY COALESCE(t.number_1, '') COLLATE NOCASE, COALESCE(t.number_2, '') COLLATE NOCASE, t.id, p.client, p.name, o.id"
    ) as $r) {
        $rows[] = [
            (string) ($r['tool_number'] ?? ''), (string) ($r['tool_sap'] ?? ''), (string) ($r['tool_type'] ?? ''),
            (string) $r['client'], (string) $r['project'], (string) $r['project_status'], (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'],
            (string) $r['phase'], (string) $r['machine'], (string) $r['machine_type'], (int) $r['nests_count'],
            (int) $r['is_active'] === 1 ? rl('tak') : rl('nie'),
        ];
    }
    return [
        'headers' => ['narzedzie_numer_wewnetrzny', 'narzedzie_sap', 'narzedzie_typ', 'klient', 'projekt', 'status_projektu', 'sap', 'alias', 'opis', 'faza', 'maszyna', 'typ_maszyny', 'gniazda', 'aktywna'],
        'rows' => $rows,
    ];
}

function reports_build_operations_alternative(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        'SELECT ' . REPORTS_PART_COLUMNS . ", p.client, p.name AS project, ph.name AS phase, m.internal_number AS machine,
                o.cycle_time_seconds, o.alt_cycle_time_seconds, o.nests_count, o.alt_nests_count, o.oee_override, o.alt_oee_override,
                o.use_alternative_in_calculator, o.alt_comment
         FROM operations o
         JOIN parts pt ON pt.id = o.part_id
         JOIN projects p ON p.id = o.project_id
         JOIN machines m ON m.id = o.machine_id
         JOIN process_phases ph ON ph.id = o.phase_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf AND o.is_active = 1
           AND (o.alt_cycle_time_seconds IS NOT NULL OR o.alt_nests_count IS NOT NULL OR o.alt_oee_override IS NOT NULL)
         ORDER BY p.client, p.name, alias, ph.name"
    ) as $r) {
        $rows[] = [
            (string) $r['client'], (string) $r['project'], (string) $r['sap'], (string) $r['alias'], (string) $r['phase'], (string) $r['machine'],
            reports_num($r['cycle_time_seconds']), reports_num($r['alt_cycle_time_seconds']), reports_num($r['nests_count']), reports_num($r['alt_nests_count']),
            reports_num($r['oee_override']), reports_num($r['alt_oee_override']), (int) $r['use_alternative_in_calculator'] === 1 ? rl('tak') : rl('nie'), (string) $r['alt_comment'],
        ];
    }
    return ['headers' => ['klient', 'projekt', 'sap', 'alias', 'faza', 'maszyna', 'czas_cyklu_s', 'alt_czas_cyklu_s', 'gniazda', 'alt_gniazda', 'oee', 'alt_oee', 'w_kalkulatorze', 'komentarz'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Wolumeny                                                               */
/* ---------------------------------------------------------------------- */

function reports_annual(mixed $value, mixed $unit): float
{
    $v = (float) $value;
    return match ((string) $unit) {
        'monthly' => $v * 12,
        'weekly' => $v * 52,
        default => $v,
    };
}

function reports_year_columns(array $projects, int $maxSpan = 12): array
{
    $from = (int) date('Y');
    $to = $from;
    foreach ($projects as $p) {
        $eop = calc_parse_sop_eop((string) ($p['eop'] ?? ''));
        if ($eop !== null) {
            $to = max($to, (int) $eop['year']);
        }
    }
    $to = min($to, $from + $maxSpan - 1);
    return range($from, $to);
}

function reports_build_volumes_parts(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $ctx = calc_context($pdo);
    $parts = $pdo->query(
        'SELECT pt.id AS part_id, pt.project_id, pt.volume_mode, ' . REPORTS_PART_COLUMNS . ", p.client, p.name AS project, p.status AS project_status, p.sop, p.eop
         FROM parts pt JOIN projects p ON p.id = pt.project_id
         LEFT JOIN part_designations pd ON pd.id = pt.designation_id
         WHERE $pf ORDER BY p.client, p.name, alias, pt.id"
    )->fetchAll();
    $years = reports_year_columns($parts);
    $rows = [];
    foreach ($parts as $r) {
        $eop = calc_parse_sop_eop((string) $r['eop']);
        $sop = calc_parse_sop_eop((string) $r['sop']);
        $line = [
            (string) $r['sap'], (string) $r['alias'], (string) $r['free_text'], (string) $r['client'], (string) $r['project'],
            (string) $r['project_status'], (string) $r['volume_mode'], format_sop_eop($r['eop']),
        ];
        foreach ($years as $y) {
            if (($eop !== null && $y > (int) $eop['year']) || ($sop !== null && $y < (int) $sop['year'])) {
                $line[] = '';
                continue;
            }
            $eff = calc_effective_volume($ctx, (int) $r['project_id'], (int) $r['part_id'], $y, false);
            $line[] = $eff === null ? '' : (int) round(reports_annual($eff['volume_value'], $eff['volume_unit']));
        }
        $rows[] = $line;
    }
    return ['headers' => array_merge(['sap', 'alias', 'opis', 'klient', 'projekt', 'status_projektu', 'tryb_wolumenu', 'eop'], array_map(static fn(int $y): string => (string) $y, $years)), 'rows' => $rows];
}

function reports_build_volumes_projects(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $projects = $pdo->query("SELECT p.id, p.client, p.name, p.status, p.eop FROM projects p WHERE $pf ORDER BY p.client, p.name")->fetchAll();
    $years = reports_year_columns($projects);
    $load = static function (string $table) use ($pdo): array {
        $out = [];
        foreach ($pdo->query("SELECT project_id, year, volume_value, volume_unit FROM {$table}") as $r) {
            $out[(int) $r['project_id']][(int) $r['year']] = reports_annual($r['volume_value'], $r['volume_unit']);
        }
        return $out;
    };
    $prod = $load('project_volumes');
    $contract = $load('project_volumes_contract');
    $rows = [];
    foreach ($projects as $p) {
        foreach ([[rl('produkcyjny'), $prod], [rl('kontraktowy'), $contract]] as [$label, $map]) {
            $byYear = $map[(int) $p['id']] ?? [];
            $line = [(string) $p['client'], (string) $p['name'], (string) $p['status'], $label];
            foreach ($years as $y) {
                $line[] = isset($byYear[$y]) ? (int) round($byYear[$y]) : '';
            }
            $rows[] = $line;
        }
    }
    return ['headers' => array_merge(['klient', 'projekt', 'status_projektu', 'typ_wolumenu'], array_map(static fn(int $y): string => (string) $y, $years)), 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Inne                                                                   */
/* ---------------------------------------------------------------------- */

function reports_build_attachments(PDO $pdo, array $f): array
{
    $pf = reports_project_filter($pdo, $f);
    $rows = [];
    foreach ($pdo->query(
        "SELECT p.client, p.name AS project, p.status, a.description, a.original_filename, a.size_bytes, a.uploaded_at, a.uploaded_by, a.is_shared
         FROM project_attachments a JOIN projects p ON p.id = a.project_id
         WHERE $pf ORDER BY p.client, p.name, a.uploaded_at DESC"
    ) as $r) {
        $rows[] = [
            (string) $r['client'], (string) $r['project'], (string) $r['status'], (string) $r['description'], (string) $r['original_filename'],
            round((float) $r['size_bytes'] / 1024, 1), reports_date_text($r['uploaded_at']), (string) $r['uploaded_by'], (int) $r['is_shared'] === 1 ? rl('tak') : rl('nie'),
        ];
    }
    return ['headers' => ['klient', 'projekt', 'status_projektu', 'opis', 'plik', 'rozmiar_kb', 'data', 'autor', 'udostepniony'], 'rows' => $rows];
}

/* ---------------------------------------------------------------------- */
/* Endpointy                                                              */
/* ---------------------------------------------------------------------- */

function reports_sheet_name(string $title, array &$used): string
{
    $name = preg_replace('/[\[\]\:\*\?\/\\\\]/u', ' ', $title) ?? $title;
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 31) : substr($name, 0, 31);
    $base = $name;
    $i = 2;
    while (isset($used[strtolower($name)])) {
        $suffix = ' ' . $i++;
        $name = (function_exists('mb_substr') ? mb_substr($base, 0, 31 - strlen($suffix)) : substr($base, 0, 31 - strlen($suffix))) . $suffix;
    }
    $used[strtolower($name)] = true;
    return $name;
}

function reports_file_name(string $title): string
{
    return report_ascii_slug($title) ?: report_ascii_slug(rl('raport')) ?: 'report';
}

/** Czytelna nazwa kolumny z katalogu (PL) w języku żądania: przez odpowiadający jej nagłówek pliku. */
function reports_column_label(string $pl): string
{
    if (report_locale() === 'pl') {
        return $pl;
    }
    $direct = rl($pl);
    if ($direct !== $pl) {
        return $direct;
    }
    $slug = report_ascii_slug($pl);
    $translated = rl($slug);
    return $translated !== $slug ? str_replace('_', ' ', $translated) : $pl;
}

function reports_catalog_response(PDO $pdo): array
{
    $groups = reports_group_labels();
    $list = [];
    foreach (reports_catalog() as $id => $def) {
        $list[] = [
            'id' => $id,
            'group' => $def['group'],
            'group_label' => $groups[$def['group']] ?? $def['group'],
            'title' => $def['title'],
            'description' => $def['description'],
            'columns' => array_map('reports_column_label', $def['columns']),
            'uses' => $def['uses'],
        ];
    }
    $projectStatuses = [];
    foreach ($pdo->query('SELECT code, name FROM project_statuses ORDER BY sort_order, id') as $r) {
        $projectStatuses[] = ['code' => (string) $r['code'], 'name' => (string) $r['name']];
    }
    return [
        'reports' => $list,
        'groups' => array_map(static fn(string $k, string $v): array => ['id' => $k, 'label' => $v], array_keys($groups), array_values($groups)),
        'project_statuses' => $projectStatuses,
        'machine_statuses' => ['active', 'inactive', 'RFQ'],
    ];
}

function reports_download_request(PDO $pdo): void
{
    require_permission($pdo, 'admin_settings.view');
    @set_time_limit(300);
    $body = request_json();
    $catalog = reports_catalog();
    $ids = array_values(array_filter(reports_clean_list($body['ids'] ?? []), static fn(string $id): bool => isset($catalog[$id])));
    if ($ids === []) {
        json_response(400, ['error' => 'Zaznacz co najmniej jeden raport.']);
    }
    $filters = [
        'project_statuses' => reports_clean_list($body['project_statuses'] ?? []),
        'machine_statuses' => reports_clean_list($body['machine_statuses'] ?? []),
    ];
    $zipMode = ($body['mode'] ?? '') === 'zip';

    $reports = [];
    try {
        foreach ($ids as $id) {
            $result = ($catalog[$id]['build'])($pdo, $filters);
            $reports[] = [
                'id' => $id,
                'title' => rl($catalog[$id]['title']),
                'headers' => array_map(static fn($h): string => rl((string) $h), $result['headers']),
                'rows' => $result['rows'],
            ];
        }
    } catch (Throwable $e) {
        json_response(500, ['error' => 'Nie udało się przygotować raportu: ' . $e->getMessage()]);
    }

    $filterText = static fn(array $v): string => $v === [] ? rl('wszystkie') : implode(', ', $v);
    $infoRows = [
        [rl('Wygenerowano'), date('Y-m-d H:i:s')],
        [rl('Statusy projektów'), $filterText($filters['project_statuses'])],
        [rl('Statusy maszyn'), $filterText($filters['machine_statuses'])],
        ['', ''],
        [rl('Raport'), rl('Liczba wierszy')],
    ];
    foreach ($reports as $r) {
        $infoRows[] = [$r['title'], count($r['rows'])];
    }

    try {
        if ($zipMode) {
            $tmp = tempnam(sys_get_temp_dir(), 'capr');
            @unlink((string) $tmp);
            $zip = new ZipArchive();
            if ($tmp === false || $zip->open($tmp, ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Nie udało się utworzyć archiwum ZIP.');
            }
            $names = [];
            foreach ($reports as $r) {
                $sheetUsed = [];
                $bytes = data_import_xlsx_build([
                    ['name' => reports_sheet_name($r['title'], $sheetUsed), 'headers' => $r['headers'], 'rows' => $r['rows']],
                ]);
                $file = reports_file_name($r['title']);
                $n = 2;
                $candidate = $file;
                while (isset($names[$candidate])) {
                    $candidate = $file . '_' . $n++;
                }
                $names[$candidate] = true;
                $zip->addFromString($candidate . '.xlsx', $bytes);
            }
            $zip->close();
            $bytes = (string) file_get_contents($tmp);
            @unlink($tmp);
            $contentType = 'application/zip';
            $filename = rl(REPORTS_ZIP_FILENAME);
        } else {
            $infoName = rl('Informacje');
            $used = [strtolower($infoName) => true];
            $sheets = [['name' => $infoName, 'headers' => [rl('pozycja'), rl('wartosc')], 'rows' => $infoRows]];
            foreach ($reports as $r) {
                $sheets[] = ['name' => reports_sheet_name($r['title'], $used), 'headers' => $r['headers'], 'rows' => $r['rows']];
            }
            $bytes = data_import_xlsx_build($sheets);
            $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $filename = rl(REPORTS_WORKBOOK_FILENAME);
        }
    } catch (Throwable $e) {
        json_response(500, ['error' => $e->getMessage()]);
    }

    header_remove('Content-Type');
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

function handle_reports(string $method, string $path, PDO $pdo): bool
{
    if ($method === 'GET' && $path === '/admin/reports') {
        require_permission($pdo, 'admin_settings.view');
        json_response(200, reports_catalog_response($pdo));
    }
    if ($method === 'POST' && $path === '/admin/reports/download') {
        reports_download_request($pdo);
        return true;
    }
    return false;
}
