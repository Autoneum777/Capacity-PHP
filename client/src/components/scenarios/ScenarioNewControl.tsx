import { useEffect, useState, type CSSProperties } from 'react';
import { createPortal } from 'react-dom';
import { useNavigate } from 'react-router-dom';
import { api } from '../../api/client';
import SearchableSelect from '../SearchableSelect';
import { useAuth } from '../../context/AuthContext';
import { useI18n } from '../../context/I18nContext';
import { useScenarioMode } from '../../context/ScenarioModeContext';
import { DEFAULT_WORKSPACE_THEMES, workspaceThemesFromVisualSettings } from '../../utils/workspaceTheme';

type ScenarioRow = {
  id: number;
  name: string;
  compare_mode?: 'live' | 'scenario' | 'calloff' | null;
};

type CallOffRow = {
  id: number;
  name: string;
  volume_row_count?: number;
  source_filename?: string | null;
};

type Props = {
  buttonStyle?: CSSProperties;
  className?: string;
  /** Po utworzeniu scenariusza (np. odświeżenie listy). */
  onCreated?: () => void;
  /** Po utworzeniu ustaw aktywny scenariusz i przejdź do kalkulatora. */
  activateOnCreate?: boolean;
};

export default function ScenarioNewControl({ buttonStyle, className, onCreated, activateOnCreate = false }: Props) {
  const { t } = useI18n();
  const { hasPermission } = useAuth();
  const canConfidential = hasPermission('scenarios.view_confidential');
  const navigate = useNavigate();
  const { setActiveScenario } = useScenarioMode();

  const [open, setOpen] = useState(false);
  const [newName, setNewName] = useState('');
  const [newScope, setNewScope] = useState('');
  const [baseMode, setBaseMode] = useState<'live' | 'scenario' | 'calloff'>('live');
  const [sourceScenarioId, setSourceScenarioId] = useState<number | ''>('');
  /** Punkt wyjścia = lista Call offs (wersja A); wersja B wybierana w sekcji porównania. */
  const [baseCallOffId, setBaseCallOffId] = useState<number | ''>('');
  const [compareCallOffId, setCompareCallOffId] = useState<number | ''>('');
  const [confidential, setConfidential] = useState(false);
  const [sourceCallOffId, setSourceCallOffId] = useState<number | ''>('');
  const [compareEnabled, setCompareEnabled] = useState(false);
  /** Wersja B porównania: produkcja, inny scenariusz albo lista porównań Call offs (zawsze najwyżej dwa źródła: A i B). */
  const [compareTarget, setCompareTarget] = useState<'live' | 'scenario' | 'calloff'>('scenario');
  const [compareScenarioId, setCompareScenarioId] = useState<number | ''>('');
  const [activeForSourcePicker, setActiveForSourcePicker] = useState<ScenarioRow[]>([]);
  const [callOffComparisons, setCallOffComparisons] = useState<CallOffRow[]>([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [accent, setAccent] = useState(DEFAULT_WORKSPACE_THEMES.scenarios.accent);

  useEffect(() => {
    api.settings.visual
      .get()
      .then((v) => setAccent(workspaceThemesFromVisualSettings(v as Record<string, unknown>).scenarios.accent))
      .catch(() => setAccent(DEFAULT_WORKSPACE_THEMES.scenarios.accent));
  }, []);

  useEffect(() => {
    if (!open) return;
    api.scenarios
      .list({ archived: false })
      .then(setActiveForSourcePicker)
      .catch(() => setActiveForSourcePicker([]));
    api.callOffs
      .list({ archived: false })
      .then((rows) => setCallOffComparisons(rows.filter((r) => (r.volume_row_count ?? 0) > 0)))
      .catch(() => setCallOffComparisons([]));
  }, [open]);

  const openModal = () => {
    setError('');
    setNewName('');
    setNewScope('');
    setBaseMode('live');
    setSourceScenarioId('');
    setBaseCallOffId('');
    setCompareCallOffId('');
    setConfidential(false);
    setSourceCallOffId('');
    setCompareEnabled(false);
    setCompareTarget('scenario');
    setCompareScenarioId('');
    setOpen(true);
  };

  const closeModal = () => {
    if (saving) return;
    setOpen(false);
    setError('');
  };

  /** Rodzaj wybrany na początku: pojedynczy scenariusz (jedno źródło danych) albo porównanie dwóch źródeł. */
  const compareEffective = compareEnabled;

  /** W porównaniu nie wybieramy scenariuszy, które same są porównaniami. */
  const pickableScenarios = compareEnabled ? activeForSourcePicker.filter((s) => !s.compare_mode) : activeForSourcePicker;

  const selectKind = (compare: boolean) => {
    setCompareEnabled(compare);
    setError('');
    if (compare) {
      const isComparison = (id: number | '') => id !== '' && activeForSourcePicker.some((s) => s.id === Number(id) && s.compare_mode);
      if (isComparison(sourceScenarioId)) setSourceScenarioId('');
      if (isComparison(compareScenarioId)) setCompareScenarioId('');
    } else {
      // Pojedynczy scenariusz: tylko jedno źródło (produkcja albo kopia scenariusza).
      if (baseMode === 'calloff') setBaseMode('live');
      setBaseCallOffId('');
      setCompareScenarioId('');
      setSourceCallOffId('');
      setCompareCallOffId('');
    }
  };

  const renderCallOffSelect = (value: number | '', onChange: (v: number | '') => void, excludeId?: number | '') => {
    const options = callOffComparisons.filter((c) => excludeId === undefined || excludeId === '' || c.id !== Number(excludeId));
    if (callOffComparisons.length === 0) {
      return <p style={{ margin: 0, color: '#666', fontSize: 13 }}>{t('callOffs.emptyActive')}</p>;
    }
    return (
      <SearchableSelect
        value={value === '' ? '' : String(value)}
        onChange={(e) => onChange(e.target.value === '' ? '' : Number(e.target.value))}
        style={{ width: '100%', maxWidth: 360, padding: 6 }}
      >
        <option value="">{t('scenarios.pickCallOff')}</option>
        {options.map((c) => (
          <option key={c.id} value={c.id}>
            {c.name}
            {c.source_filename ? ` (${c.source_filename})` : ''}
          </option>
        ))}
      </SearchableSelect>
    );
  };

  const handleCreate = () => {
    const name = newName.trim();
    const scenario_scope = newScope.trim();
    if (!name) {
      setError(t('scenarios.errNameRequired'));
      return;
    }
    if (!scenario_scope) {
      setError(t('scenarios.errScopeRequired'));
      return;
    }
    if (baseMode === 'scenario') {
      const sid = Number(sourceScenarioId);
      if (!Number.isFinite(sid) || sid <= 0) {
        setError(t('scenarios.errPickSource'));
        return;
      }
    }
    if (baseMode === 'calloff') {
      const bid = Number(baseCallOffId);
      if (!Number.isFinite(bid) || bid <= 0) {
        setError(t('scenarioCompare.errPickBaseCallOff'));
        return;
      }
    }
    if (compareEffective) {
      if (compareTarget === 'calloff') {
        const cid = Number(baseMode === 'calloff' ? compareCallOffId : sourceCallOffId);
        if (!Number.isFinite(cid) || cid <= 0) {
          setError(baseMode === 'calloff' ? t('scenarioCompare.errPickTargetCallOff') : t('scenarios.errPickCallOff'));
          return;
        }
        if (baseMode === 'calloff' && cid === Number(baseCallOffId)) {
          setError(t('scenarioCompare.errSameCallOff'));
          return;
        }
      } else if (compareTarget === 'live') {
        if (baseMode === 'live') {
          setError(t('scenarioCompare.errSameLive'));
          return;
        }
      } else {
        const cid = Number(compareScenarioId);
        if (!Number.isFinite(cid) || cid <= 0) {
          setError(t('scenarioCompare.errPickScenario'));
          return;
        }
        if (baseMode === 'scenario' && Number(sourceScenarioId) === cid) {
          setError(t('scenarioCompare.errSameScenario'));
          return;
        }
      }
    }
    setSaving(true);
    setError('');
    api.scenarios
      .create({
        name,
        scenario_scope,
        sourceScenarioId: baseMode === 'scenario' && sourceScenarioId !== '' ? Number(sourceScenarioId) : null,
        baseCallOffComparisonId: baseMode === 'calloff' && baseCallOffId !== '' ? Number(baseCallOffId) : null,
        sourceCallOffComparisonId:
          baseMode !== 'calloff' && compareEffective && compareTarget === 'calloff' && sourceCallOffId !== '' ? Number(sourceCallOffId) : null,
        compareMode: compareEffective && (compareTarget !== 'calloff' || baseMode === 'calloff') ? compareTarget : null,
        compareScenarioId: compareEffective && compareTarget === 'scenario' && compareScenarioId !== '' ? Number(compareScenarioId) : null,
        compareCallOffComparisonId:
          baseMode === 'calloff' && compareTarget === 'calloff' && compareCallOffId !== '' ? Number(compareCallOffId) : null,
        confidential: canConfidential && confidential,
      })
      .then((row) => {
        closeModal();
        onCreated?.();
        if (activateOnCreate) {
          setActiveScenario(row.id, row.name);
          navigate(`/kalkulator?scenarioId=${row.id}`, { replace: true });
        }
      })
      .catch((e) => setError(e.message || t('scenarios.saveError')))
      .finally(() => setSaving(false));
  };

  const defaultButtonStyle: CSSProperties = {
    padding: '0.5rem 1rem',
    background: accent,
    color: '#fff',
    border: 'none',
    borderRadius: 6,
    fontWeight: 600,
    cursor: 'pointer',
  };

  return (
    <>
      <button type="button" className={className} onClick={openModal} style={{ ...defaultButtonStyle, ...buttonStyle }}>
        {t('scenarios.new')}
      </button>

      {open && createPortal(
        <div
          data-overlay-portal=""
          onMouseDown={(e) => {
            if (e.target === e.currentTarget) closeModal();
          }}
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.5)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            zIndex: 1000,
          }}
        >
          <div
            onMouseDown={(e) => e.stopPropagation()}
            style={{ background: 'white', padding: '1.5rem', borderRadius: 8, minWidth: 400, maxWidth: '96vw', maxHeight: '92vh', overflowY: 'auto' }}
          >
            <h2 style={{ marginTop: 0, color: accent }}>{t('scenarios.new')}</h2>
            <section style={{ marginBottom: 14 }}>
              <label style={{ display: 'block', fontWeight: 600, marginBottom: 8 }}>{t('scenarioCompare.kindLabel')}</label>
              <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 6 }}>
                <input type="radio" name="scenario-kind" checked={!compareEnabled} onChange={() => selectKind(false)} />
                {t('scenarioCompare.kindSingle')}
              </label>
              <label style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <input type="radio" name="scenario-kind" checked={compareEnabled} onChange={() => selectKind(true)} />
                {t('scenarioCompare.kindCompare')}
              </label>
            </section>
            <section style={{ marginBottom: 14, paddingTop: 14, borderTop: '1px solid #e0e0e0' }}>
              <label style={{ display: 'block', fontWeight: 600, marginBottom: 8 }}>{t('scenarios.startingPoint')}</label>
              <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 6 }}>
                <input type="radio" name="scenario-base" checked={baseMode === 'live'} onChange={() => setBaseMode('live')} />
                {t('scenarios.sourceLiveDb')}
              </label>
              <label style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <input type="radio" name="scenario-base" checked={baseMode === 'scenario'} onChange={() => setBaseMode('scenario')} />
                {t('scenarios.sourceFromScenario')}
              </label>
              {compareEffective && (
                <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginTop: 6 }}>
                  <input
                    type="radio"
                    name="scenario-base"
                    checked={baseMode === 'calloff'}
                    onChange={() => {
                      setBaseMode('calloff');
                      setSourceCallOffId('');
                    }}
                  />
                  {t('scenarioCompare.sourceCallOff')}
                </label>
              )}
              {baseMode === 'calloff' && (
                <div style={{ marginTop: 8, marginLeft: 24 }}>{renderCallOffSelect(baseCallOffId, setBaseCallOffId)}</div>
              )}
              {baseMode === 'scenario' && (
                <div style={{ marginTop: 8, marginLeft: 24 }}>
                  <SearchableSelect
                    value={sourceScenarioId === '' ? '' : String(sourceScenarioId)}
                    onChange={(e) => setSourceScenarioId(e.target.value === '' ? '' : Number(e.target.value))}
                    style={{ width: '100%', maxWidth: 360, padding: 6 }}
                  >
                    <option value="">{t('scenarios.pickScenario')}</option>
                    {pickableScenarios.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name} (#{s.id})
                      </option>
                    ))}
                  </SearchableSelect>
                </div>
              )}
            </section>
            <section style={{ marginBottom: 16, paddingTop: 14, borderTop: '1px solid #e0e0e0' }}>
              {compareEffective && (
                <div>
                  <div style={{ fontWeight: 600, marginBottom: 8 }}>{t('scenarioCompare.checkbox')}</div>
                  <p style={{ margin: '0 0 8px', fontSize: 13, color: '#666', lineHeight: 1.4 }}>
                    {baseMode === 'calloff' ? t('scenarioCompare.baseCallOffHint') : t('scenarioCompare.hint')}
                  </p>
                  <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 6 }}>
                    <input type="radio" name="scenario-compare-target" checked={compareTarget === 'live'} onChange={() => setCompareTarget('live')} />
                    {t('scenarioCompare.targetLive')}
                  </label>
                  <label style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <input type="radio" name="scenario-compare-target" checked={compareTarget === 'scenario'} onChange={() => setCompareTarget('scenario')} />
                    {t('scenarioCompare.targetScenario')}
                  </label>
                  {compareTarget === 'scenario' && (
                    <div style={{ marginTop: 8, marginLeft: 24 }}>
                      <SearchableSelect
                        value={compareScenarioId === '' ? '' : String(compareScenarioId)}
                        onChange={(e) => setCompareScenarioId(e.target.value === '' ? '' : Number(e.target.value))}
                        style={{ width: '100%', maxWidth: 360, padding: 6 }}
                      >
                        <option value="">{t('scenarioCompare.pickScenario')}</option>
                        {pickableScenarios.map((s) => (
                          <option key={s.id} value={s.id}>
                            {s.name} (#{s.id})
                          </option>
                        ))}
                      </SearchableSelect>
                    </div>
                  )}
                  <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginTop: 6 }}>
                    <input type="radio" name="scenario-compare-target" checked={compareTarget === 'calloff'} onChange={() => setCompareTarget('calloff')} />
                    {t('scenarioCompare.targetCallOff')}
                  </label>
                  {compareTarget === 'calloff' && (
                    <div style={{ marginTop: 8, marginLeft: 24 }}>
                      {baseMode === 'calloff'
                        ? renderCallOffSelect(compareCallOffId, setCompareCallOffId, baseCallOffId)
                        : renderCallOffSelect(sourceCallOffId, setSourceCallOffId)}
                    </div>
                  )}
                </div>
              )}
            </section>
            <label style={{ display: 'block', marginBottom: 8 }}>
              {t('scenarios.nameRequired')}{' '}
              <input
                type="text"
                value={newName}
                onChange={(e) => setNewName(e.target.value)}
                style={{ width: '100%', padding: 6, marginTop: 4 }}
                placeholder={t('scenarios.namePlaceholder')}
              />
            </label>
            <label style={{ display: 'flex', alignItems: 'flex-start', gap: 8, marginBottom: 4, cursor: canConfidential ? 'pointer' : 'default' }}>
              <input
                type="checkbox"
                checked={canConfidential && confidential}
                disabled={!canConfidential}
                onChange={(e) => setConfidential(e.target.checked)}
                style={{ marginTop: 3 }}
              />
              <span>
                <strong>confidential</strong>
                <span style={{ display: 'block', fontSize: 13, color: '#666', fontWeight: 400 }}>{t('scenarios.confidentialHint')}</span>
              </span>
            </label>
            <label style={{ display: 'block', marginBottom: 12 }}>
              {t('scenarios.scopeRequired')}{' '}
              <textarea
                value={newScope}
                onChange={(e) => setNewScope(e.target.value)}
                rows={4}
                style={{ width: '100%', padding: 6, marginTop: 4, boxSizing: 'border-box' }}
                placeholder={t('scenarios.scopePlaceholder')}
              />
            </label>
            {error && <p style={{ color: 'var(--cap-red)', marginBottom: 8 }}>{error}</p>}
            <div style={{ display: 'flex', gap: 8 }}>
              <button
                type="button"
                onClick={handleCreate}
                disabled={saving}
                style={{
                  padding: '0.5rem 1rem',
                  background: accent,
                  color: '#fff',
                  border: 'none',
                  borderRadius: 6,
                  fontWeight: 600,
                  cursor: saving ? 'not-allowed' : 'pointer',
                  opacity: saving ? 0.7 : 1,
                }}
              >
                {saving ? t('common.saving') : t('scenarios.createScenario')}
              </button>
              <button
                type="button"
                onClick={closeModal}
                disabled={saving}
                style={{ padding: '0.5rem 1rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 4 }}
              >
                {t('common.cancel')}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  );
}
