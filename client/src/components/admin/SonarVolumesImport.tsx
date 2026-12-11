import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type SonarVolumesConfig, type SonarVolumesRunResult } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useI18n } from '../../context/I18nContext';
import SonarMultiProjectDialog, { type SonarYearSelection } from './SonarMultiProjectDialog';

const selectionToObject = (selection: SonarYearSelection): Record<number, number[]> => {
  const out: Record<number, number[]> = {};
  selection.forEach((years, partId) => {
    if (years.size > 0) out[partId] = Array.from(years);
  });
  return out;
};

const cardStyle = {
  background: 'white',
  borderRadius: 8,
  padding: '1rem',
  boxShadow: '0 1px 3px rgba(0,0,0,0.1)',
  maxWidth: 760,
  marginBottom: '1rem',
} as const;

const inputStyle = { display: 'block', marginTop: 4, width: '100%', padding: 6, boxSizing: 'border-box' } as const;
const warnStyle = { margin: '4px 0', fontSize: 13, color: '#b26a00', lineHeight: 1.45 } as const;

const EMPTY_CONFIG: SonarVolumesConfig = {
  sheet: '',
  header_row: 0,
  code_column: '',
  year_column: '',
  volume_column: '',
  status_column: '',
  name_column: '',
  part_no_column: '',
  sap_column: '',
  statuses: [],
  project_statuses: ['active', 'RFQ'],
};

const fmt = (value: number) => value.toLocaleString(undefined, { maximumFractionDigits: 2 });

