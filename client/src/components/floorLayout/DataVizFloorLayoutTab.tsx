import { useCallback, useEffect, useMemo, useState } from 'react';
import { api, type FloorLayoutCatalog, type FloorLayoutDefaults, type FloorLayoutRegion } from '../../api/client';
import { useI18n } from '../../context/I18nContext';
import { defaultLoadVisualSettings } from '../../utils/loadCellColors';
import { callOffLoadPercent, lineLoadPercent, type CapacityMachineTrend, type CapacityTrendBundle } from '../../utils/capacityTrends';
import FloorLayoutStage, { type FloorLayoutVizColorMode } from './FloorLayoutStage';

type Props = {
  yearFrom: number;
  yearTo: number;
  capacityMachines: CapacityMachineTrend[];
  callOffBundle?: CapacityTrendBundle | null;
  scenarioId?: number;
  useContractualVolumes?: boolean;
};

export default function DataVizFloorLayoutTab({
  yearFrom,
  yearTo,
  capacityMachines,
  callOffBundle,
  scenarioId,
  useContractualVolumes,
}: Props) {
  const { t, te } = useI18n();
  const [catalog, setCatalog] = useState<FloorLayoutCatalog | null>(null);
  const [versionId, setVersionId] = useState('');
  const [hasPdf, setHasPdf] = useState(false);
  const [regions, setRegions] = useState<FloorLayoutRegion[]>([]);
  const [defaults, setDefaults] = useState<FloorLayoutDefaults>({
    fillColor: '#2196f3',
    fillOpacity: 0.35,
    lineLabelFontSize: 20,
    lineLabelColor: '#111111',
    loadVisual: defaultLoadVisualSettings,
  });
  const [layoutYear, setLayoutYear] = useState(yearFrom);
  const [vizColorMode, setVizColorMode] = useState<FloorLayoutVizColorMode>('load');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const yearOptions = useMemo(() => {
    const out: number[] = [];
    for (let y = yearFrom; y <= yearTo; y++) out.push(y);
    return out;
  }, [yearFrom, yearTo]);

  useEffect(() => {
    setLayoutYear((y) => (y >= yearFrom && y <= yearTo ? y : yearFrom));
  }, [yearFrom, yearTo]);

  useEffect(() => {
    setLoading(true);
    api.admin.floorLayout
      .listVersions()
      .then((cat) => {
        setCatalog(cat);
        const id = cat.defaultVersionId || cat.versions[0]?.id || '';
        setVersionId(id);
      })
      .catch((e: Error) => setError(te(e.message)))
      .finally(() => setLoading(false));
  }, [te]);

  useEffect(() => {
    if (!versionId) return;
    setError(null);
    api.admin.floorLayout
      .get({ versionId })
      .then((data) => {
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
      })
      .catch((e: Error) => setError(te(e.message)));
  }, [versionId, te]);

  const versionOptions = useMemo(() => catalog?.versions ?? [], [catalog]);

  const resolveLineLoadPercent = useCallback(
    (machines: CapacityMachineTrend[], line: string, year: number) => {
      if (callOffBundle) return callOffLoadPercent(callOffBundle, year, { kind: 'line', line });
      return lineLoadPercent(machines, line, year);
    },
    [callOffBundle]
  );

  if (loading && !catalog) return <p>{t('common.loading')}</p>;

  if (!versionOptions.length) {
    return (
      <p style={{ color: '#666', maxWidth: 560 }}>
        {t('floorLayout.vizNoVersions')}{' '}
        <a href="/administracja/layout" style={{ color: 'var(--cap-green)' }}>
          {t('floorLayout.vizAdminLink')}
        </a>
      </p>
    );
  }

  return (
    <div style={{ background: 'white', borderRadius: 8, padding: '1rem', boxShadow: '0 1px 3px rgba(0,0,0,0.08)' }}>
      {error && <p style={{ color: '#c62828', marginTop: 0 }}>{error}</p>}
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 12, alignItems: 'center', marginBottom: '1rem' }}>
        <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
          {t('floorLayout.versionLabel')}
          <select value={versionId} onChange={(e) => setVersionId(e.target.value)} style={{ minWidth: 200, padding: 4 }}>
            {versionOptions.map((v) => (
              <option key={v.id} value={v.id}>
                {v.name}
                {catalog?.defaultVersionId === v.id ? ` (${t('floorLayout.defaultBadge')})` : ''}
                {!v.hasPdf ? ` — ${t('floorLayout.noPdfShort')}` : ''}
              </option>
            ))}
          </select>
        </label>
        <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
          {t('floorLayout.capacityYear')}
          <select value={layoutYear} onChange={(e) => setLayoutYear(Number(e.target.value))} style={{ minWidth: 88, padding: 4 }}>
            {yearOptions.map((y) => (
              <option key={y} value={y}>
                {y}
              </option>
            ))}
          </select>
        </label>
        <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
          {t('floorLayout.vizColorMode')}
          <select value={vizColorMode} onChange={(e) => setVizColorMode(e.target.value as FloorLayoutVizColorMode)} style={{ minWidth: 200, padding: 4 }}>
            <option value="custom">{t('floorLayout.vizColorCustom')}</option>
            <option value="load">{t('floorLayout.vizColorLoad')}</option>
          </select>
        </label>
        <span style={{ fontSize: 13, color: '#666' }}>{t('floorLayout.vizHoverHint')}</span>
      </div>
      <FloorLayoutStage
        mode="view"
        versionId={versionId}
        hasPdf={hasPdf}
        regions={regions}
        defaults={defaults}
        year={layoutYear}
        scenarioId={scenarioId}
        useContractualVolumes={useContractualVolumes}
        vizColorMode={vizColorMode}
        capacityMachines={capacityMachines}
        resolveLineLoadPercent={resolveLineLoadPercent}
      />
    </div>
  );
}