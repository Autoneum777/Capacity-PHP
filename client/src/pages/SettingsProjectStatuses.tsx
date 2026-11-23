import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type ProjectStatusRow } from '../api/client';
import { confirmDelete } from '../confirmDelete';
import { useI18n } from '../context/I18nContext';
import {
  DEFAULT_CHART_COLOR_CONTRACT,
  DEFAULT_CHART_COLOR_PROD,
  projectStatusColor,
  reloadProjectStatuses,
} from '../utils/projectStatuses';

const HEX_COLOR = /^#[0-9A-Fa-f]{6}$/;
const hexOr = (value: string | undefined, fallback: string) => (HEX_COLOR.test(value ?? '') ? (value as string) : fallback);

export default function SettingsProjectStatuses() {
  const { t, te } = useI18n();
  const [rows, setRows] = useState<ProjectStatusRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [newName, setNewName] = useState('');
  const [newDefault, setNewDefault] = useState(false);
  const [editRow, setEditRow] = useState<ProjectStatusRow | null>(null);
  const [editName, setEditName] = useState('');
  const [editDefault, setEditDefault] = useState(false);
  const [editBadgeLabel, setEditBadgeLabel] = useState('');
  const [editBadgeColor, setEditBadgeColor] = useState('#A4C400');
  const [editBadgePosition, setEditBadgePosition] = useState('top-right');
  const [editChartProd, setEditChartProd] = useState(DEFAULT_CHART_COLOR_PROD);
  const [editChartContract, setEditChartContract] = useState(DEFAULT_CHART_COLOR_CONTRACT);
  const [busy, setBusy] = useState(false);

  const systemLabel = (row: ProjectStatusRow): string => {
    if (row.code === 'active') return t('common.active');
    if (row.code === 'inactive') return t('common.inactive');
    if (row.code === 'RFQ') return t('common.rfq');
    return row.name;
  };

  const load = () => {
    setError(null);
    return api.settings.projectStatuses
      .list()
      .then(setRows)
      .catch((e) => setError(te(e.message) || t('projectStatuses.loadError')));
  };

  useEffect(() => {
    setLoading(true);
    load().finally(() => setLoading(false));
  }, []);

  const afterChange = () => reloadProjectStatuses();

  const addStatus = () => {
    const name = newName.trim();
    if (!name) return;
    setBusy(true);
    setError(null);
    api.settings.projectStatuses
      .create({ name, default_in_calculator: newDefault })
      .then(() => {
        setNewName('');
        setNewDefault(false);
        return load();
      })
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.addFailed')))
      .finally(() => setBusy(false));
  };

  const openEdit = (row: ProjectStatusRow) => {
    setEditRow(row);
    setEditName(row.is_system ? systemLabel(row) : row.name);
    setEditDefault(row.default_in_calculator === 1);
    setEditBadgeLabel(row.badge_label ?? '');
    setEditBadgeColor(/^#[0-9A-Fa-f]{6}$/.test(row.badge_color ?? '') ? row.badge_color : '#A4C400');
    setEditBadgePosition(row.badge_position || 'top-right');
    setEditChartProd(hexOr(row.chart_color_prod, DEFAULT_CHART_COLOR_PROD));
    setEditChartContract(hexOr(row.chart_color_contract, DEFAULT_CHART_COLOR_CONTRACT));
  };

  const saveEdit = () => {
    if (!editRow) return;
    const name = editName.trim();
    if (!name) return;
    setBusy(true);
    setError(null);
    api.settings.projectStatuses
      .update(editRow.id, {
        name,
        default_in_calculator: editDefault,
        badge_label: editBadgeLabel,
        badge_color: editBadgeColor,
        badge_position: editBadgePosition,
        chart_color_prod: editChartProd,
        chart_color_contract: editChartContract,
      })
      .then(() => {
        setEditRow(null);
        return load();
      })
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.saveFailed')))
      .finally(() => setBusy(false));
  };

  const toggleDefault = (row: ProjectStatusRow) => {
    setError(null);
    api.settings.projectStatuses
      .update(row.id, { default_in_calculator: row.default_in_calculator !== 1 })
      .then(() => load())
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.saveFailed')));
  };

  const badgePositions = [
    ['top-left', t('projectStatuses.posTopLeft')],
    ['top-right', t('projectStatuses.posTopRight')],
    ['bottom-left', t('projectStatuses.posBottomLeft')],
    ['bottom-right', t('projectStatuses.posBottomRight')],
  ] as const;

  const saveBadge = (
    row: ProjectStatusRow,
    patch: {
      badge_label?: string;
      badge_color?: string;
      badge_position?: string;
      chart_color_prod?: string;
      chart_color_contract?: string;
    }
  ) => {
    setError(null);
    api.settings.projectStatuses
      .update(row.id, patch)
      .then((updated) => setRows((prev) => prev.map((item) => (item.id === updated.id ? { ...item, ...updated } : item))))
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.saveFailed')));
  };

  const move = (row: ProjectStatusRow, direction: 'up' | 'down') => {
    setError(null);
    api.settings.projectStatuses
      .move(row.id, direction)
      .then(setRows)
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.saveFailed')));
  };

  const remove = (row: ProjectStatusRow) => {
    if (!confirmDelete(t('projectStatuses.deleteConfirm', { name: row.name }))) return;
    setError(null);
    api.settings.projectStatuses
      .delete(row.id)
      .then(() => load())
      .then(afterChange)
      .catch((e) => setError(te(e.message) || t('projectStatuses.deleteFailed')));
  };

  if (loading) return <p>{t('common.loading')}</p>;

  const btn = (background: string) => ({
    padding: '0.25rem 0.5rem',
    background,
    color: 'white',
    border: 'none',
    borderRadius: 4,
    cursor: 'pointer',
  });

  return (
    <div>
      <div style={{ marginBottom: '1rem' }}>
        <Link to="/administracja/ustawienia-bazy" style={{ color: 'var(--cap-green)' }}>{t('settings.backDatabase')}</Link>
      </div>
      <h1 style={{ marginTop: 0 }}>{t('settings.projectStatuses')}</h1>
      <p style={{ color: '#666', marginBottom: '0.5rem', maxWidth: 900 }}>{t('projectStatuses.intro')}</p>
      <p style={{ color: '#666', marginBottom: '1rem', maxWidth: 900 }}>{t('projectStatuses.badgeHint')}</p>

      {error && <p style={{ color: 'var(--cap-red)', marginBottom: 8 }}>{error}</p>}

      <div style={{ display: 'flex', gap: 12, marginBottom: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
        <label style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
          <span style={{ fontSize: 13 }}>{t('projectStatuses.statusName')}</span>
          <input
            type="text"
            placeholder={t('projectStatuses.statusNamePlaceholder')}
            value={newName}
            onChange={(e) => setNewName(e.target.value)}
            onKeyDown={(e) => e.key === 'Enter' && addStatus()}
            style={{ padding: '0.5rem', width: 220 }}
          />
        </label>
        <label style={{ display: 'flex', alignItems: 'center', gap: 6, paddingBottom: 8 }} title={t('projectStatuses.defaultInCalculatorHint')}>
          <input type="checkbox" checked={newDefault} onChange={(e) => setNewDefault(e.target.checked)} />
          <span style={{ fontSize: 13 }}>{t('projectStatuses.defaultInCalculator')}</span>
        </label>
        <button
          type="button"
          onClick={addStatus}
          disabled={busy || !newName.trim()}
          style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {t('projectStatuses.addStatus')}
        </button>
      </div>

      <table style={{ width: '100%', borderCollapse: 'collapse', background: 'white', boxShadow: '0 1px 3px rgba(0,0,0,0.1)' }}>
        <thead>
          <tr style={{ background: '#f5f5f5', textAlign: 'left' }}>
            <th style={{ padding: '0.75rem', width: 110 }}>{t('projectStatuses.orderCol')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.nameCol')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.typeCol')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.defaultCol')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.badgeLabel')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.chartColorsCol')}</th>
            <th style={{ padding: '0.75rem' }}>{t('projectStatuses.projectsCol')}</th>
            <th style={{ padding: '0.75rem', width: 180 }}>{t('commonExtra.actions')}</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row, index) => (
            <tr key={row.id} style={{ borderTop: '1px solid #eee' }}>
              <td style={{ padding: '0.75rem', whiteSpace: 'nowrap' }}>
                <button
                  type="button"
                  disabled={index === 0}
                  onClick={() => move(row, 'up')}
                  title={t('projectStatuses.moveUp')}
                  aria-label={t('projectStatuses.moveUp')}
                  style={{ ...btn('#607d8b'), marginRight: 4, opacity: index === 0 ? 0.4 : 1 }}
                >
                  ▲
                </button>
                <button
                  type="button"
                  disabled={index === rows.length - 1}
                  onClick={() => move(row, 'down')}
                  title={t('projectStatuses.moveDown')}
                  aria-label={t('projectStatuses.moveDown')}
                  style={{ ...btn('#607d8b'), opacity: index === rows.length - 1 ? 0.4 : 1 }}
                >
                  ▼
                </button>
                <span style={{ marginLeft: 8, color: '#888' }}>{index + 1}</span>
              </td>
              <td style={{ padding: '0.75rem' }}>
                <span
                  style={{
                    display: 'inline-block',
                    width: 10,
                    height: 10,
                    borderRadius: '50%',
                    background: projectStatusColor(row.code),
                    marginRight: 8,
                  }}
                />
                {row.is_system ? systemLabel(row) : row.name}
              </td>
              <td style={{ padding: '0.75rem', color: '#666' }}>
                {row.is_system ? t('projectStatuses.systemBadge') : t('projectStatuses.customBadge')}
              </td>
              <td style={{ padding: '0.75rem' }}>
                {row.code === 'active' ? (
                  <span style={{ color: '#999' }}>{t('projectStatuses.notApplicable')}</span>
                ) : (
                  <input
                    type="checkbox"
                    checked={row.default_in_calculator === 1}
                    onChange={() => toggleDefault(row)}
                    title={t('projectStatuses.defaultInCalculatorHint')}
                  />
                )}
              </td>
              <td style={{ padding: '0.75rem' }}>
                {row.code === 'active' ? (
                  <span style={{ color: '#999' }}>{t('projectStatuses.notApplicable')}</span>
                ) : (
                  <div style={{ display: 'flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
                    <input
                      type="text"
                      maxLength={3}
                      value={row.badge_label ?? ''}
                      onChange={(e) => setRows((prev) => prev.map((item) => (item.id === row.id ? { ...item, badge_label: e.target.value.slice(0, 3) } : item)))}
                      onBlur={(e) => saveBadge(row, { badge_label: e.target.value.slice(0, 3) })}
                      placeholder="RFQ"
                      style={{ width: 64, padding: 4 }}
                      title={t('projectStatuses.badgeLabel')}
                    />
                    <input
                      type="color"
                      value={/^#[0-9A-Fa-f]{6}$/.test(row.badge_color ?? '') ? row.badge_color : '#A4C400'}
                      onChange={(e) => saveBadge(row, { badge_color: e.target.value })}
                      title={t('projectStatuses.badgeColor')}
                      aria-label={t('projectStatuses.badgeColor')}
                    />
                    <select
                      value={row.badge_position || 'top-right'}
                      onChange={(e) => saveBadge(row, { badge_position: e.target.value })}
                      title={t('projectStatuses.badgePosition')}
                      aria-label={t('projectStatuses.badgePosition')}
                      style={{ padding: 4 }}
                    >
                      {badgePositions.map(([value, label]) => (
                        <option key={value} value={value}>{label}</option>
                      ))}
                    </select>
                  </div>
                )}
              </td>
              <td style={{ padding: '0.75rem' }}>
                {row.code === 'active' ? (
                  <span style={{ color: '#999' }}>{t('projectStatuses.notApplicable')}</span>
                ) : (
                  <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
                    <label style={{ display: 'flex', alignItems: 'center', gap: 4, fontSize: 12 }}>
                      {t('projectStatuses.chartColorProdShort')}
                      <input
                        type="color"
                        value={hexOr(row.chart_color_prod, DEFAULT_CHART_COLOR_PROD)}
                        onChange={(e) => saveBadge(row, { chart_color_prod: e.target.value })}
                        title={t('projectStatuses.chartColorProd')}
                        aria-label={t('projectStatuses.chartColorProd')}
                      />
                    </label>
                    <label style={{ display: 'flex', alignItems: 'center', gap: 4, fontSize: 12 }}>
                      {t('projectStatuses.chartColorContractShort')}
                      <input
                        type="color"
                        value={hexOr(row.chart_color_contract, DEFAULT_CHART_COLOR_CONTRACT)}
                        onChange={(e) => saveBadge(row, { chart_color_contract: e.target.value })}
                        title={t('projectStatuses.chartColorContract')}
                        aria-label={t('projectStatuses.chartColorContract')}
                      />
                    </label>
                  </div>
                )}
              </td>
              <td style={{ padding: '0.75rem' }}>{row.project_count ?? 0}</td>
              <td style={{ padding: '0.75rem' }}>
                <button type="button" onClick={() => openEdit(row)} style={{ ...btn('#2196f3'), marginRight: 8 }}>
                  {t('commonExtra.edit')}
                </button>
                {!row.is_system && (
                  <button type="button" onClick={() => remove(row)} style={btn('#c62828')}>
                    {t('common.delete')}
                  </button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      {rows.length === 0 && !error && <p style={{ color: '#999', marginTop: 8 }}>{t('projectStatuses.empty')}</p>}

      {editRow && (
        <div
          onMouseDown={(e) => {
            if (e.target === e.currentTarget) setEditRow(null);
          }}
          style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.5)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 100 }}
        >
          <div onMouseDown={(e) => e.stopPropagation()} style={{ background: 'white', padding: '1.5rem', borderRadius: 8, minWidth: 360 }}>
            <h3 style={{ marginTop: 0 }}>{t('projectStatuses.editTitle')}</h3>
            <label style={{ display: 'block', marginBottom: 12 }}>
              {t('projectStatuses.nameCol')}{' '}
              <input
                type="text"
                value={editName}
                disabled={editRow.is_system === 1}
                onChange={(e) => setEditName(e.target.value)}
                style={{ marginLeft: 8, padding: 6, width: 220 }}
              />
            </label>
            {editRow.is_system === 1 && (
              <p style={{ fontSize: 12, color: '#666', margin: '0 0 12px' }}>{t('projectStatuses.systemNameNote')}</p>
            )}
            {editRow.code !== 'active' && (
              <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 8 }}>
                <input type="checkbox" checked={editDefault} onChange={(e) => setEditDefault(e.target.checked)} />
                {t('projectStatuses.defaultInCalculator')}
              </label>
            )}
            {editRow.code !== 'active' && (
              <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap', marginBottom: 8 }}>
                <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: 13 }}>
                  {t('projectStatuses.badgeLabel')}
                  <input type="text" maxLength={3} value={editBadgeLabel} onChange={(e) => setEditBadgeLabel(e.target.value.slice(0, 3))} style={{ padding: 6, width: 80 }} />
                </label>
                <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: 13 }}>
                  {t('projectStatuses.badgeColor')}
                  <input type="color" value={editBadgeColor} onChange={(e) => setEditBadgeColor(e.target.value)} />
                </label>
                <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: 13 }}>
                  {t('projectStatuses.badgePosition')}
                  <select value={editBadgePosition} onChange={(e) => setEditBadgePosition(e.target.value)} style={{ padding: 6 }}>
                    {badgePositions.map(([value, label]) => (
                      <option key={value} value={value}>{label}</option>
                    ))}
                  </select>
                </label>
              </div>
            )}
            {editRow.code !== 'active' && (
              <div style={{ display: 'flex', gap: 16, alignItems: 'flex-end', flexWrap: 'wrap', marginBottom: 8 }}>
                <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: 13 }}>
                  {t('projectStatuses.chartColorProd')}
                  <input type="color" value={editChartProd} onChange={(e) => setEditChartProd(e.target.value)} />
                </label>
                <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: 13 }}>
                  {t('projectStatuses.chartColorContract')}
                  <input type="color" value={editChartContract} onChange={(e) => setEditChartContract(e.target.value)} />
                </label>
              </div>
            )}
            <p style={{ fontSize: 12, color: '#666', margin: '0 0 12px' }}>{t('projectStatuses.defaultInCalculatorHint')}</p>
            <div style={{ display: 'flex', gap: 8, marginTop: 16 }}>
              <button
                type="button"
                onClick={saveEdit}
                disabled={busy || !editName.trim()}
                style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
              >
                {t('common.save')}
              </button>
              <button
                type="button"
                onClick={() => setEditRow(null)}
                style={{ padding: '0.5rem 1rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 4 }}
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