export default function SonarVolumesImport() {
  const { t, te } = useI18n();
  const { hasPermission } = useAuth();
  const [lastBatch, setLastBatch] = useState<string | null>(null);
  const [cfg, setCfg] = useState<SonarVolumesConfig>(EMPTY_CONFIG);
  const [loaded, setLoaded] = useState(false);
  const [saving, setSaving] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [fileKey, setFileKey] = useState(0);
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState<null | 'preview' | 'import'>(null);
  const [result, setResult] = useState<SonarVolumesRunResult | null>(null);
  const [knownStatuses, setKnownStatuses] = useState<Record<string, number> | null>(null);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [ackPlant, setAckPlant] = useState(false);
  const [scanning, setScanning] = useState(false);
  const [hasStatusColumn, setHasStatusColumn] = useState(false);
  const [reporting, setReporting] = useState(false);
  const [multiDownloading, setMultiDownloading] = useState(false);
  const [selectedParts, setSelectedParts] = useState<SonarYearSelection>(new Map());
  const [diffDownloading, setDiffDownloading] = useState(false);
  const [multiDialogOpen, setMultiDialogOpen] = useState(false);
  const [multiAutoOpened, setMultiAutoOpened] = useState(false);
  useEffect(() => {
    api.admin.sonarVolumes
      .getConfig()
      .then((r) => setCfg(r.config))
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setLoaded(true));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const patch = (changes: Partial<SonarVolumesConfig>) => {
    setCfg((prev) => ({ ...prev, ...changes }));
    setResult(null);
  };

  const setSelectedStatuses = (statuses: string[]) => {
    setCfg((prev) => ({ ...prev, statuses }));
    setResult(null);
  };

  const toggleFileStatus = (status: string) => {
    setSelectedStatuses(cfg.statuses.includes(status) ? cfg.statuses.filter((s) => s !== status) : [...cfg.statuses, status]);
  };

  const onFileChosen = (chosen: File | null) => {
    setFile(chosen);
    setSelectedParts(new Map());
    setMultiAutoOpened(false);
    setMultiDialogOpen(false);
    setResult(null);
    setKnownStatuses(null);
    setHasStatusColumn(false);
    setCfg((prev) => ({ ...prev, statuses: [] }));
    setError('');
    setMessage('');
    if (!chosen) return;
    setScanning(true);
    api.admin.sonarVolumes
      .scan(chosen, { ...cfg, statuses: [] })
      .then((r) => {
        setKnownStatuses(r.file.statuses);
        setHasStatusColumn(!!r.file.columns?.status);
      })
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setScanning(false));
  };

  const downloadReport = () => {
    if (!file) return;
    setReporting(true);
    setError('');
    api.admin.sonarVolumes
      .downloadReport(file, cfg)
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setReporting(false));
  };

  const downloadMultiProject = () => {
    setMultiDownloading(true);
    setError('');
    api.admin.sonarVolumes
      .downloadMultiProjectList()
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setMultiDownloading(false));
  };

  const statusSelectionMissing = hasStatusColumn && cfg.statuses.length === 0;

  const saveConfig = () => {
    setSaving(true);
    setError('');
    setMessage('');
    api.admin.sonarVolumes
      .saveConfig(cfg)
      .then((r) => {
        setCfg(r.config);
        setMessage(t('adminSettingsExtra.sonarVolCfgSaved'));
      })
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setSaving(false));
  };

  const downloadDiffPreview = () => {
    if (!file) return;
    setDiffDownloading(true);
    setError('');
    api.admin.sonarVolumes
      .downloadDiffPreview(file, cfg, selectionToObject(selectedParts))
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')))
      .finally(() => setDiffDownloading(false));
  };

  const downloadSavedDiff = (name: string) => {
    setError('');
    api.admin.sonarVolumes
      .downloadSavedDiffReport(name)
      .catch((e: any) => setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed')));
  };

  const run = (dryRun: boolean, selectionOverride?: SonarYearSelection) => {
    const selection = selectionOverride ?? selectedParts;
    if (!file) {
      setError(t('adminSettingsExtra.sonarVolFileRequired'));
      return;
    }
    if (statusSelectionMissing) {
      setError(t('adminSettingsExtra.sonarVolStatusesRequired'));
      return;
    }
    const phrase = confirm.trim();
    if (!dryRun) {
      if (phrase !== t('adminSettingsExtra.confirmImportSonarVolumes')) {
        setError(t('adminSettingsExtra.sonarVolConfirmRequired'));
        return;
      }
      if (!result) {
        setError(t('adminSettingsExtra.sonarVolPreviewFirst'));
        return;
      }
      const unselected = result.summary.multi_project_unselected;
      const text =
        t('adminSettingsExtra.sonarVolImportConfirm', {
          parts: result.summary.parts_to_update,
          year: result.summary.current_year,
        }) +
        (unselected > 0 ? '\n\n' + t('adminSettingsExtra.sonarVolImportUnselected', { n: unselected }) : '') +
        (result.summary.eop_extended_projects > 0
          ? '\n\n' + t('adminSettingsExtra.sonarVolImportEop', { n: result.summary.eop_extended_projects })
          : '');
      if (!window.confirm(text)) return;
    }
    setBusy(dryRun ? 'preview' : 'import');
    setError('');
    setMessage('');
    if (!dryRun) setLastBatch(null);
    api.admin.sonarVolumes
      .run(file, {
        config: cfg,
        dryRun,
        confirm: phrase,
        partSelection: selectionToObject(selection),
      })
      .then((r) => {
        setResult(r);
        if (dryRun && r.multi_project.length > 0 && !multiAutoOpened) {
          setMultiAutoOpened(true);
          setMultiDialogOpen(true);
        }
        if (!dryRun) {
          setSelectedParts(new Map());
          setMultiAutoOpened(false);
          const parts = [t('adminSettingsExtra.sonarVolDone', { parts: r.parts_updated ?? 0 })];
          if (r.backup_file) parts.push(t('adminSettingsExtra.backupFileNote', { file: r.backup_file }));
          if (r.diff_report_file) {
            parts.push(t('adminSettingsExtra.sonarVolDiffSaved', { file: r.diff_report_file }));
            downloadSavedDiff(r.diff_report_file);
          }
          if (r.auto_scenario) {
            parts.push(t('scenarioCompare.sonarAutoCreated', { name: r.auto_scenario.name }));
          }
          if (r.saved_reports && r.saved_reports.length > 0) {
            parts.push(t('scenarioCompare.sonarReportsSaved', { count: r.saved_reports.length }));
          }
          if (r.report_errors && r.report_errors.length > 0) {
            parts.push(t('scenarioCompare.sonarReportsFailed', { errors: r.report_errors.join('; ') }));
          }
          setMessage(parts.join(' '));
          setLastBatch(r.batch ?? null);
          setConfirm('');
          setFile(null);
          setKnownStatuses(null);
          setHasStatusColumn(false);
          setCfg((prev) => ({ ...prev, statuses: [] }));
          setFileKey((k) => k + 1);
        }
      })
      .catch((e: any) => {
        if (dryRun) setResult(null);
        setError(te(e?.message) || t('adminSettingsExtra.sonarVolFailed'));
      })
      .finally(() => setBusy(null));
  };

  const yearKeys = result ? Object.keys(result.file.years) : [];
  const totalKeys = result ? Object.keys(result.year_totals) : [];

  return (
    <div style={cardStyle}>
      <h3 style={{ margin: '0 0 10px' }}>{t('adminSettingsExtra.sonarVolTitle')}</h3>
      <p style={{ margin: '0 0 12px', fontSize: 14, color: '#555', lineHeight: 1.5 }}>
        {t('adminSettingsExtra.sonarVolIntro')}
      </p>

      <details style={{ marginBottom: 12 }} open={false}>
        <summary style={{ cursor: 'pointer', fontSize: 14, fontWeight: 600 }}>
          {t('adminSettingsExtra.sonarVolCfgTitle')}
        </summary>
        <p style={{ margin: '8px 0', fontSize: 13, color: '#555', lineHeight: 1.45 }}>
          {t('adminSettingsExtra.sonarVolColsHint')}
        </p>
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))', gap: 10 }}>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolSheet')}
            <input style={inputStyle} value={cfg.sheet} onChange={(e) => patch({ sheet: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolHeaderRow')}
            <input
              style={inputStyle}
              type="number"
              min={0}
              value={cfg.header_row}
              onChange={(e) => patch({ header_row: Math.max(0, Number(e.target.value) || 0) })}
              disabled={!loaded}
            />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolCodeCol')}
            <input style={inputStyle} value={cfg.code_column} onChange={(e) => patch({ code_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolYearCol')}
            <input style={inputStyle} value={cfg.year_column} onChange={(e) => patch({ year_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolVolumeCol')}
            <input style={inputStyle} value={cfg.volume_column} onChange={(e) => patch({ volume_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolStatusCol')}
            <input style={inputStyle} value={cfg.status_column} onChange={(e) => patch({ status_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolNameCol')}
            <input style={inputStyle} value={cfg.name_column} onChange={(e) => patch({ name_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolPartNoCol')}
            <input style={inputStyle} value={cfg.part_no_column} onChange={(e) => patch({ part_no_column: e.target.value })} disabled={!loaded} />
          </label>
          <label style={{ fontSize: 13 }}>
            {t('adminSettingsExtra.sonarVolSapCol')}
            <input style={inputStyle} value={cfg.sap_column} onChange={(e) => patch({ sap_column: e.target.value })} disabled={!loaded} />
          </label>
        </div>
        <p style={{ margin: '12px 0 0', fontSize: 13, color: '#555', lineHeight: 1.45 }}>
          {t('adminSettingsExtra.sonarVolSkipInactive')}
        </p>
        <button
          type="button"
          onClick={saveConfig}
          disabled={saving || !loaded}
          style={{ marginTop: 12, padding: '0.45rem 1rem', background: '#2e7d32', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {saving ? t('common.saving') : t('adminSettingsExtra.sonarVolSaveCfg')}
        </button>
      </details>

      <div
        style={{
          background: '#fff3e0',
          border: '1px solid #ffb74d',
          borderRadius: 6,
          padding: '10px 12px',
          marginBottom: 10,
          fontSize: 14,
          lineHeight: 1.5,
        }}
      >
        <strong>{t('adminSettingsExtra.sonarVolPlantNoticeTitle')}</strong>
        <div>{t('adminSettingsExtra.sonarVolPlantNotice')}</div>
        <label style={{ display: 'block', marginTop: 8 }}>
          <input type="checkbox" checked={ackPlant} onChange={(e) => setAckPlant(e.target.checked)} />{' '}
          {t('adminSettingsExtra.sonarVolPlantAck')}
        </label>
      </div>

      <label style={{ display: 'block', marginBottom: 10, fontSize: 14 }}>
        {t('adminSettingsExtra.xlsxFile')}{' '}
        <input
          key={fileKey}
          type="file"
          accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
          disabled={!ackPlant}
          onChange={(e) => onFileChosen(e.target.files?.[0] ?? null)}
          style={{ marginLeft: 8 }}
        />
        {scanning ? <span style={{ marginLeft: 8, color: '#666' }}>{t('adminSettingsExtra.sonarVolScanning')}</span> : null}
      </label>

      {knownStatuses && hasStatusColumn ? (
        <div style={{ marginBottom: 12, fontSize: 13, border: '1px solid #90caf9', background: '#e3f2fd', borderRadius: 6, padding: '10px 12px' }}>
          <div style={{ fontWeight: 600 }}>{t('adminSettingsExtra.sonarVolFileStatuses')}</div>
          <div style={{ color: '#555', marginBottom: 4 }}>{t('adminSettingsExtra.sonarVolFileStatusesHint')}</div>
          {Object.keys(knownStatuses).map((status) => (
            <label key={status} style={{ display: 'block' }}>
              <input type="checkbox" checked={cfg.statuses.includes(status)} onChange={() => toggleFileStatus(status)} />{' '}
              {status || '—'} ({knownStatuses[status]})
            </label>
          ))}
          <div style={{ marginTop: 6 }}>
            <button type="button" onClick={() => setSelectedStatuses(Object.keys(knownStatuses))} style={{ marginRight: 8 }}>
              {t('adminSettingsExtra.sonarVolSelectAll')}
            </button>
            <button type="button" onClick={() => setSelectedStatuses([])}>
              {t('adminSettingsExtra.sonarVolSelectNone')}
            </button>
          </div>
        </div>
      ) : null}

      <div style={{ marginBottom: 12, display: 'flex', flexWrap: 'wrap', gap: 8 }}>
        <button
          type="button"
          onClick={() => run(true)}
          disabled={busy !== null || scanning || !file || statusSelectionMissing}
          style={{ padding: '0.5rem 1rem', background: '#455a64', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {busy === 'preview' ? t('adminSettingsExtra.sonarVolChecking') : t('adminSettingsExtra.sonarVolPreview')}
        </button>
        <button
          type="button"
          onClick={downloadReport}
          disabled={reporting || scanning || !file || statusSelectionMissing}
          style={{ padding: '0.5rem 1rem', background: '#6a1b9a', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {reporting ? t('adminSettingsExtra.downloading') : t('adminSettingsExtra.sonarVolDownloadReport')}
        </button>
        <button
          type="button"
          onClick={downloadMultiProject}
          disabled={multiDownloading}
          style={{ padding: '0.5rem 1rem', background: '#2e7d32', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {multiDownloading ? t('adminSettingsExtra.downloading') : t('adminSettingsExtra.sonarVolDownloadMulti')}
        </button>
        <button
          type="button"
          onClick={downloadDiffPreview}
          disabled={diffDownloading || scanning || !file || statusSelectionMissing || !result}
          style={{ padding: '0.5rem 1rem', background: '#00838f', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {diffDownloading ? t('adminSettingsExtra.downloading') : t('adminSettingsExtra.sonarVolDownloadDiff')}
        </button>
      </div>

      {error ? <p style={{ color: '#c62828', fontSize: 14 }}>{error}</p> : null}
      {message ? <p style={{ color: '#2e7d32', fontSize: 14 }}>{message}</p> : null}
      {lastBatch && hasPermission('admin_attachments.view') ? (
        <p style={{ margin: '0 0 12px' }}>
          <Link
            to={`/administracja/zalaczniki#sonar-batch-${lastBatch}`}
            style={{
              display: 'inline-block',
              padding: '0.5rem 1rem',
              background: '#00838f',
              color: 'white',
              borderRadius: 4,
              textDecoration: 'none',
              fontSize: 14,
            }}
          >
            {t('scenarioCompare.openAttachments')}
          </Link>
        </p>
      ) : null}

      {result ? (
        <div style={{ border: '1px solid #e0e0e0', borderRadius: 6, padding: '10px 12px', marginBottom: 12, fontSize: 13, lineHeight: 1.5 }}>
          <div style={{ fontWeight: 600, marginBottom: 6 }}>
            {result.dry_run ? t('adminSettingsExtra.sonarVolPreviewTitle') : t('adminSettingsExtra.sonarVolResultTitle')}
          </div>
          <div>
            {t('adminSettingsExtra.sonarVolFileLine', {
              sheet: result.file.sheet,
              row: result.file.header_row,
              used: result.file.rows_used,
              total: result.file.rows_total,
              codes: result.file.codes,
              from: yearKeys[0] ?? '—',
              to: yearKeys[yearKeys.length - 1] ?? '—',
            })}
          </div>
          <div>
            {t('adminSettingsExtra.sonarVolMatchedLine', {
              total: result.summary.designations_with_sonar,
              matched: result.summary.designations_matched,
              noData: result.summary.designations_no_data,
              partial: result.summary.designations_partial,
            })}
          </div>
          <div>
            {t('adminSettingsExtra.sonarVolPartsLine', {
              parts: result.summary.parts_to_update,
              year: result.summary.current_year,
              del: result.summary.rows_to_delete,
              ins: result.summary.rows_to_insert,
              skipped: result.summary.parts_skipped_project_status,
            })}
          </div>
          <div>
            {t('adminSettingsExtra.sonarVolDiffLine', {
              changed: result.summary.parts_changed,
              zeroed: result.summary.parts_zeroed,
              eop: result.summary.eop_extended_projects,
            })}
          </div>
          {result.diff_report_file ? (
            <div>
              <button type="button" onClick={() => downloadSavedDiff(result.diff_report_file as string)}>
                {t('adminSettingsExtra.sonarVolDiffDownloadSaved')}
              </button>
            </div>
          ) : null}
          <div>
            {t('adminSettingsExtra.sonarVolMismatchLine', {
              dbTotal: result.summary.db_unmatched,
              noCode: result.summary.designations_without_code,
              fileTotal: result.summary.file_codes_unassigned,
              fileAll: result.summary.file_codes_all,
            })}
          </div>

          {totalKeys.length > 0 ? (
            <div style={{ marginTop: 8 }}>
              <div style={{ fontWeight: 600 }}>{t('adminSettingsExtra.sonarVolYearTotals')}</div>
              <div style={{ overflowX: 'auto' }}>
                <table style={{ borderCollapse: 'collapse', fontSize: 12 }}>
                  <thead>
                    <tr>
                      {totalKeys.map((y) => (
                        <th key={y} style={{ padding: '2px 8px', borderBottom: '1px solid #ccc', textAlign: 'right' }}>{y}</th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      {totalKeys.map((y) => (
                        <td key={y} style={{ padding: '2px 8px', textAlign: 'right' }}>{fmt(result.year_totals[y])}</td>
                      ))}
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          ) : null}

          <div style={{ marginTop: 8 }}>
            {result.file.pairs_with_many_rows > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnMany', {
                  n: result.file.pairs_with_many_rows,
                  max: result.file.max_rows_per_pair,
                })}
              </p>
            ) : null}
            {result.file.rows_filtered_status > 0 ? (
              <p style={warnStyle}>{t('adminSettingsExtra.sonarVolWarnFiltered', { n: result.file.rows_filtered_status })}</p>
            ) : null}
            {result.file.rows_invalid > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnInvalid', { n: result.file.rows_invalid })}{' '}
                {result.file.invalid_examples.slice(0, 3).join('; ')}
              </p>
            ) : null}
            {result.no_data.length > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnNoData')}{' '}
                {result.no_data.slice(0, 8).map((d) => `${d.label} [${d.codes.join(', ')}]`).join('; ')}
                {result.summary.designations_no_data > 8 ? '…' : ''}
              </p>
            ) : null}
            {result.partial.length > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnPartial')}{' '}
                {result.partial.slice(0, 8).map((d) => `${d.label} [${d.missing_codes.join(', ')}]`).join('; ')}
                {result.summary.designations_partial > 8 ? '…' : ''}
              </p>
            ) : null}
            {result.multi_project.length > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnMulti', { n: result.summary.multi_project_designations })}{' '}
                {t('adminSettingsExtra.sonarVolMultiUnselected', { n: result.summary.multi_project_unselected })}{' '}
                <button type="button" onClick={() => setMultiDialogOpen(true)}>
                  {t('adminSettingsExtra.sonarVolMultiOpen')}
                </button>
              </p>
            ) : null}
            {result.summary.eop_extended_projects > 0 ? (
              <div style={{ margin: '4px 0', fontSize: 13, lineHeight: 1.45 }}>
                <strong>{t('adminSettingsExtra.sonarVolRangeUpdates', { n: result.summary.eop_extended_projects })}</strong>
                {result.project_updates.slice(0, 15).map((u) => (
                  <div key={u.project_id}>
                    {u.project} — EOP {u.old_eop} → {u.new_eop}
                  </div>
                ))}
                {result.project_updates.length > 15 ? '…' : null}
              </div>
            ) : null}
            {result.summary.years_before_sop > 0 ? (
              <p style={warnStyle}>{t('adminSettingsExtra.sonarVolWarnBeforeSop', { n: result.summary.years_before_sop })}</p>
            ) : null}
            {result.without_parts.length > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnNoParts', { n: result.summary.designations_without_parts })}
              </p>
            ) : null}
            {result.missing_share.length > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnMissingShare', { n: result.summary.designations_missing_share })}
              </p>
            ) : null}
            {result.summary.parts_skipped_project_status > 0 ? (
              <p style={warnStyle}>
                {t('adminSettingsExtra.sonarVolWarnSkippedProjects', { n: result.summary.parts_skipped_project_status })}
              </p>
            ) : null}
          </div>

          {result.samples.length > 0 ? (
            <details style={{ marginTop: 8 }}>
              <summary style={{ cursor: 'pointer', fontWeight: 600 }}>{t('adminSettingsExtra.sonarVolSamples')}</summary>
              {result.samples.slice(0, 10).map((s, i) => (
                <div key={i} style={{ margin: '6px 0' }}>
                  <div>
                    <strong>{s.label}</strong> — {s.slots.map((x) => `${x.code}${x.share != null ? ` × ${x.share}%` : ''}${x.found ? '' : ' ✗'}`).join(' + ')}
                    {s.projects.length > 0 ? ` (${s.projects.join(', ')})` : ''}
                  </div>
                  <div style={{ color: '#555' }}>
                    {Object.entries(s.years).map(([y, v]) => `${y}: ${fmt(v)}`).join(' · ')}
                  </div>
                </div>
              ))}
            </details>
          ) : null}
        </div>
      ) : null}

      <label style={{ display: 'block', marginBottom: 12, fontSize: 14 }}>
        {t('adminSettingsExtra.machinesImportConfirmLabel')}{' '}
        <code style={{ background: '#f5f5f5', padding: '2px 6px', borderRadius: 4 }}>
          {t('adminSettingsExtra.confirmImportSonarVolumes')}
        </code>
        <input
          type="text"
          value={confirm}
          onChange={(e) => setConfirm(e.target.value)}
          style={{ display: 'block', marginTop: 6, width: '100%', maxWidth: 280, padding: 6 }}
          autoComplete="off"
        />
      </label>
      <button
        type="button"
        onClick={() => run(false)}
        disabled={busy !== null || !file || !result || result.summary.parts_to_update === 0}
        style={{ padding: '0.5rem 1rem', background: '#1565c0', color: 'white', border: 'none', borderRadius: 4 }}
      >
        {busy === 'import' ? t('adminSettingsExtra.importing') : t('adminSettingsExtra.sonarVolImport')}
      </button>

      {multiDialogOpen && result && result.multi_project.length > 0 ? (
        <SonarMultiProjectDialog
          details={result.multi_project}
          currentYear={result.summary.current_year}
          selected={selectedParts}
          onChange={setSelectedParts}
          onClose={() => setMultiDialogOpen(false)}
          onApply={() => {
            setMultiDialogOpen(false);
            run(true, selectedParts);
          }}
        />
      ) : null}

    </div>
  );
}
