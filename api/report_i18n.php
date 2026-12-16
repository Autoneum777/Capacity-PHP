<?php
declare(strict_types=1);

/**
 * Język plików i raportów generowanych na serwerze (Excel / ZIP / CSV).
 *
 * Język pochodzi z aplikacji: nagłówek `X-App-Locale` (wysyłany przy każdym żądaniu),
 * pole `locale` w query/POST. Teksty źródłowe są po polsku — `rl()` zwraca tłumaczenie
 * (en / de) z tablicy poniżej albo tekst źródłowy, gdy tłumaczenia brak.
 */

function report_locale(): string
{
    $candidates = [
        $_GET['locale'] ?? '',
        $_POST['locale'] ?? '',
        $_SERVER['HTTP_X_APP_LOCALE'] ?? '',
    ];
    foreach ($candidates as $raw) {
        $v = strtolower(trim((string) $raw));
        if ($v === 'pl' || $v === 'en' || $v === 'de') {
            return $v;
        }
    }
    return 'pl';
}

/**
 * Tłumaczy tekst źródłowy (PL) na język żądania. Placeholdery `{nazwa}` podstawia $params.
 *
 * @param array<string, scalar|null> $params
 */
function rl(string $pl, array $params = [], ?string $locale = null): string
{
    $locale ??= report_locale();
    $text = $pl;
    if ($locale !== 'pl') {
        $entry = report_i18n_map()[$pl] ?? null;
        if ($entry !== null) {
            $text = $locale === 'de' ? $entry[1] : $entry[0];
        }
    }
    if ($params !== []) {
        $replace = [];
        foreach ($params as $k => $v) {
            $replace['{' . $k . '}'] = (string) $v;
        }
        $text = strtr($text, $replace);
    }
    return $text;
}

/** Nazwa pliku bez znaków diakrytycznych (PL/DE) — do nazw plików w ZIP. */
function report_ascii_slug(string $text): string
{
    $ascii = strtr($text, [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
    ]);
    $ascii = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $ascii) ?? $ascii);
    return trim($ascii, '_');
}

