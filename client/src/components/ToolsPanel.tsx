import { useEffect, useMemo, useState } from 'react';
import { api, type ToolInput, type ToolRow } from '../api/client';
import SortableTh from './SortableTh';
import ToolEditModal, { EMPTY_TOOL, toolToInput, type ToolPhase } from './ToolEditModal';
import { useAuth } from '../context/AuthContext';
import { useI18n } from '../context/I18nContext';
import { sortRows, useTableSort } from '../utils/tableSort';

type ToolSortCol = 'number1' | 'number2' | 'type' | 'description' | 'nests' | 'references' | 'width' | 'depth' | 'height' | 'weight';

const cell = (v: number | string | null | undefined): string => (v === null || v === undefined || v === '' ? '—' : String(v));

function toolLabel(tool: ToolRow, unnamed: (id: number) => string): string {
  const parts = [tool.number_1, tool.number_2].filter((p): p is string => !!p && p.trim() !== '');
  return parts.length > 0 ? parts.join(' / ') : unnamed(tool.id);
}

/** Lista narzędzi (numery, typ = faza procesu, opis, gniazda, referencje, wymiary) — widok „Narzędzia” w zakładce Maszyny. */
export default function ToolsPanel() {
  const { t } = useI18n();
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('machines.edit');

  const [list, setList] = useState<ToolRow[]>([]);
  const [phases, setPhases] = useState<ToolPhase[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [search, setSearch] = useState('');
  const [modal, setModal] = useState<{ id: number | null; form: ToolInput; phaseAuto?: boolean } | null>(null);
  const { sortCol, sortDir, toggle } = useTableSort<ToolSortCol>('number1');

  const load = () => {
    setLoadError('');
    setLoading(true);
    api.tools
      .list()
      .then((rows) => setList(Array.isArray(rows) ? rows : []))
      .catch((e: Error) => {
        setLoadError(e.message || t('machineTools.loadError'));
        setList([]);
      })
      .finally(() => setLoading(false));
  };
  useEffect(load, []);
  useEffect(() => {
    api.tools
      .phases()
      .then((rows) => setPhases(Array.isArray(rows) ? rows : []))
      .catch(() => setPhases([]));
  }, []);

  const displayList = useMemo(() => {
    const q = search.trim().toLowerCase();
    const filtered = q
      ? list.filter((x) =>
          [x.number_1, x.number_2, x.phase_name, x.description, x.notes, x.nests_count, x.references_count]
            .map((v) => String(v ?? '').toLowerCase())
            .some((v) => v.includes(q))
        )
      : list;
    return sortRows(filtered, sortCol, sortDir, (x, col) => {
      switch (col) {
        case 'number1':
          return String(x.number_1 ?? '');
        case 'number2':
          return String(x.number_2 ?? '');
        case 'type':
          return String(x.phase_name ?? '');
        case 'description':
          return String(x.description ?? '');
        case 'nests':
          return x.nests_count ?? -1;
        case 'references':
          return x.references_count ?? -1;
        case 'width':
          return x.width_mm ?? -1;
        case 'depth':
          return x.depth_mm ?? -1;
        case 'height':
          return x.height_mm ?? -1;
        case 'weight':
          return x.weight_kg ?? -1;
        default:
          return '';
      }
    });
  }, [list, search, sortCol, sortDir]);

  const remove = (tool: ToolRow) => {
    const name = toolLabel(tool, (id) => t('machineTools.unnamed', { id }));
    const used = tool.operations_count ?? 0;
    const message =
      used > 0
        ? t('machineTools.deleteConfirmUsed', { name, count: used })
        : t('machineTools.deleteConfirm', { name });
    if (!window.confirm(message)) return;
    api.tools
      .delete(tool.id)
      .then(load)
      .catch((e: Error) => alert(e.message || t('machineTools.deleteError')));
  };

  // Nagłówki i tekst zawijane, aby tabela zawsze mieściła się w widoku (bez przewijania poziomego).
  const thStyle = { padding: '0.5rem 0.4rem', fontSize: 13, whiteSpace: 'normal' as const, overflowWrap: 'anywhere' as const, verticalAlign: 'bottom' as const, lineHeight: 1.25 };
  const tdStyle = { padding: '0.5rem 0.4rem', fontSize: 13, whiteSpace: 'pre-wrap' as const, overflowWrap: 'anywhere' as const, verticalAlign: 'top' as const };
  const columnCount = (canEdit ? 1 : 0) + 11;

  return (
    <div>
      {loadError && (
        <p style={{ padding: '0.75rem', background: '#ffebee', color: '#c62828', borderRadius: 8, marginBottom: '1rem' }}>
          {loadError} {t('common.serverHint')}
        </p>
      )}
      <div className="filters-toolbar">
        {canEdit && (
          <button
            type="button"
            onClick={() => setModal({ id: null, form: EMPTY_TOOL })}
            style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
          >
            {t('machineTools.add')}
          </button>
        )}
        <input
          type="text"
          placeholder={t('machineTools.searchPlaceholder')}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          style={{ minWidth: 240 }}
        />
        <button type="button" className="filter-clear-btn" onClick={() => setSearch('')}>
          {t('common.clearFilters')}
        </button>
        <span style={{ marginLeft: 'auto', color: '#666', fontSize: 13 }}>{t('machineTools.count', { count: displayList.length })}</span>
      </div>

      <table style={{ width: '100%', maxWidth: '100%', tableLayout: 'fixed', borderCollapse: 'collapse', background: 'white', boxShadow: '0 1px 3px rgba(0,0,0,0.1)' }}>
        <colgroup>
          {[11, 10, 9, 16, 6, 7, 5.5, 5.5, 5.5, 5, 12].map((w, i) => (
            <col key={i} style={{ width: `${w}%` }} />
          ))}
          {canEdit && <col style={{ width: '9%' }} />}
        </colgroup>
        <thead>
          <tr style={{ background: '#f5f5f5' }}>
            <SortableTh label={t('machineTools.number1')} active={sortCol === 'number1'} direction={sortDir} onClick={() => toggle('number1')} style={thStyle} />
            <SortableTh label={t('machineTools.number2')} active={sortCol === 'number2'} direction={sortDir} onClick={() => toggle('number2')} style={thStyle} />
            <SortableTh label={t('machineTools.type')} active={sortCol === 'type'} direction={sortDir} onClick={() => toggle('type')} style={thStyle} />
            <SortableTh label={t('machineTools.description')} active={sortCol === 'description'} direction={sortDir} onClick={() => toggle('description')} style={thStyle} />
            <SortableTh label={t('machineTools.nests')} active={sortCol === 'nests'} direction={sortDir} onClick={() => toggle('nests')} style={thStyle} />
            <SortableTh label={t('machineTools.references')} active={sortCol === 'references'} direction={sortDir} onClick={() => toggle('references')} style={thStyle} />
            <SortableTh label={t('machineTools.width')} active={sortCol === 'width'} direction={sortDir} onClick={() => toggle('width')} style={thStyle} />
            <SortableTh label={t('machineTools.depth')} active={sortCol === 'depth'} direction={sortDir} onClick={() => toggle('depth')} style={thStyle} />
            <SortableTh label={t('machineTools.height')} active={sortCol === 'height'} direction={sortDir} onClick={() => toggle('height')} style={thStyle} />
            <SortableTh label={t('machineTools.weight')} active={sortCol === 'weight'} direction={sortDir} onClick={() => toggle('weight')} style={thStyle} />
            <th style={{ ...thStyle, textAlign: 'left' }}>{t('machineTools.notes')}</th>
            {canEdit && <th style={{ ...thStyle, textAlign: 'left' }}></th>}
          </tr>
        </thead>
        <tbody>
          {loading && list.length === 0 ? (
            <tr>
              <td colSpan={columnCount} style={{ padding: '1rem', color: '#666' }}>
                {t('common.loading')}
              </td>
            </tr>
          ) : displayList.length === 0 ? (
            <tr>
              <td colSpan={columnCount} style={{ padding: '1rem', color: '#666' }}>
                {list.length === 0 ? t('machineTools.empty') : t('machineTools.emptyFiltered')}
              </td>
            </tr>
          ) : (
            displayList.map((tool) => (
              <tr key={tool.id}>
                <td style={tdStyle}>{cell(tool.number_1)}</td>
                <td style={tdStyle}>{cell(tool.number_2)}</td>
                <td style={tdStyle}>{cell(tool.phase_name)}</td>
                <td style={tdStyle}>{cell(tool.description)}</td>
                <td style={tdStyle}>{cell(tool.nests_count)}</td>
                <td style={tdStyle}>{cell(tool.references_count)}</td>
                <td style={tdStyle}>{cell(tool.width_mm)}</td>
                <td style={tdStyle}>{cell(tool.depth_mm)}</td>
                <td style={tdStyle}>{cell(tool.height_mm)}</td>
                <td style={tdStyle}>{cell(tool.weight_kg)}</td>
                <td style={tdStyle}>{cell(tool.notes)}</td>
                {canEdit && (
                  <td style={tdStyle}>
                    <button
                      type="button"
                      onClick={() => setModal({ id: tool.id, form: toolToInput(tool), phaseAuto: !!tool.phase_auto })}
                      style={{ padding: '0.25rem 0.5rem', background: '#2196f3', color: 'white', border: 'none', borderRadius: 4, marginRight: 6, marginBottom: 4 }}
                    >
                      {t('common.edit')}
                    </button>
                    <button
                      type="button"
                      onClick={() => remove(tool)}
                      style={{ padding: '0.25rem 0.5rem', background: 'var(--cap-red)', color: 'white', border: 'none', borderRadius: 4 }}
                    >
                      {t('common.delete')}
                    </button>
                  </td>
                )}
              </tr>
            ))
          )}
        </tbody>
      </table>

      {modal && (
        <ToolEditModal
          toolId={modal.id}
          initial={modal.form}
          phaseAuto={modal.phaseAuto}
          phases={phases}
          onClose={() => setModal(null)}
          onSaved={() => {
            setModal(null);
            load();
          }}
        />
      )}
    </div>
  );
}
