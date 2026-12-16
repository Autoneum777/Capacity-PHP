import { useState } from 'react';
import { api, type ToolInput, type ToolRow } from '../api/client';
import { useI18n } from '../context/I18nContext';

export const EMPTY_TOOL: ToolInput = {
  number_1: '',
  number_2: '',
  phase_id: '',
  description: '',
  nests_count: '',
  references_count: '',
  width_mm: '',
  depth_mm: '',
  height_mm: '',
  weight_kg: '',
  notes: '',
};

export type ToolPhase = { id: number; name: string };

export function toolToInput(tool: ToolRow): ToolInput {
  return {
    number_1: tool.number_1 ?? '',
    number_2: tool.number_2 ?? '',
    phase_id: tool.phase_id != null ? String(tool.phase_id) : '',
    description: tool.description ?? '',
    nests_count: tool.nests_count != null ? String(tool.nests_count) : '',
    references_count: tool.references_count != null ? String(tool.references_count) : '',
    width_mm: tool.width_mm != null ? String(tool.width_mm) : '',
    depth_mm: tool.depth_mm != null ? String(tool.depth_mm) : '',
    height_mm: tool.height_mm != null ? String(tool.height_mm) : '',
    weight_kg: tool.weight_kg != null ? String(tool.weight_kg) : '',
    notes: tool.notes ?? '',
  };
}

type Props = {
  /** null = nowe narzędzie */
  toolId: number | null;
  initial: ToolInput;
  phases: ToolPhase[];
  onClose: () => void;
  onSaved: (tool: ToolRow) => void;
  zIndex?: number;
  /** Typ narzędzia został nadany automatycznie z fazy procesu operacji — ręczna zmiana wymaga potwierdzenia. */
  phaseAuto?: boolean;
};

