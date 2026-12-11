import type { Locale } from '../i18n/types';

/** Podstawy nazw plików raportów generowanych w przeglądarce — w języku aplikacji. */
const BASES = {
  calculatorView: { pl: 'kalkulator_widok', en: 'calculator_view', de: 'kalkulator_ansicht' },
  calculatorReport: { pl: 'raport_kalkulator', en: 'report_calculator', de: 'bericht_kalkulator' },
  callOffsReport: { pl: 'raport_calloffs', en: 'report_calloffs', de: 'bericht_calloffs' },
  scenarioMoveReport: { pl: 'raport_ruchow_scenariusz', en: 'scenario_moves_report', de: 'bericht_szenario_verschiebungen' },
  dataVisualization: { pl: 'capacity-wizualizacja', en: 'capacity-visualization', de: 'capacity-visualisierung' },
} as const;

export type ReportFileKind = keyof typeof BASES;

export function reportFileBase(locale: Locale, kind: ReportFileKind): string {
  return BASES[kind][locale] ?? BASES[kind].pl;
}
