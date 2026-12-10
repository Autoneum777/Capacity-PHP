import { Fragment, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type AdminReportDef, type AdminReportsCatalog } from '../api/client';
import { useI18n } from '../context/I18nContext';

const STORAGE_KEY = 'capacity.adminReports.v1';

type SavedState = {
  ids: string[];
  projectStatuses: string[] | null;
  machineStatuses: string[] | null;
  mode: 'workbook' | 'zip';
};

function loadSaved(): SavedState {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (raw) {
      const p = JSON.parse(raw) as Partial<SavedState>;
      return {
        ids: Array.isArray(p.ids) ? p.ids.map(String) : [],
        projectStatuses: Array.isArray(p.projectStatuses) ? p.projectStatuses.map(String) : null,
        machineStatuses: Array.isArray(p.machineStatuses) ? p.machineStatuses.map(String) : null,
        mode: p.mode === 'zip' ? 'zip' : 'workbook',
      };
    }
  } catch {
    /* ignore */
  }
  return { ids: [], projectStatuses: null, machineStatuses: null, mode: 'workbook' };
}

const cardStyle: React.CSSProperties = {
  background: '#fff',
  borderRadius: 8,
  boxShadow: '0 1px 4px rgba(0,0,0,0.12)',
  padding: '1rem 1.25rem',
  marginBottom: '1rem',
};

const smallBtn: React.CSSProperties = {
  padding: '0.3rem 0.7rem',
  border: '1px solid #bbb',
  borderRadius: 4,
  background: '#fafafa',
  cursor: 'pointer',
  fontSize: 13,
};