/** Okno dodawania / edycji narzędzia (zakładka Maszyny → Narzędzia oraz tworzenie narzędzia z poziomu operacji). */
export default function ToolEditModal({ toolId, initial, phases, onClose, onSaved, zIndex = 100, phaseAuto = false }: Props) {
  const { t } = useI18n();
  const [phaseWarned, setPhaseWarned] = useState(false);

  /** Oczekująca ręczna zmiana typu (czeka na potwierdzenie w oknie na środku ekranu). */
  const [pendingPhase, setPendingPhase] = useState<string | null>(null);

  const changePhase = (next: string) => {
    if (phaseAuto && !phaseWarned && next !== initial.phase_id) {
      setPendingPhase(next);
      return;
    }
    setField('phase_id', next);
  };

  const confirmPhaseChange = () => {
    if (pendingPhase !== null) {
      setPhaseWarned(true);
      setField('phase_id', pendingPhase);
    }
    setPendingPhase(null);
  };
  const [form, setForm] = useState<ToolInput>(initial);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const setField = (key: keyof ToolInput, value: string) => setForm((f) => ({ ...f, [key]: value }));

  const submit = () => {
    setSaving(true);
    setError('');
    const request = toolId == null ? api.tools.create(form) : api.tools.update(toolId, form);
    request
      .then((tool) => onSaved(tool))
      .catch((e: Error) => setError(e.message || t('machineTools.saveError')))
      .finally(() => setSaving(false));
  };

  const inputStyle = { width: '100%', padding: 6, boxSizing: 'border-box' as const };
  const numberField = (key: keyof ToolInput, label: string, step: string, opts?: { min?: number; max?: number }) => (
    <label style={{ display: 'block' }}>
      {label}
      <input
        type="number"
        min={opts?.min ?? 0}
        max={opts?.max}
        step={step}
        value={form[key]}
        onChange={(e) => setField(key, e.target.value)}
        style={inputStyle}
      />
    </label>
  );

  return (
    <div
      onMouseDown={(e) => {
        e.stopPropagation();
        if (e.target === e.currentTarget && !saving) onClose();
      }}
      style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.5)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex }}
    >
      <div
        onMouseDown={(e) => e.stopPropagation()}
        style={{ background: 'white', padding: '1.5rem', borderRadius: 8, width: 460, maxWidth: '96vw', maxHeight: '92vh', overflowY: 'auto' }}
      >
        <h2 style={{ marginTop: 0 }}>{toolId == null ? t('machineTools.addTitle') : t('machineTools.editTitle')}</h2>
        <p style={{ margin: '0 0 12px', color: '#666', fontSize: 13 }}>{t('machineTools.optionalHint')}</p>
        <div style={{ display: 'grid', gap: '0.75rem', marginBottom: '1rem' }}>
          <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.75rem' }}>
            <label style={{ display: 'block' }}>
              {t('machineTools.number1')}
              <input type="text" value={form.number_1} onChange={(e) => setField('number_1', e.target.value)} style={inputStyle} />
            </label>
            <label style={{ display: 'block' }}>
              {t('machineTools.number2')}
              <input type="text" value={form.number_2} onChange={(e) => setField('number_2', e.target.value)} style={inputStyle} />
            </label>
          </div>
          <label style={{ display: 'block' }}>
            {t('machineTools.type')}
            <select value={form.phase_id} onChange={(e) => changePhase(e.target.value)} style={inputStyle}>
              <option value="">{t('machineTools.typeNone')}</option>
              {phases.map((p) => (
                <option key={p.id} value={String(p.id)}>
                  {p.name}
                </option>
              ))}
            </select>
            {phaseAuto && <span style={{ display: 'block', marginTop: 4, fontSize: 12, color: '#e65100' }}>{t('machineTools.phaseAutoHint')}</span>}
          </label>
          <label style={{ display: 'block' }}>
            {t('machineTools.description')}
            <textarea rows={3} value={form.description} onChange={(e) => setField('description', e.target.value)} style={{ ...inputStyle, fontFamily: 'inherit' }} />
          </label>
          <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.75rem' }}>
            {numberField('nests_count', t('machineTools.nests'), '1', { min: 1, max: 999 })}
            {numberField('references_count', t('machineTools.references'), '1', { min: 1, max: 999 })}
          </div>
          <div style={{ fontWeight: 600 }}>{t('machineTools.dimensions')}</div>
          <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.75rem' }}>
            {numberField('width_mm', t('machineTools.width'), '1')}
            {numberField('depth_mm', t('machineTools.depth'), '1')}
            {numberField('height_mm', t('machineTools.height'), '1')}
            {numberField('weight_kg', t('machineTools.weight'), '0.1')}
          </div>
          <label style={{ display: 'block' }}>
            {t('machineTools.notes')}
            <textarea rows={4} value={form.notes} onChange={(e) => setField('notes', e.target.value)} style={{ ...inputStyle, fontFamily: 'inherit' }} />
          </label>
        </div>
        {error && <p style={{ color: 'var(--cap-red)', marginBottom: 8 }}>{error}</p>}
        <div style={{ display: 'flex', gap: 8 }}>
          <button
            type="button"
            onClick={submit}
            disabled={saving}
            style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4, opacity: saving ? 0.7 : 1 }}
          >
            {saving ? t('common.saving') : t('common.save')}
          </button>
          <button
            type="button"
            onClick={onClose}
            disabled={saving}
            style={{ padding: '0.5rem 1rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 4 }}
          >
            {t('common.cancel')}
          </button>
        </div>
      </div>
      {pendingPhase !== null && (
        <div
          role="alertdialog"
          aria-modal="true"
          onMouseDown={(e) => e.stopPropagation()}
          style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.55)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: zIndex + 10, padding: 16 }}
        >
          <div
            style={{
              background: 'white',
              borderRadius: 10,
              padding: '1.75rem 2rem',
              width: 'min(480px, 96vw)',
              textAlign: 'center',
              boxShadow: '0 12px 40px rgba(0,0,0,0.35)',
              borderTop: '6px solid #ef6c00',
            }}
          >
            <div style={{ fontSize: 44, lineHeight: 1, marginBottom: 8 }} aria-hidden="true">⚠️</div>
            <h3 style={{ margin: '0 0 12px', fontSize: 20, color: '#e65100' }}>{t('machineTools.phaseAutoTitle')}</h3>
            <p style={{ margin: '0 0 20px', fontSize: 16, lineHeight: 1.5, color: '#222' }}>
              {t('machineTools.phaseAutoWarning', { phase: phases.find((p) => String(p.id) === initial.phase_id)?.name ?? '' })}
            </p>
            <div style={{ display: 'flex', gap: 12, justifyContent: 'center' }}>
              <button
                type="button"
                autoFocus
                onClick={confirmPhaseChange}
                style={{ padding: '0.6rem 1.2rem', background: '#ef6c00', color: 'white', border: 'none', borderRadius: 6, fontWeight: 600, fontSize: 15, cursor: 'pointer' }}
              >
                {t('machineTools.phaseAutoConfirm')}
              </button>
              <button
                type="button"
                onClick={() => setPendingPhase(null)}
                style={{ padding: '0.6rem 1.2rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 6, fontSize: 15, cursor: 'pointer' }}
              >
                {t('common.cancel')}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
