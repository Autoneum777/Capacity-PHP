import { useEffect, useMemo, useState } from 'react';
import { api, type ToolOperationEntry, type ToolRow } from '../api/client';
import SearchableSelect from './SearchableSelect';
import { useI18n } from '../context/I18nContext';
import {
  EMPTY_DIM_FILTER,
  dimFilterActive,
  type DimFiltersState,
} from '../utils/machineDimensionFilters';

type Mode = '' | 'tool' | 'operation';

type Dims = { width_mm: number | null; depth_mm: number | null; height_mm: number | null };

type Props = {
  value: DimFiltersState;
  onChange: (next: DimFiltersState) => void;
};

function toolText(tool: { id: number; number_1: string | null; number_2: string | null }): string {
  const parts = [tool.number_1, tool.number_2].filter((p): p is string => !!p && p.trim() !== '');
  return parts.length > 0 ? parts.join(' / ') : `#${tool.id}`;
}

function hasAnyDim(d: Dims): boolean {
  return [d.width_mm, d.depth_mm, d.height_mm].some((v) => v != null && Number(v) > 0);
}

function dimsText(d: Dims): string {
  const f = (v: number | null) => (v != null && Number(v) > 0 ? String(Number(v)) : '—');
  return `${f(d.width_mm)} × ${f(d.depth_mm)} × ${f(d.height_mm)} mm`;
}

/**
 * Filtr „pod wymiar narzędzia” (kalkulator, filtry zaawansowane).
 * Po wyborze narzędzia (albo operacji z przypisanym narzędziem) wypełnia filtry szerokości, głębokości
 * i wysokości maszyny warunkiem „≥ wymiar narzędzia”. Wymiary bez wartości w narzędziu nie są filtrowane.
 */
export default function ToolDimensionFilter({ value, onChange }: Props) {
  const { t } = useI18n();
  const [mode, setMode] = useState<Mode>('');
  const [selected, setSelected] = useState('');
  const [tools, setTools] = useState<ToolRow[] | null>(null);
  const [entries, setEntries] = useState<ToolOperationEntry[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [noDimsNotice, setNoDimsNotice] = useState(false);

  useEffect(() => {
    if (mode === 'tool' && tools === null) {
      api.tools
        .list()
        .then((rows) => setTools(Array.isArray(rows) ? rows : []))
        .catch(() => setLoadFailed(true));
    }
    if (mode === 'operation' && entries === null) {
      api.tools
        .operations()
        .then((rows) => setEntries(Array.isArray(rows) ? rows : []))
        .catch(() => setLoadFailed(true));
    }
  }, [mode, tools, entries]);

  const dimFiltersActive =
    dimFilterActive(value.width) || dimFilterActive(value.depth) || dimFilterActive(value.height);

  // „Wyczyść filtry” / ręczne wyzerowanie wymiarów kasuje też wybór narzędzia.
  useEffect(() => {
    if (!dimFiltersActive && selected !== '' && !noDimsNotice) setSelected('');
  }, [dimFiltersActive, selected, noDimsNotice]);

  const clearDims = () =>
    onChange({
      ...value,
      width: { ...EMPTY_DIM_FILTER },
      depth: { ...EMPTY_DIM_FILTER },
      height: { ...EMPTY_DIM_FILTER },
    });

  const applyDims = (d: Dims) => {
    const row = (v: number | null) =>
      v != null && Number(v) > 0 ? { op: 'gte' as const, value: String(Number(v)) } : { ...EMPTY_DIM_FILTER };
    onChange({ ...value, width: row(d.width_mm), depth: row(d.depth_mm), height: row(d.height_mm) });
  };

  const pick = (key: string, dims: Dims | null) => {
    setSelected(key);
    if (!dims) {
      setNoDimsNotice(false);
      clearDims();
      return;
    }
    if (!hasAnyDim(dims)) {
      setNoDimsNotice(true);
      clearDims();
      return;
    }
    setNoDimsNotice(false);
    applyDims(dims);
  };

  const changeMode = (next: Mode) => {
    setMode(next);
    setSelected('');
    setNoDimsNotice(false);
    setLoadFailed(false);
    if (next === '' || dimFiltersActive) clearDims();
  };

  const toolOptions = useMemo(
    () =>
      (tools ?? []).map((tool) => ({
        key: String(tool.id),
        label: `${toolText(tool)}${tool.phase_name ? ` · ${tool.phase_name}` : ''} — ${dimsText(tool)}`,
        search: [tool.number_1, tool.number_2, tool.phase_name, tool.description].filter(Boolean).join(' '),
        dims: tool as Dims,
      })),
    [tools]
  );

  const operationOptions = useMemo(
    () =>
      (entries ?? []).map((e) => ({
        key: `${e.operation_id}:${e.tool_id}`,
        label: `${e.client} · ${e.project} · ${e.part_label}${e.sap ? ` (${e.sap})` : ''} · ${e.phase_name} · ${e.machine} → ${e.tool_label} — ${dimsText(e)}`,
        search: [e.client, e.project, e.part_label, e.sap, e.phase_name, e.machine, e.tool_label].filter(Boolean).join(' '),
        dims: e as Dims,
      })),
    [entries]
  );

  const options = mode === 'tool' ? toolOptions : operationOptions;
  const loading = mode === 'tool' ? tools === null : mode === 'operation' ? entries === null : false;
  const selectedOption = options.find((o) => o.key === selected);

  return (
    <div className="calculator-tool-dim-filter" style={{ gridColumn: '1 / -1', display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center' }}>
      <span className="calculator-dim-filter-label" style={{ fontWeight: 600 }}>{t('calculator.toolFilter.label')}</span>
      <select value={mode} onChange={(e) => changeMode(e.target.value as Mode)}>
        <option value="">{t('calculator.toolFilter.modeNone')}</option>
        <option value="tool">{t('calculator.toolFilter.modeTool')}</option>
        <option value="operation">{t('calculator.toolFilter.modeOperation')}</option>
      </select>
      {mode !== '' && (
        <SearchableSelect
          value={selected}
          onChange={(e) => {
            const key = e.target.value;
            const opt = options.find((o) => o.key === key);
            pick(key, opt ? opt.dims : null);
          }}
          style={{ minWidth: 320, maxWidth: '100%' }}
          searchPlaceholder={t('calculator.toolFilter.search')}
          filterMatchText={(o) => options.find((x) => x.key === o.value)?.search ?? o.label}
        >
          <option value="">
            {loading
              ? t('calculator.toolFilter.loading')
              : options.length === 0
                ? t(mode === 'tool' ? 'calculator.toolFilter.noTools' : 'calculator.toolFilter.noOperations')
                : t(mode === 'tool' ? 'calculator.toolFilter.pickTool' : 'calculator.toolFilter.pickOperation')}
          </option>
          {options.map((o) => (
            <option key={o.key} value={o.key}>
              {o.label}
            </option>
          ))}
        </SearchableSelect>
      )}
      {loadFailed && <span style={{ color: '#c62828', fontSize: 13 }}>{t('calculator.toolFilter.loadError')}</span>}
      {noDimsNotice && <span style={{ color: '#e65100', fontSize: 13 }}>{t('calculator.toolFilter.noDims')}</span>}
      {selectedOption && !noDimsNotice && (
        <span style={{ fontSize: 13, color: '#555' }}>
          {t('calculator.toolFilter.applied', { dims: dimsText(selectedOption.dims) })}
        </span>
      )}
      <span style={{ flexBasis: '100%', fontSize: 12, color: '#777' }}>{t('calculator.toolFilter.hint')}</span>
    </div>
  );
}
