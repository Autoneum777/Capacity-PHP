import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type FloorLayoutCatalog, type FloorLayoutDefaults, type FloorLayoutRegion } from '../api/client';
import FloorLayoutColorPicker from '../components/floorLayout/FloorLayoutColorPicker';
import FloorLayoutLoadVisualFields from '../components/floorLayout/FloorLayoutLoadVisualFields';
import { defaultLoadVisualSettings } from '../utils/loadCellColors';
import FloorLayoutStage from '../components/floorLayout/FloorLayoutStage';
import { useAuth } from '../context/AuthContext';
import { useScenarioMode } from '../context/ScenarioModeContext';
import { useI18n } from '../context/I18nContext';

function newVersionName(count: number) {
  return `Layout ${count + 1}`;
}

export default function AdminFloorLayout() {
  const { t, te } = useI18n();
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('admin_settings.edit');
  const { activeScenarioId } = useScenarioMode();

  const [catalog, setCatalog] = useState<FloorLayoutCatalog | null>(null);
  const [versionId, setVersionId] = useState('');
  const [versionName, setVersionName] = useState('');
  const [hasPdf, setHasPdf] = useState(false);
  const [regions, setRegions] = useState<FloorLayoutRegion[]>([]);
  const [defaults, setDefaults] = useState<FloorLayoutDefaults>({
    fillColor: '#2196f3',
    fillOpacity: 0.35,
    lineLabelFontSize: 20,
    lineLabelColor: '#111111',
    loadVisual: defaultLoadVisualSettings,
  });
  const [lineOptions, setLineOptions] = useState<string[]>([]);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const loadVersion = useCallback(
    (id: string) => {
      if (!id) return Promise.resolve();
      setLoading(true);
      setError(null);
      return api.admin.floorLayout
        .get({ versionId: id })
        .then((data) => {
          setVersionId(data.versionId);
          setHasPdf(data.hasPdf);
          setRegions(data.regions ?? []);
          const d = data.defaults ?? { fillColor: '#2196f3', fillOpacity: 0.35, lineLabelFontSize: 20, lineLabelColor: '#111111' };
          setDefaults({
            ...d,
            lineLabelFontSize: d.lineLabelFontSize ?? 20,
            lineLabelColor: d.lineLabelColor ?? '#111111',
            loadVisual: { ...defaultLoadVisualSettings, ...(d.loadVisual ?? {}) },
          });
          if (data.catalog) setCatalog(data.catalog);
          const meta = data.catalog?.versions.find((v) => v.id === data.versionId);
          setVersionName(meta?.name ?? '');
        })
        .catch((e: Error) => setError(te(e.message)))
        .finally(() => setLoading(false));
    },
    [te]
  );

  useEffect(() => {
    api.admin.floorLayout
      .listVersions()
      .then((cat) => {
        setCatalog(cat);
        const id = cat.defaultVersionId || cat.versions[0]?.id || '';
        if (id) void loadVersion(id);
        else setLoading(false);
      })
      .catch((e: Error) => {
        setError(te(e.message));
        setLoading(false);
      });
    api.admin.floorLayout
      .lineOptions({ scenarioId: activeScenarioId ?? undefined })
      .then((r) => setLineOptions(r.lines ?? []))
      .catch(() => {});
  }, [loadVersion, activeScenarioId, te]);

  const selected = useMemo(() => regions.find((r) => r.id === selectedId) ?? null, [regions, selectedId]);

  const updateSelected = (patch: Partial<FloorLayoutRegion>) => {
    if (!selectedId) return;
    setRegions((prev) => prev.map((r) => (r.id === selectedId ? { ...r, ...patch } : r)));
  };

  const deleteSelected = () => {
    if (!selectedId) return;
    setRegions((prev) => prev.filter((r) => r.id !== selectedId));
    setSelectedId(null);
  };

  const saveAll = () => {
    if (!versionId) return;
    setSaving(true);
    api.admin.floorLayout
      .save({ versionId, regions, defaults })
      .then((data) => {
        setRegions(data.regions ?? []);
        setDefaults(data.defaults ?? defaults);
        if (data.catalog) setCatalog(data.catalog);
      })
      .catch((e: Error) => setError(te(e.message)))
      .finally(() => setSaving(false));
  };

  const onUpload = (file: File | null) => {
    if (!file || !versionId) return;
    setUploading(true);
    api.admin.floorLayout
      .uploadPdf(file, versionId)
      .then((data) => {
        setHasPdf(data.hasPdf);
        if (data.catalog) setCatalog(data.catalog);
      })
      .catch((e: Error) => setError(te(e.message)))
      .finally(() => setUploading(false));
  };

  const createVersion = () => {
    const name = newVersionName(catalog?.versions.length ?? 0);
    api.admin.floorLayout
      .createVersion({ name })
      .then((data) => {
        if (data.catalog) setCatalog(data.catalog);
        setVersionId(data.versionId);
        setHasPdf(data.hasPdf);
        setRegions(data.regions ?? []);
        setDefaults(data.defaults ?? defaults);
        setVersionName(name);
        setSelectedId(null);
      })
      .catch((e: Error) => setError(te(e.message)));
  };

  const applyVersionName = () => {
    if (!versionId || !versionName.trim()) return;
    api.admin.floorLayout
      .updateVersion(versionId, { name: versionName.trim() })
      .then((r) => setCatalog(r.catalog))
      .catch((e: Error) => setError(te(e.message)));
  };

  const setDefaultVersion = () => {
    if (!versionId) return;
    api.admin.floorLayout
      .updateVersion(versionId, { setAsDefault: true })
      .then((r) => setCatalog(r.catalog))
      .catch((e: Error) => setError(te(e.message)));
  };

  const deleteVersion = () => {
    if (!versionId || !window.confirm(t('floorLayout.deleteVersionConfirm'))) return;
    api.admin.floorLayout
      .deleteVersion(versionId)
      .then((r) => {
        setCatalog(r.catalog);
        const next = r.catalog.defaultVersionId || r.catalog.versions[0]?.id || '';
        setVersionId(next);
        if (next) void loadVersion(next);
      })
      .catch((e: Error) => setError(te(e.message)));
  };

  return (
    <div>
      <p style={{ marginTop: 0 }}>
        <Link to="/administracja" style={{ color: 'var(--cap-green)' }}>
          {t('admin.backAdmin')}
        </Link>
      </p>
      <h1 style={{ marginTop: 0 }}>{t('floorLayout.title')}</h1>
      <p style={{ color: '#666', maxWidth: 720 }}>{t('floorLayout.introAdmin')}</p>

      {error && (
        <p style={{ padding: '0.75rem', background: '#ffebee', color: '#c62828', borderRadius: 8 }}>{error}</p>
      )}

      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 12, alignItems: 'center', marginBottom: '1rem' }}>
        <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center' }}>
          {t('floorLayout.versionLabel')}
          <select
            value={versionId}
            onChange={(e) => {
              const id = e.target.value;
              setVersionId(id);
              void loadVersion(id);
              setSelectedId(null);
            }}
            style={{ minWidth: 180, padding: 4 }}
          >
            {(catalog?.versions ?? []).map((v) => (
              <option key={v.id} value={v.id}>
                {v.name}
                {catalog?.defaultVersionId === v.id ? ` (${t('floorLayout.defaultBadge')})` : ''}
              </option>
            ))}
          </select>
        </label>
        {canEdit && (
          <>
            <button type="button" onClick={createVersion} style={{ padding: '4px 10px' }}>
              {t('floorLayout.newVersion')}
            </button>
            <input type="text" value={versionName} onChange={(e) => setVersionName(e.target.value)} style={{ width: 160, padding: 4 }} placeholder={t('floorLayout.versionName')} />
            <button type="button" onClick={applyVersionName} style={{ padding: '4px 10px' }}>
              {t('floorLayout.renameVersion')}
            </button>
            <button type="button" onClick={setDefaultVersion} style={{ padding: '4px 10px' }}>
              {t('floorLayout.setDefault')}
            </button>
            <button type="button" onClick={deleteVersion} style={{ padding: '4px 10px', color: '#c62828' }}>
              {t('floorLayout.deleteVersion')}
            </button>
            <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center' }}>
              <input type="file" accept="application/pdf,.pdf" disabled={uploading || !versionId} onChange={(e) => onUpload(e.target.files?.[0] ?? null)} />
              {uploading ? t('common.loading') : t('floorLayout.uploadPdf')}
            </label>
            <button type="button" onClick={saveAll} disabled={saving || !versionId} style={{ padding: '6px 14px', background: 'var(--cap-green)', color: '#fff', border: 'none', borderRadius: 4 }}>
              {saving ? t('common.saving') : t('common.save')}
            </button>
          </>
        )}
      </div>

      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '1.5rem', alignItems: 'flex-start' }}>
        {canEdit && versionId && (
          <div style={{ minWidth: 260, maxWidth: 320, background: '#fafafa', padding: '1rem', borderRadius: 8, border: '1px solid #e0e0e0' }}>
            <h3 style={{ marginTop: 0, fontSize: 15 }}>{t('floorLayout.defaultsTitle')}</h3>
            <p style={{ margin: '0 0 8px', fontSize: 13, color: '#666' }}>{t('floorLayout.defaultsHint')}</p>
            <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
              {t('floorLayout.fillColor')}
              <FloorLayoutColorPicker value={defaults.fillColor} onChange={(fillColor) => setDefaults((d) => ({ ...d, fillColor }))} />
            </label>
            <label style={{ display: 'block', marginBottom: 12, fontSize: 14 }}>
              {t('floorLayout.fillOpacity')} ({Math.round(defaults.fillOpacity * 100)}%)
              <input type="range" min={0.05} max={1} step={0.05} value={defaults.fillOpacity} onChange={(e) => setDefaults((d) => ({ ...d, fillOpacity: Number(e.target.value) }))} style={{ width: '100%' }} />
            </label>
            <h4 style={{ margin: '0 0 8px', fontSize: 14 }}>{t('floorLayout.lineLabelDefaultsTitle')}</h4>
            <p style={{ margin: '0 0 8px', fontSize: 12, color: '#666' }}>{t('floorLayout.lineLabelDefaultsHint')}</p>
            <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
              {t('floorLayout.lineLabelFontSize')} ({defaults.lineLabelFontSize}px)
              <input
                type="range"
                min={10}
                max={48}
                step={1}
                value={defaults.lineLabelFontSize}
                onChange={(e) => setDefaults((d) => ({ ...d, lineLabelFontSize: Number(e.target.value) }))}
                style={{ width: '100%' }}
              />
            </label>
            <label style={{ display: 'block', marginBottom: 12, fontSize: 14 }}>
              {t('floorLayout.lineLabelColor')}
              <FloorLayoutColorPicker
                value={defaults.lineLabelColor}
                onChange={(lineLabelColor) => setDefaults((d) => ({ ...d, lineLabelColor }))}
              />
            </label>
            <p style={{ fontSize: 13, color: '#666' }}>{t('floorLayout.drawHint')}</p>
            <hr />
            <h4 style={{ margin: '12px 0 8px', fontSize: 14 }}>{t('floorLayout.loadColorsTitle')}</h4>
            <p style={{ margin: '0 0 8px', fontSize: 12, color: '#666' }}>{t('floorLayout.loadColorsHint')}</p>
            <FloorLayoutLoadVisualFields
              compact
              value={defaults.loadVisual ?? defaultLoadVisualSettings}
              onChange={(loadVisual) => setDefaults((d) => ({ ...d, loadVisual }))}
            />
            {selected && (
              <>
                <hr />
                <h4 style={{ margin: '0 0 8px' }}>{t('floorLayout.selectedRegion')}</h4>
                <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
                  {t('floorLayout.lineNumber')}
                  <select value={selected.lineNumber} onChange={(e) => updateSelected({ lineNumber: e.target.value })} style={{ width: '100%', marginTop: 4, padding: 4 }}>
                    <option value="">{t('floorLayout.chooseLine')}</option>
                    {lineOptions.map((ln) => (
                      <option key={ln} value={ln}>{ln}</option>
                    ))}
                  </select>
                </label>
                <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
                  {t('floorLayout.fillColor')}
                  <FloorLayoutColorPicker value={selected.fillColor} onChange={(fillColor) => updateSelected({ fillColor })} />
                </label>
                <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
                  {t('floorLayout.fillOpacity')}
                  <input type="range" min={0.05} max={1} step={0.05} value={selected.fillOpacity} onChange={(e) => updateSelected({ fillOpacity: Number(e.target.value) })} style={{ width: '100%' }} />
                </label>
                <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
                  {t('floorLayout.lineLabelFontSize')} ({selected.lineLabelFontSize ?? defaults.lineLabelFontSize}px)
                  <input
                    type="range"
                    min={10}
                    max={48}
                    step={1}
                    value={selected.lineLabelFontSize ?? defaults.lineLabelFontSize}
                    onChange={(e) => updateSelected({ lineLabelFontSize: Number(e.target.value) })}
                    style={{ width: '100%' }}
                  />
                </label>
                <label style={{ display: 'block', marginBottom: 8, fontSize: 14 }}>
                  {t('floorLayout.lineLabelColor')}
                  <FloorLayoutColorPicker
                    value={selected.lineLabelColor ?? defaults.lineLabelColor}
                    onChange={(lineLabelColor) => updateSelected({ lineLabelColor })}
                  />
                </label>
                <button type="button" onClick={() => updateSelected({ lineLabelFontSize: undefined, lineLabelColor: undefined })} style={{ marginBottom: 8, padding: '2px 8px', fontSize: 12 }}>
                  {t('floorLayout.lineLabelUseDefaults')}
                </button>
                <button type="button" onClick={deleteSelected} style={{ padding: '4px 10px', background: '#c62828', color: '#fff', border: 'none', borderRadius: 4 }}>
                  {t('common.delete')}
                </button>
              </>
            )}
          </div>
        )}

        <div style={{ flex: 1, minWidth: 280 }}>
          {loading && <p>{t('common.loading')}</p>}
          {!loading && versionId && (
            <FloorLayoutStage
              mode="edit"
              versionId={versionId}
              hasPdf={hasPdf}
              regions={regions}
              onRegionsChange={canEdit ? setRegions : undefined}
              defaults={defaults}
              year={new Date().getFullYear()}
              scenarioId={activeScenarioId ?? undefined}
              selectedId={selectedId}
              onSelectedIdChange={setSelectedId}
            />
          )}
        </div>
      </div>
    </div>
  );
}