export default function AdminReports() {
  const { t, te } = useI18n();
  const [catalog, setCatalog] = useState<AdminReportsCatalog | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [selected, setSelected] = useState<Set<string>>(() => new Set(loadSaved().ids));
  const [projectStatuses, setProjectStatuses] = useState<Set<string> | null>(() => {
    const s = loadSaved().projectStatuses;
    return s ? new Set(s) : null;
  });
  const [machineStatuses, setMachineStatuses] = useState<Set<string> | null>(() => {
    const s = loadSaved().machineStatuses;
    return s ? new Set(s) : null;
  });
  const [mode, setMode] = useState<'workbook' | 'zip'>(() => loadSaved().mode);

  useEffect(() => {
    let cancelled = false;
    api.admin.reports
      .getCatalog()
      .then((c) => {
        if (cancelled) return;
        setCatalog(c);
        setSelected((prev) => new Set([...prev].filter((id) => c.reports.some((r) => r.id === id))));
        setProjectStatuses(
          (prev) => prev ?? new Set(c.project_statuses.map((s) => s.code).filter((code) => code.toLowerCase() !== 'inactive'))
        );
        setMachineStatuses((prev) => prev ?? new Set(c.machine_statuses));
      })
      .catch((e) => !cancelled && setError(te(e?.message)))
      .finally(() => !cancelled && setLoading(false));
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    try {
      localStorage.setItem(
        STORAGE_KEY,
        JSON.stringify({
          ids: [...selected],
          projectStatuses: projectStatuses ? [...projectStatuses] : null,
          machineStatuses: machineStatuses ? [...machineStatuses] : null,
          mode,
        } satisfies SavedState)
      );
    } catch {
      /* ignore */
    }
  }, [selected, projectStatuses, machineStatuses, mode]);

  const trTitle = (r: AdminReportDef) => {
    const key = `adminReports.items.${r.id}.title`;
    const v = t(key);
    return v === key ? r.title : v;
  };
  const trDesc = (r: AdminReportDef) => {
    const key = `adminReports.items.${r.id}.desc`;
    const v = t(key);
    return v === key ? r.description : v;
  };
  const trGroup = (id: string, fallback: string) => {
    const key = `adminReports.groups.${id}`;
    const v = t(key);
    return v === key ? fallback : v;
  };

  const grouped = useMemo(() => {
    if (!catalog) return [];
    return catalog.groups
      .map((g) => ({ ...g, reports: catalog.reports.filter((r) => r.group === g.id) }))
      .filter((g) => g.reports.length > 0);
  }, [catalog]);

  const toggleOne = (id: string) =>
    setSelected((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });

  const setMany = (ids: string[], on: boolean) =>
    setSelected((prev) => {
      const next = new Set(prev);
      for (const id of ids) {
        if (on) next.add(id);
        else next.delete(id);
      }
      return next;
    });

  const toggleStatus = (setter: typeof setProjectStatuses, code: string) =>
    setter((prev) => {
      const next = new Set(prev ?? []);
      if (next.has(code)) next.delete(code);
      else next.add(code);
      return next;
    });

  const noStatus = !!catalog && ((projectStatuses?.size ?? 0) === 0 || (machineStatuses?.size ?? 0) === 0);
  const canDownload = selected.size > 0 && !busy && !noStatus;

  const download = async () => {
    if (!catalog) return;
    setBusy(true);
    setError('');
    try {
      const ids = catalog.reports.filter((r) => selected.has(r.id)).map((r) => r.id);
      const allProjects = catalog.project_statuses.every((s) => projectStatuses?.has(s.code));
      const allMachines = catalog.machine_statuses.every((s) => machineStatuses?.has(s));
      await api.admin.reports.download({
        ids,
        project_statuses: allProjects ? [] : [...(projectStatuses ?? [])],
        machine_statuses: allMachines ? [] : [...(machineStatuses ?? [])],
        mode,
      });
    } catch (e) {
      setError(te((e as Error)?.message));
    } finally {
      setBusy(false);
    }
  };

  if (loading) return <p>{t('common.loading')}</p>;

  return (
    <div style={{ maxWidth: 1100 }}>
      <p style={{ margin: '0 0 0.5rem' }}>
        <Link to="/administracja">← {t('admin.title')}</Link>
      </p>
      <h1 style={{ marginTop: 0 }}>{t('adminReports.title')}</h1>
      <p style={{ color: '#666', marginBottom: '1rem', maxWidth: 820 }}>{t('adminReports.intro')}</p>

      {error && (
        <div style={{ ...cardStyle, background: '#fdecea', color: '#b71c1c' }} role="alert">
          {error}
        </div>
      )}

      {catalog && (
        <>
          <div style={cardStyle}>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: '2rem' }}>
              <div>
                <strong>{t('adminReports.filterProjects')}</strong>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.9rem', marginTop: 6 }}>
                  {catalog.project_statuses.map((s) => (
                    <label key={s.code} style={{ display: 'flex', gap: 5, alignItems: 'center', cursor: 'pointer' }}>
                      <input
                        type="checkbox"
                        checked={projectStatuses?.has(s.code) ?? false}
                        onChange={() => toggleStatus(setProjectStatuses, s.code)}
                      />
                      {s.name || s.code}
                    </label>
                  ))}
                </div>
              </div>
              <div>
                <strong>{t('adminReports.filterMachines')}</strong>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.9rem', marginTop: 6 }}>
                  {catalog.machine_statuses.map((s) => (
                    <label key={s} style={{ display: 'flex', gap: 5, alignItems: 'center', cursor: 'pointer' }}>
                      <input type="checkbox" checked={machineStatuses?.has(s) ?? false} onChange={() => toggleStatus(setMachineStatuses, s)} />
                      {s}
                    </label>
                  ))}
                </div>
              </div>
              <div>
                <strong>{t('adminReports.format')}</strong>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 4, marginTop: 6 }}>
                  <label style={{ display: 'flex', gap: 5, alignItems: 'center', cursor: 'pointer' }}>
                    <input type="radio" name="report-mode" checked={mode === 'workbook'} onChange={() => setMode('workbook')} />
                    {t('adminReports.formatWorkbook')}
                  </label>
                  <label style={{ display: 'flex', gap: 5, alignItems: 'center', cursor: 'pointer' }}>
                    <input type="radio" name="report-mode" checked={mode === 'zip'} onChange={() => setMode('zip')} />
                    {t('adminReports.formatZip')}
                  </label>
                </div>
              </div>
            </div>
            {noStatus && <p style={{ color: '#b71c1c', margin: '0.75rem 0 0' }}>{t('adminReports.noStatus')}</p>}
          </div>

          <div style={{ ...cardStyle, padding: 0, overflowX: 'auto' }}>
            <div style={{ padding: '0.75rem 1.25rem', display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', borderBottom: '1px solid #eee' }}>
              <button type="button" style={smallBtn} onClick={() => setMany(catalog.reports.map((r) => r.id), true)}>
                {t('adminReports.selectAll')}
              </button>
              <button type="button" style={smallBtn} onClick={() => setMany(catalog.reports.map((r) => r.id), false)}>
                {t('adminReports.selectNone')}
              </button>
              <span style={{ color: '#666', fontSize: 14 }}>
                {t('adminReports.selectedCount', { count: selected.size, total: catalog.reports.length })}
              </span>
            </div>
            <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: 14 }}>
              <thead>
                <tr style={{ background: '#f5f5f5', textAlign: 'left' }}>
                  <th style={{ width: 44, padding: '0.5rem 0.75rem' }} />
                  <th style={{ padding: '0.5rem 0.75rem', minWidth: 240 }}>{t('adminReports.colReport')}</th>
                  <th style={{ padding: '0.5rem 0.75rem' }}>{t('adminReports.colDescription')}</th>
                  <th style={{ padding: '0.5rem 0.75rem', minWidth: 260 }}>{t('adminReports.colColumns')}</th>
                </tr>
              </thead>
              <tbody>
                {grouped.map((g) => {
                  const ids = g.reports.map((r) => r.id);
                  const count = ids.filter((id) => selected.has(id)).length;
                  return (
                    <Fragment key={g.id}>
                      <tr style={{ background: '#eef3d6' }}>
                        <td style={{ padding: '0.45rem 0.75rem' }}>
                          <input
                            type="checkbox"
                            aria-label={trGroup(g.id, g.label)}
                            checked={count === ids.length}
                            ref={(el) => {
                              if (el) el.indeterminate = count > 0 && count < ids.length;
                            }}
                            onChange={(e) => setMany(ids, e.target.checked)}
                          />
                        </td>
                        <td colSpan={3} style={{ padding: '0.45rem 0.75rem', fontWeight: 700 }}>
                          {trGroup(g.id, g.label)}{' '}
                          <span style={{ fontWeight: 400, color: '#666' }}>
                            ({count}/{ids.length})
                          </span>
                        </td>
                      </tr>
                      {g.reports.map((r) => (
                        <tr
                          key={r.id}
                          onClick={() => toggleOne(r.id)}
                          style={{ borderTop: '1px solid #eee', cursor: 'pointer', background: selected.has(r.id) ? '#fbfdf0' : undefined }}
                        >
                          <td style={{ padding: '0.5rem 0.75rem', verticalAlign: 'top' }} onClick={(e) => e.stopPropagation()}>
                            <input type="checkbox" checked={selected.has(r.id)} onChange={() => toggleOne(r.id)} />
                          </td>
                          <td style={{ padding: '0.5rem 0.75rem', verticalAlign: 'top', fontWeight: 600 }}>{trTitle(r)}</td>
                          <td style={{ padding: '0.5rem 0.75rem', verticalAlign: 'top', color: '#444' }}>{trDesc(r)}</td>
                          <td style={{ padding: '0.5rem 0.75rem', verticalAlign: 'top', color: '#777', fontSize: 12 }}>{r.columns.join(' · ')}</td>
                        </tr>
                      ))}
                    </Fragment>
                  );
                })}
              </tbody>
            </table>
          </div>

          <div style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
            <button
              type="button"
              onClick={download}
              disabled={!canDownload}
              style={{
                padding: '0.6rem 1.4rem',
                border: 'none',
                borderRadius: 4,
                background: canDownload ? '#2e7d32' : '#bbb',
                color: '#fff',
                fontWeight: 600,
                cursor: canDownload ? 'pointer' : 'not-allowed',
              }}
            >
              {busy ? t('adminReports.generating') : t('adminReports.download', { count: selected.size })}
            </button>
            {selected.size === 0 && <span style={{ color: '#666' }}>{t('adminReports.pickAtLeastOne')}</span>}
          </div>
          <p style={{ color: '#777', fontSize: 13, marginTop: '0.75rem' }}>{t('adminReports.note')}</p>
        </>
      )}
    </div>
  );
}
