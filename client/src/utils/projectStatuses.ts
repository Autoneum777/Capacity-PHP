import { useCallback, useEffect, useMemo, useState } from 'react';
import { api, type ProjectStatusRow } from '../api/client';
import { useI18n } from '../context/I18nContext';

/** Domyślne kolory segmentu statusu na wykresach słupkowych (jak dotychczasowe RFQ). */
export const DEFAULT_CHART_COLOR_PROD = '#B8C400';
export const DEFAULT_CHART_COLOR_CONTRACT = '#F59B47';

/** Statusy wbudowane — używane, gdy słownik z serwera jeszcze się nie załadował. */
const FALLBACK_STATUSES: ProjectStatusRow[] = [
  { id: -1, code: 'active', name: 'Aktywny', sort_order: 1, is_system: 1, default_in_calculator: 0, badge_label: '', badge_color: '#A4C400', badge_position: 'top-right', chart_color_prod: DEFAULT_CHART_COLOR_PROD, chart_color_contract: DEFAULT_CHART_COLOR_CONTRACT },
  { id: -2, code: 'inactive', name: 'Nieaktywny', sort_order: 2, is_system: 1, default_in_calculator: 0, badge_label: '', badge_color: '#A4C400', badge_position: 'top-right', chart_color_prod: DEFAULT_CHART_COLOR_PROD, chart_color_contract: DEFAULT_CHART_COLOR_CONTRACT },
  { id: -3, code: 'RFQ', name: 'RFQ', sort_order: 3, is_system: 1, default_in_calculator: 1, badge_label: 'RFQ', badge_color: '#A4C400', badge_position: 'top-right', chart_color_prod: DEFAULT_CHART_COLOR_PROD, chart_color_contract: DEFAULT_CHART_COLOR_CONTRACT },
];

let cache: ProjectStatusRow[] | null = null;
let inflight: Promise<void> | null = null;
const listeners = new Set<() => void>();

function notify() {
  listeners.forEach((fn) => fn());
}

function fetchStatuses(): Promise<void> {
  if (inflight) return inflight;
  inflight = api.projects
    .statuses()
    .then((rows) => {
      if (Array.isArray(rows) && rows.length > 0) {
        cache = rows;
        notify();
      }
    })
    .catch(() => {})
    .finally(() => {
      inflight = null;
    });
  return inflight;
}

/** Wymusza ponowne pobranie statusów (po zmianach w administracji). */
export function reloadProjectStatuses(): Promise<void> {
  cache = null;
  return fetchStatuses();
}

export function projectStatusColor(code: string | null | undefined): string {
  if (code === 'active') return 'var(--cap-green)';
  if (code === 'RFQ') return '#ff9800';
  if (code === 'inactive') return '#9e9e9e';
  return '#5c6bc0';
}

export function useProjectStatuses() {
  const { t } = useI18n();
  const [rows, setRows] = useState<ProjectStatusRow[]>(cache ?? FALLBACK_STATUSES);

  useEffect(() => {
    const sync = () => setRows(cache ?? FALLBACK_STATUSES);
    listeners.add(sync);
    if (cache) sync();
    else void fetchStatuses();
    return () => {
      listeners.delete(sync);
    };
  }, []);

  const label = useCallback(
    (code: string | null | undefined): string => {
      const key = String(code ?? '');
      if (key === 'active') return t('common.active');
      if (key === 'inactive') return t('common.inactive');
      if (key === 'RFQ') return t('common.rfq');
      const row = rows.find((r) => r.code.toLowerCase() === key.toLowerCase());
      return row?.name ?? key;
    },
    [rows, t]
  );

  return useMemo(
    () => ({
      statuses: rows,
      label,
      color: projectStatusColor,
      options: rows.map((r) => ({ value: r.code, label: label(r.code) })),
    }),
    [rows, label]
  );
}
