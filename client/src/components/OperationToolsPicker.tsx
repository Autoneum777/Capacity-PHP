import { useEffect, useMemo, useState } from 'react';
import { api, type OperationTool, type ToolRow } from '../api/client';
import SearchableSelect from './SearchableSelect';
import ToolEditModal, { EMPTY_TOOL, type ToolPhase } from './ToolEditModal';
import { useAuth } from '../context/AuthContext';
import { useI18n } from '../context/I18nContext';

function toolText(tool: { id: number; number_1: string | null; number_2: string | null }, unnamed: string): string {
  const parts = [tool.number_1, tool.number_2].filter((p): p is string => !!p && p.trim() !== '');
  return parts.length > 0 ? parts.join(' / ') : unnamed;
}

type Props = {
  selectedIds: number[];
  onChange: (ids: number[]) => void;
  phases: ToolPhase[];
  /** Faza procesu wybrana w operacji — podpowiedź typu przy tworzeniu nowego narzędzia. */
  operationPhaseId?: number | string | null;
  /** Narzędzia już przypisane do edytowanej operacji (na wypadek, gdyby lista narzędzi się nie wczytała). */
  initialTools?: OperationTool[];
};

/** Wybór narzędzi operacji (0..n) wraz z tworzeniem nowego narzędzia „w locie”. Przypisanie nie jest obowiązkowe. */
export default function OperationToolsPicker({ selectedIds, onChange, phases, operationPhaseId, initialTools }: Props) {
  const { t } = useI18n();
  const { hasPermission } = useAuth();
  const canCreate = hasPermission('machines.edit') || hasPermission('projects.edit');
  const [tools, setTools] = useState<ToolRow[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    let cancelled = false;
    api.tools
      .list()
      .then((rows) => {
        if (!cancelled) setTools(Array.isArray(rows) ? rows : []);
      })
      .catch(() => {
        if (!cancelled) setLoadFailed(true);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const unnamed = (id: number) => t('machineTools.unnamed', { id });

  const knownById = useMemo(() => {
    const map = new Map<number, { id: number; number_1: string | null; number_2: string | null; phase_name: string | null }>();
    for (const tool of initialTools ?? []) map.set(tool.id, tool);
    for (const tool of tools) map.set(tool.id, tool);
    return map;
  }, [tools, initialTools]);

  const available = useMemo(
    () =>
      tools
        .filter((tool) => !selectedIds.includes(tool.id))
        .map((tool) => ({ tool, label: toolText(tool, unnamed(tool.id)) }))
        .sort((a, b) => a.label.localeCompare(b.label, undefined, { numeric: true, sensitivity: 'base' })),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [tools, selectedIds]
  );

  const add = (value: string) => {
    const id = Number(value);
    if (!Number.isFinite(id) || id <= 0 || selectedIds.includes(id)) return;
    onChange([...selectedIds, id]);
  };

  return (
    <div style={{ marginTop: 4 }}>
      <div style={{ fontWeight: 600, marginBottom: 4 }}>{t('operationTools.title')}</div>
      <p style={{ fontSize: 12, color: '#666', margin: '0 0 6px', lineHeight: 1.4 }}>{t('operationTools.hint')}</p>
      {selectedIds.length === 0 ? (
        <div style={{ fontSize: 13, color: '#888', marginBottom: 6 }}>{t('operationTools.none')}</div>
      ) : (
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginBottom: 8 }}>
          {selectedIds.map((id) => {
            const tool = knownById.get(id);
            const label = tool ? toolText(tool, unnamed(id)) : unnamed(id);
            return (
              <span
                key={id}
                title={tool?.phase_name ?? undefined}
                style={{ display: 'inline-flex', alignItems: 'center', gap: 6, padding: '3px 8px', background: '#e3f2fd', border: '1px solid #90caf9', borderRadius: 14, fontSize: 13 }}
              >
                {label}
                {tool?.phase_name ? <span style={{ color: '#546e7a' }}>· {tool.phase_name}</span> : null}
                <button
                  type="button"
                  onClick={() => onChange(selectedIds.filter((x) => x !== id))}
                  aria-label={t('operationTools.remove')}
                  title={t('operationTools.remove')}
                  style={{ border: 'none', background: 'transparent', cursor: 'pointer', fontSize: 15, lineHeight: 1, padding: 0, color: '#455a64' }}
                >
                  ×
                </button>
              </span>
            );
          })}
        </div>
      )}
      {loadFailed && <div style={{ fontSize: 12, color: 'var(--cap-red)', marginBottom: 6 }}>{t('machineTools.loadError')}</div>}
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center' }}>
        <SearchableSelect
          value=""
          onChange={(e) => add(e.target.value)}
          style={{ minWidth: 240 }}
          searchPlaceholder={t('operationTools.search')}
          filterMatchText={(o) => {
            const row = tools.find((x) => String(x.id) === o.value);
            return row ? [row.number_1, row.number_2, row.phase_name, row.description].filter(Boolean).join(' ') : o.label;
          }}
        >
          <option value="">{available.length > 0 ? t('operationTools.add') : t('operationTools.noMore')}</option>
          {available.map(({ tool, label }) => (
            <option key={tool.id} value={tool.id}>
              {tool.phase_name ? `${label} · ${tool.phase_name}` : label}
            </option>
          ))}
        </SearchableSelect>
        {canCreate && (
          <button
            type="button"
            onClick={() => setCreating(true)}
            style={{ padding: '0.35rem 0.8rem', background: '#2e7d32', color: 'white', border: 'none', borderRadius: 4 }}
          >
            {t('operationTools.create')}
          </button>
        )}
      </div>
      {creating && (
        <ToolEditModal
          toolId={null}
          initial={{ ...EMPTY_TOOL, phase_id: operationPhaseId != null && operationPhaseId !== '' ? String(operationPhaseId) : '' }}
          phases={phases}
          zIndex={1100}
          onClose={() => setCreating(false)}
          onSaved={(tool) => {
            setTools((prev) => [...prev.filter((x) => x.id !== tool.id), tool]);
            onChange([...selectedIds.filter((x) => x !== tool.id), tool.id]);
            setCreating(false);
          }}
        />
      )}
    </div>
  );
}