/** @return array<string, array{0:string,1:string}> tekst PL => [EN, DE] */
function report_i18n_map(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [
        /* --- wspólne --- */
        'pozycja' => ['item', 'position'],
        'wartosc' => ['value', 'wert'],
        'tak' => ['yes', 'ja'],
        'nie' => ['no', 'nein'],
        'wszystkie' => ['all', 'alle'],
        'aktywny' => ['active', 'aktiv'],
        'nieaktywny' => ['inactive', 'inaktiv'],
        'Informacje' => ['Information', 'Informationen'],
        'Podsumowanie' => ['Summary', 'Zusammenfassung'],
        'RAZEM' => ['TOTAL', 'GESAMT'],

        /* --- Raporty (Administracja → Raporty): nazwy plików --- */
        'capacity_raporty.xlsx' => ['capacity_reports.xlsx', 'capacity_berichte.xlsx'],
        'capacity_raporty.zip' => ['capacity_reports.zip', 'capacity_berichte.zip'],
        'raport' => ['report', 'bericht'],
        'Wygenerowano' => ['Generated', 'Erstellt'],
        'Statusy projektów' => ['Project statuses', 'Projektstatus'],
        'Statusy maszyn' => ['Machine statuses', 'Maschinenstatus'],
        'Raport' => ['Report', 'Bericht'],
        'Liczba wierszy' => ['Row count', 'Anzahl Zeilen'],

        /* --- Raporty: tytuły (nazwy arkuszy / plików) --- */
        'Lista maszyn ze statusami' => ['Machine list with statuses', 'Maschinenliste mit Status'],
        'Maszyny: typ × status (zestawienie)' => ['Machines: type x status (summary)', 'Maschinen: Typ x Status (Übersicht)'],
        'Maszyny bez operacji (wolne)' => ['Machines without operations (free)', 'Maschinen ohne Operationen (frei)'],
        'Maszyny i projekty, które na nich pracują' => ['Machines and the projects running on them', 'Maschinen und die darauf laufenden Projekte'],
        'Maszyny alternatywne' => ['Alternative machines', 'Alternative Maschinen'],
        'Lista detali i projektów, do których należą' => ['Designations and the projects they belong to', 'Bezeichnungen und zugehörige Projekte'],
        'Detale: liczba i lista projektów' => ['Designations: number and list of projects', 'Bezeichnungen: Anzahl und Liste der Projekte'],
        'Detale niepodpięte do żadnego projektu' => ['Designations not linked to any project', 'Bezeichnungen ohne Projektzuordnung'],
        'Detale: projekt, operacja i liczba gniazd' => ['Designations: project, operation and number of nests', 'Bezeichnungen: Projekt, Operation und Nestanzahl'],
        'Detal w projekcie: gniazda wg faz (zwięźle)' => ['Designation in project: nests by phase (compact)', 'Bezeichnung im Projekt: Nester je Phase (kompakt)'],
        'Detale: numery SONAR i udziały' => ['Designations: SONAR numbers and shares', 'Bezeichnungen: SONAR-Nummern und Anteile'],
        'Detale w projektach bez operacji' => ['Designations in projects without operations', 'Bezeichnungen in Projekten ohne Operationen'],
        'Lista projektów' => ['Project list', 'Projektliste'],
        'Projekty bez detali lub bez operacji' => ['Projects without designations or operations', 'Projekte ohne Bezeichnungen oder Operationen'],
        'Historia przedłużeń EOP' => ['EOP extension history', 'Verlauf der EOP-Verlängerungen'],
        'Pełna lista operacji' => ['Full operation list', 'Vollständige Operationsliste'],
        'Operacje z parametrami alternatywnymi' => ['Operations with alternative parameters', 'Operationen mit alternativen Parametern'],
        'Wolumeny produkcyjne detali (rok bieżący i następne)' => ['Designation production volumes (current year onwards)', 'Produktionsvolumen der Bezeichnungen (laufendes Jahr ff.)'],
        'Wolumeny projektów (produkcyjne i kontraktowe)' => ['Project volumes (production and contract)', 'Projektvolumen (Produktion und Vertrag)'],
        'Załączniki projektów' => ['Project attachments', 'Projektanhänge'],

        /* --- Raporty: nagłówki kolumn --- */
        'numer_wewnetrzny' => ['internal_number', 'interne_nummer'],
        'typ' => ['type', 'typ'],
        'lokalizacja' => ['location', 'standort'],
        'wykorzystanie' => ['utilization', 'auslastung'],
        'wymiary_mm (szer × gł × wys)' => ['dimensions_mm (w × d × h)', 'abmessungen_mm (b × t × h)'],
        'liczba_operacji' => ['operations_count', 'anzahl_operationen'],
        'liczba_projektow' => ['projects_count', 'anzahl_projekte'],
        'razem' => ['total', 'gesamt'],
        'maszyna' => ['machine', 'maschine'],
        'status_maszyny' => ['machine_status', 'maschinenstatus'],
        'klient' => ['customer', 'kunde'],
        'projekt' => ['project', 'projekt'],
        'status_projektu' => ['project_status', 'projektstatus'],
        'liczba_detali' => ['designations_count', 'anzahl_bezeichnungen'],
        'fazy' => ['phases', 'phasen'],
        'alternatywa' => ['alternative', 'alternative'],
        'typ_alternatywy' => ['alternative_type', 'alternativtyp'],
        'status_alternatywy' => ['alternative_status', 'alternativstatus'],
        'opis' => ['description', 'beschreibung'],
        'strona' => ['side', 'seite'],
        'tryb_wolumenu' => ['volume_mode', 'volumenmodus'],
        'status_detalu' => ['designation_status', 'bezeichnungsstatus'],
        'projekty' => ['projects', 'projekte'],
        'numer_sonar' => ['sonar_number', 'sonar_nummer'],
        'faza' => ['phase', 'phase'],
        'typ_maszyny' => ['machine_type', 'maschinentyp'],
        'gniazda' => ['nests', 'nester'],
        'czas_cyklu_s' => ['cycle_time_s', 'zykluszeit_s'],
        'alt_gniazda' => ['alt_nests', 'alt_nester'],
        'alt_czas_cyklu_s' => ['alt_cycle_time_s', 'alt_zykluszeit_s'],
        'min_gniazd' => ['min_nests', 'min_nester'],
        'maks_gniazd' => ['max_nests', 'max_nester'],
        'gniazda_wg_faz' => ['nests_by_phase', 'nester_je_phase'],
        'sonar_1_udzial' => ['sonar_1_share', 'sonar_1_anteil'],
        'sonar_2_udzial' => ['sonar_2_share', 'sonar_2_anteil'],
        'sonar_3_udzial' => ['sonar_3_share', 'sonar_3_anteil'],
        'sonar_4_udzial' => ['sonar_4_share', 'sonar_4_anteil'],
        'uwaga' => ['note', 'hinweis'],
        'brak numeru SONAR' => ['missing SONAR number', 'SONAR-Nummer fehlt'],
        'brak udziału przy numerze SONAR' => ['missing share for SONAR number', 'Anteil bei SONAR-Nummer fehlt'],
        'eop_pierwotny' => ['original_eop', 'urspruengliches_eop'],
        'liczba_maszyn' => ['machines_count', 'anzahl_maschinen'],
        'zalaczniki' => ['attachments', 'anhaenge'],
        'brak detali' => ['no designations', 'keine Bezeichnungen'],
        'brak operacji' => ['no operations', 'keine Operationen'],
        'eop_przed' => ['eop_before', 'eop_vorher'],
        'eop_po' => ['eop_after', 'eop_nachher'],
        'data' => ['date', 'datum'],
        'procent_obciazenia' => ['load_percent', 'auslastung_prozent'],
        'wolumen' => ['volume', 'volumen'],
        'jednostka' => ['unit', 'einheit'],
        'aktywna' => ['active', 'aktiv'],
        'w_kalkulatorze' => ['in_calculator', 'im_kalkulator'],
        'komentarz' => ['comment', 'kommentar'],
        'produkcyjny' => ['production', 'produktion'],
        'kontraktowy' => ['contract', 'vertrag'],
        'typ_wolumenu' => ['volume_type', 'volumentyp'],
        'plik' => ['file', 'datei'],
        'rozmiar_kb' => ['size_kb', 'groesse_kb'],
        'autor' => ['author', 'autor'],
        'udostepniony' => ['shared', 'freigegeben'],

        /* --- Raporty: narzędzia --- */
        'Lista narzędzi' => ['Tool list', 'Werkzeugliste'],
        'Narzędzia i operacje, do których są przypisane' => ['Tools and the operations they are assigned to', 'Werkzeuge und die Operationen, denen sie zugeordnet sind'],
        'narzedzia' => ['tools', 'werkzeuge'],
        'typ_faza_procesu' => ['type_process_phase', 'typ_prozessphase'],
        'liczba_gniazd' => ['nests_total', 'anzahl_nester_gesamt'],
        'liczba_referencji' => ['references_count', 'anzahl_referenzen'],
        'szerokosc_mm' => ['width_mm', 'breite_mm'],
        'glebokosc_mm' => ['depth_mm', 'tiefe_mm'],
        'wysokosc_mm' => ['height_mm', 'hoehe_mm'],
        'waga_kg' => ['weight_kg', 'gewicht_kg'],
        'uwagi' => ['notes', 'bemerkungen'],
        'narzedzie_numer_wewnetrzny' => ['tool_internal_number', 'werkzeug_interne_nummer'],
        'narzedzie_sap' => ['tool_sap', 'werkzeug_sap'],
        'narzedzie_typ' => ['tool_type', 'werkzeug_typ'],

        /* --- Raport: operacje, czas cyklu, gniazda i produkcja wspólna --- */
        'Detale: operacje, czas cyklu, gniazda i sety' => [
            'Designations: operations, cycle time, nests and sets',
            'Bezeichnungen: Operationen, Zykluszeit, Nester und Sets',
        ],
        'Detale: operacje w jednym wierszu (sety scalone)' => [
            'Designations: operations in one row (sets merged)',
            'Bezeichnungen: Operationen in einer Zeile (Sets zusammengeführt)',
        ],
        'typ operacji' => ['operation type', 'Operationstyp'],
        'w secie z innym detalem' => ['in a set with another designation', 'im Set mit einer anderen Bezeichnung'],
        'detale w secie' => ['designations in the set', 'Bezeichnungen im Set'],
        'set' => ['set', 'Set'],
        'pojedyncza' => ['single', 'einzeln'],
        'typ_operacji' => ['operation_type', 'operationstyp'],
        'w_secie_z_innym_detalem' => ['in_set_with_other_designation', 'im_set_mit_anderer_bezeichnung'],
        'detale_w_secie' => ['designations_in_set', 'bezeichnungen_im_set'],

        /* --- Raporty: czytelne nazwy kolumn bez odpowiednika w nagłówku pliku --- */
        'wymiary' => ['dimensions', 'abmessungen'],
        '% obciążenia' => ['load %', 'auslastung %'],
        '… kolumna na każdy rok' => ['… one column per year', '… eine Spalte pro Jahr'],

        /* --- SONAR: raport różnic wolumenów --- */
        'sonar_raport_roznic.xlsx' => ['sonar_volume_differences_report.xlsx', 'sonar_mengenunterschiede_bericht.xlsx'],
        'sonar_raport_niedopasowan.xlsx' => ['sonar_mismatch_report.xlsx', 'sonar_abweichungsbericht.xlsx'],
        'referencje_w_wielu_projektach.xlsx' => ['designations_in_multiple_projects.xlsx', 'bezeichnungen_in_mehreren_projekten.xlsx'],
        'Roznice' => ['Differences', 'Unterschiede'],
        'EOP przed' => ['EOP before', 'EOP vorher'],
        'EOP po' => ['EOP after', 'EOP nachher'],
        'wolumen {year} przed' => ['volume {year} before', 'volumen {year} vorher'],
        'wolumen {year} po' => ['volume {year} after', 'volumen {year} nachher'],
        'zmiana' => ['change', 'aenderung'],
        'Przedłużono EOP' => ['EOP extended', 'EOP verlängert'],
        'Wolumen skasowany (zera)' => ['Volume cleared (zeros)', 'Volumen gelöscht (Nullen)'],
        'Zmiana wolumenu' => ['Volume change', 'Volumenänderung'],
        'Bez zmian' => ['No change', 'Keine Änderung'],
        'Rok bieżący (od tego roku wolumeny są nadpisywane; lata wcześniejsze bez zmian)' => [
            'Current year (volumes are overwritten from this year; earlier years unchanged)',
            'Laufendes Jahr (ab diesem Jahr werden Volumen überschrieben; frühere Jahre unverändert)',
        ],
        'Wybrane statusy z pliku' => ['Selected statuses from file', 'Gewählte Status aus der Datei'],
        'Części (detal w projekcie) nadpisane' => ['Parts (designation in project) overwritten', 'Teile (Bezeichnung im Projekt) überschrieben'],
        'Części ze zmianą wolumenu' => ['Parts with a volume change', 'Teile mit Volumenänderung'],
        'Części z wyzerowanym (skasowanym) wolumenem' => ['Parts with zeroed (cleared) volume', 'Teile mit genulltem (gelöschtem) Volumen'],
        'Projekty z przedłużonym EOP' => ['Projects with extended EOP', 'Projekte mit verlängertem EOP'],
        'Lata z pliku przed SOP projektu (pominięte)' => ['File years before project SOP (skipped)', 'Jahre aus der Datei vor dem Projekt-SOP (übersprungen)'],
        'Wiersze w arkuszu {sheet} ze zmianą' => ['Rows with a change in sheet {sheet}', 'Zeilen mit Änderung im Blatt {sheet}'],
        'Przedłużono EOP: {project}' => ['EOP extended: {project}', 'EOP verlängert: {project}'],

        /* --- SONAR: raport niedopasowań --- */
        'Baza_bez_odpowiednika' => ['Database_unmatched', 'Datenbank_ohne_Entsprechung'],
        'Plik_bez_odpowiednika' => ['File_unmatched', 'Datei_ohne_Entsprechung'],
        'brak numeru SONAR w bazie' => ['no SONAR number in the database', 'keine SONAR-Nummer in der Datenbank'],
        'numer SONAR nie występuje w pliku' => ['SONAR number is not in the file', 'SONAR-Nummer kommt in der Datei nicht vor'],
        'numer SONAR jest w pliku tylko w wykluczonych statusach' => ['SONAR number is in the file only in excluded statuses', 'SONAR-Nummer steht in der Datei nur in ausgeschlossenen Status'],
        'brak udziału wolumenu SONAR' => ['no SONAR volume share', 'kein SONAR-Volumenanteil'],
        'część numerów SONAR nie występuje w pliku' => ['some SONAR numbers are not in the file', 'ein Teil der SONAR-Nummern kommt in der Datei nicht vor'],
        'Arkusz pliku' => ['File sheet', 'Dateiblatt'],
        'Wiersz nagłówka' => ['Header row', 'Kopfzeile'],
        'Wiersze danych w pliku' => ['Data rows in file', 'Datenzeilen in der Datei'],
        'Wiersze uwzględnione (po filtrze statusów)' => ['Rows included (after status filter)', 'Berücksichtigte Zeilen (nach Statusfilter)'],
        'Wybrane statusy' => ['Selected statuses', 'Gewählte Status'],
        'Numery SONAR w pliku' => ['SONAR numbers in file', 'SONAR-Nummern in der Datei'],
        'Referencje w bazie (lista detali)' => ['Designations in database (parts list)', 'Bezeichnungen in der Datenbank (Teileliste)'],
        'Referencje w bazie bez numeru SONAR' => ['Designations in database without SONAR number', 'Bezeichnungen in der Datenbank ohne SONAR-Nummer'],
        'Referencje z bazy bez odpowiednika w pliku (arkusz {sheet})' => [
            'Database designations with no match in the file (sheet {sheet})',
            'Bezeichnungen aus der Datenbank ohne Entsprechung in der Datei (Blatt {sheet})',
        ],
        'Numery z pliku bez odpowiednika w bazie (arkusz {sheet})' => [
            'File numbers with no match in the database (sheet {sheet})',
            'Nummern aus der Datei ohne Entsprechung in der Datenbank (Blatt {sheet})',
        ],
        'numer_sap' => ['sap_number', 'sap_nummer'],
        'numery_sonar_i_udzial' => ['sonar_numbers_and_share', 'sonar_nummern_und_anteil'],
        'powod' => ['reason', 'grund'],
        'brakujace_numery_w_pliku' => ['numbers_missing_in_file', 'fehlende_nummern_in_datei'],
        'sap_z_pliku' => ['sap_from_file', 'sap_aus_datei'],
        'liczba_wierszy' => ['row_count', 'anzahl_zeilen'],
        'lata' => ['years', 'jahre'],
        'wolumen_suma_wierszy' => ['volume_sum_of_rows', 'volumen_summe_zeilen'],
        'statusy' => ['statuses', 'status'],

        /* --- SONAR: referencje w wielu projektach --- */
        'Referencje' => ['Designations', 'Bezeichnungen'],
        'Szczegoly' => ['Details', 'Details'],
        'id_detalu' => ['designation_id', 'bezeichnung_id'],

        /* --- SONAR: raport różnic obciążenia maszyn --- */
        'Ogol' => ['Overview', 'Uebersicht'],
        'Maszyny_lata' => ['Machines_years', 'Maschinen_Jahre'],
        'Detale_TOP_maszyn' => ['Designations_TOP_machines', 'Bezeichnungen_TOP_Maschinen'],
        'Data i godzina importu' => ['Import date and time', 'Datum und Uhrzeit des Imports'],
        'Stan „przed”: scenariusz' => ['State "before": scenario', 'Zustand „vorher“: Szenario'],
        'Stan „po”' => ['State "after"', 'Zustand „nachher“'],
        'Wersja produkcyjna po imporcie SONAR' => ['Production version after the SONAR import', 'Produktionsversion nach dem SONAR-Import'],
        'Zakres lat' => ['Year range', 'Jahresbereich'],
        'Miara' => ['Measure', 'Messgröße'],
        'Obciążenie maszyny w %, średnia roczna; zmiana w punktach procentowych (pp)' => [
            'Machine load in %, annual average; change in percentage points (pp)',
            'Maschinenauslastung in %, Jahresdurchschnitt; Änderung in Prozentpunkten (pp)',
        ],
        'Maszyn porównanych (aktywnych)' => ['Machines compared (active)', 'Verglichene Maschinen (aktiv)'],
        'Maszyn ze zmianą obciążenia' => ['Machines with a load change', 'Maschinen mit Auslastungsänderung'],
        'Maszyn ze wzrostem obciążenia w którymś roku' => ['Machines with a load increase in some year', 'Maschinen mit Auslastungsanstieg in einem Jahr'],
        'Maszyn ze spadkiem obciążenia w którymś roku' => ['Machines with a load decrease in some year', 'Maschinen mit Auslastungsrückgang in einem Jahr'],
        'Maszyn bez zmian' => ['Machines without change', 'Maschinen ohne Änderung'],
        'TOP spadki #{n}' => ['TOP decreases #{n}', 'TOP Rückgänge #{n}'],
        'TOP wzrosty #{n}' => ['TOP increases #{n}', 'TOP Anstiege #{n}'],
        'sekcja' => ['section', 'abschnitt'],
        'typ / wartość' => ['type / value', 'typ / wert'],
        'rok' => ['year', 'jahr'],
        'przed %' => ['before %', 'vorher %'],
        'po %' => ['after %', 'nachher %'],
        'zmiana pp' => ['change pp', 'aenderung pp'],
        '{year} przed %' => ['{year} before %', '{year} vorher %'],
        '{year} po %' => ['{year} after %', '{year} nachher %'],
        '{year} zmiana pp' => ['{year} change pp', '{year} aenderung pp'],
        'największy wzrost pp' => ['largest increase pp', 'groesster anstieg pp'],
        'rok wzrostu' => ['year of increase', 'jahr des anstiegs'],
        'największy spadek pp' => ['largest decrease pp', 'groesster rueckgang pp'],
        'rok spadku' => ['year of decrease', 'jahr des rueckgangs'],
        'detal' => ['designation', 'bezeichnung'],
        'udział przed %' => ['share before %', 'anteil vorher %'],
        'udział po %' => ['share after %', 'anteil nachher %'],

        /* --- SONAR: etykiety, opisy i nazwy plików raportów zapisywanych przy imporcie --- */
        'Różnice wolumenów (przed / po)' => ['Volume differences (before / after)', 'Mengenunterschiede (vorher / nachher)'],
        'Niedopasowania baza ↔ plik SONAR' => ['Mismatches database ↔ SONAR file', 'Abweichungen Datenbank ↔ SONAR-Datei'],
        'Detale w wielu projektach' => ['Designations in multiple projects', 'Bezeichnungen in mehreren Projekten'],
        'Różnice obciążenia maszyn (przed / po)' => ['Machine load differences (before / after)', 'Auslastungsunterschiede der Maschinen (vorher / nachher)'],
        'sonar_roznice' => ['sonar_volume_differences', 'sonar_mengenunterschiede'],
        'sonar_niedopasowania' => ['sonar_mismatches', 'sonar_abweichungen'],
        'sonar_detale_w_wielu_projektach' => ['sonar_designations_in_multiple_projects', 'sonar_bezeichnungen_in_mehreren_projekten'],
        'sonar_roznice_obciazenia' => ['sonar_load_differences', 'sonar_auslastungsunterschiede'],
        'Wolumeny każdego roku przed i po imporcie, EOP przed i po.' => [
            'Volumes of each year before and after the import, EOP before and after.',
            'Volumen jedes Jahres vor und nach dem Import, EOP vorher und nachher.',
        ],
        'Detale z bazy bez odpowiednika w pliku i numery z pliku bez odpowiednika w bazie.' => [
            'Database designations without a match in the file and file numbers without a match in the database.',
            'Bezeichnungen aus der Datenbank ohne Entsprechung in der Datei und Nummern aus der Datei ohne Entsprechung in der Datenbank.',
        ],
        'Referencje występujące w wielu projektach (stan sprzed importu).' => [
            'Designations that appear in several projects (state before the import).',
            'Bezeichnungen, die in mehreren Projekten vorkommen (Zustand vor dem Import).',
        ],
        'Maszyny z największymi różnicami obciążenia po imporcie (wzrosty i spadki). Stan przed: scenariusz {name}.' => [
            'Machines with the largest load differences after the import (increases and decreases). State before: scenario {name}.',
            'Maschinen mit den größten Auslastungsunterschieden nach dem Import (Anstiege und Rückgänge). Zustand vorher: Szenario {name}.',
        ],
        'Automatyczny zrzut wersji produkcyjnej sprzed importu wolumenów SONAR ({when}, {author}). Służy do porównania wolumenów i obciążenia przed / po imporcie.' => [
            'Automatic snapshot of the production version before the SONAR volumes import ({when}, {author}). Used to compare volumes and load before / after the import.',
            'Automatischer Snapshot der Produktionsversion vor dem SONAR-Mengenimport ({when}, {author}). Dient dem Vergleich von Mengen und Auslastung vor / nach dem Import.',
        ],

        /* --- Call offs: raport niedopasowanych referencji SAP (CSV) --- */
        'sap_ref;liczba_wierszy;suma_ilosci' => ['sap_ref;row_count;total_quantity', 'sap_ref;anzahl_zeilen;gesamtmenge'],
        'unmatched.csv' => ['unmatched.csv', 'nicht_zugeordnet.csv'],
    ];
    return $map;
}
