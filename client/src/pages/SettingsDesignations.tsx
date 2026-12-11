import { useEffect, useMemo, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { api } from '../api/client';
import SortableTh from '../components/SortableTh';
import { formatDetailSapAliasLabel, formatSapNumberForDisplay } from '../utils/detailLabel';
import { useReferenceDisplay } from '../context/ReferenceDisplayContext';
import { useI18n } from '../context/I18nContext';
import { useAuth } from '../context/AuthContext';
import { useTableSort, sortRows } from '../utils/tableSort';
import { isDesignationDuplicateError } from '../utils/designationDuplicate';

type Designation = {
  id: number;
  designation?: string;
  sap_number?: string | number | null;
  alias?: string | null;
  free_text?: string | null;
  slot_number?: string | null;
  status?: 'active' | 'inactive';
  sonar_part_code?: string | null;
  sonar_volume_share?: number | null;
  sonar?: { code: string; share: number | null }[];
  projects?: { id: number; name: string; status?: string }[];
  machine_lines?: string[];
};

function formatSonarShare(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(Number(value))) return '';
  return `${Number(value).toLocaleString('pl-PL', { maximumFractionDigits: 4 })} %`;
}

type SonarDraft = { code: string; share: string };

function sonarEntriesOf(d: { sonar?: { code: string; share: number | null }[]; sonar_part_code?: string | null; sonar_volume_share?: number | null }): { code: string; share: number | null }[] {
  if (d.sonar && d.sonar.length > 0) return d.sonar;
  if (d.sonar_part_code) return [{ code: d.sonar_part_code, share: d.sonar_volume_share ?? null }];
  return [];
}

function sonarDraftsFrom(d: { sonar?: { code: string; share: number | null }[]; sonar_part_code?: string | null; sonar_volume_share?: number | null }): SonarDraft[] {
  const entries = sonarEntriesOf(d);
  if (entries.length === 0) return [{ code: '', share: '' }];
  return entries.map((entry) => ({
    code: entry.code ?? '',
    share: entry.share != null ? String(entry.share).replace('.', ',') : '',
  }));
}

function sonarPayload(rows: SonarDraft[]): { code: string; share: string }[] {
  return rows
    .map((row) => ({ code: row.code.trim(), share: row.share.trim() }))
    .filter((row) => row.code !== '' || row.share !== '');
}

function sonarDraftError(rows: SonarDraft[], t: (key: string) => string): string | null {
  const items = sonarPayload(rows);
  if (items.length > 4) return t('designations.sonarTooMany');
  const seen = new Set<string>();
  for (const item of items) {
    if (!item.code) return t('designations.sonarShareNeedsCode');
    if (!item.share) return t('designations.sonarShareRequired');
    const key = item.code.toLowerCase();
    if (seen.has(key)) return t('designations.sonarDuplicate');
    seen.add(key);
  }
  return null;
}

function SonarFields({ rows, onChange }: { rows: SonarDraft[]; onChange: (rows: SonarDraft[]) => void }) {
  const { t } = useI18n();
  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
      {rows.map((row, index) => (
        <div key={index} style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <input
            type="text"
            placeholder={t('designations.sonarCodeCol')}
            value={row.code}
            onChange={(e) => onChange(rows.map((item, i) => (i === index ? { ...item, code: e.target.value } : item)))}
            style={{ padding: '0.5rem', width: 180 }}
          />
          <input
            type="text"
            inputMode="decimal"
            placeholder={t('designations.sonarShareCol')}
            value={row.share}
            onChange={(e) => onChange(rows.map((item, i) => (i === index ? { ...item, share: e.target.value } : item)))}
            style={{ padding: '0.5rem', width: 160 }}
          />
          {rows.length > 1 && (
            <button
              type="button"
              onClick={() => onChange(rows.filter((_, i) => i !== index))}
              style={{ padding: '0.35rem 0.6rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 4 }}
            >
              {t('designations.sonarRemove')}
            </button>
          )}
        </div>
      ))}
      {rows.length < 4 && (
        <button
          type="button"
          onClick={() => onChange([...rows, { code: '', share: '' }])}
          style={{ alignSelf: 'flex-start', padding: '0.35rem 0.7rem', background: 'transparent', color: 'var(--cap-green)', border: '1px solid var(--cap-green)', borderRadius: 4 }}
        >
          {t('designations.sonarAddAnother')}
        </button>
      )}
    </div>
  );
}

export default function SettingsDesignations() {
  const { t, te } = useI18n();
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('designations.edit');
  const canDelete = hasPermission('designations.delete');
  const location = useLocation();
  const scenarioQs = location.search || '';
  const { referenceDisplay } = useReferenceDisplay();
  const [designations, setDesignations] = useState<Designation[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [addError, setAddError] = useState<string | null>(null);
  const [duplicateModalOpen, setDuplicateModalOpen] = useState(false);
  const [newSap, setNewSap] = useState('');
  const [newAlias, setNewAlias] = useState('');
  const [newFreeText, setNewFreeText] = useState('');
  const [newSonar, setNewSonar] = useState<SonarDraft[]>([{ code: '', share: '' }]);
  const [editModal, setEditModal] = useState<Designation | null>(null);
  const [editSap, setEditSap] = useState('');
  const [editAlias, setEditAlias] = useState('');
  const [editFreeText, setEditFreeText] = useState('');
  const [editSonar, setEditSonar] = useState<SonarDraft[]>([{ code: '', share: '' }]);
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [filterSap, setFilterSap] = useState('');
  const [filterAlias, setFilterAlias] = useState('');
  const [filterFreeText, setFilterFreeText] = useState('');
  const [filterSlot, setFilterSlot] = useState('');
  const [filterSonarCode, setFilterSonarCode] = useState('');
  const [filterSonarShare, setFilterSonarShare] = useState('');
  const [filterProject, setFilterProject] = useState('');
  const [filterStatus, setFilterStatus] = useState<'all' | 'active' | 'inactive'>('all');
  const [editStatus, setEditStatus] = useState<'active' | 'inactive'>('active');
  const [statusBusyId, setStatusBusyId] = useState<number | null>(null);
  type VolumePoint = { year: number; volume_value: number; volume_unit: string };
  type DeleteProjectLink = {
    part_id: number;
    project_id: number;
    client: string;
    name: string;
    volume_mode: string;
    volume_share_percent: number | null;
    default_volume_value: number | null;
    default_volume_unit: string | null;
    volumes: VolumePoint[];
    contract_volume_mode: string;
    contract_volume_share_percent: number | null;
    contract_default_volume_value: number | null;
    contract_default_volume_unit: string | null;
    contract_volumes: VolumePoint[];
  };
  type DeleteOperationLink = {
    id: number;
    project_id: number;
    project_client: string;
    project_name: string;
    machine_internal: string | number | null;
    phase_name: string;
    volume_value: number;
    volume_unit: string;
    is_set: number;
    has_children: number;
    volumes: VolumePoint[];
  };
  type DeleteSetLink = {
    operation_id: number;
    project_client: string;
    project_name: string;
    machine_internal: string | number | null;
    phase_name: string;
  };
  const [deleteModal, setDeleteModal] = useState<{
    designation: Designation;
    projects: DeleteProjectLink[];
    operations: DeleteOperationLink[];
    sets: DeleteSetLink[];
    loading: boolean;
    saving: boolean;
    error: string | null;
  } | null>(null);

  const matchesFilters = (d: Designation) => {
    if (filterStatus !== 'all' && (d.status ?? 'active') !== filterStatus) return false;
    if (filterSap.trim()) {
      const sapDisp = formatSapNumberForDisplay(d.sap_number).toLowerCase();
      if (!sapDisp.includes(filterSap.trim().toLowerCase())) return false;
    }
    if (filterAlias.trim() && !(d.alias ?? '').toLowerCase().includes(filterAlias.trim().toLowerCase())) return false;
    if (filterFreeText.trim() && !(d.free_text ?? d.designation ?? '').toLowerCase().includes(filterFreeText.trim().toLowerCase())) return false;
    if (filterSonarCode.trim()) {
      const q = filterSonarCode.trim().toLowerCase();
      if (!sonarEntriesOf(d).some((entry) => entry.code.toLowerCase().includes(q))) return false;
    }
    if (filterSonarShare.trim()) {
      const q = filterSonarShare.trim().toLowerCase();
      if (!sonarEntriesOf(d).some((entry) => formatSonarShare(entry.share).toLowerCase().includes(q))) return false;
    }
    if (filterSlot.trim()) {
      const q = filterSlot.trim().toLowerCase();
      const lines = d.machine_lines ?? [];
      if (!lines.some((line) => line.toLowerCase().includes(q))) return false;
    }
    if (filterProject.trim()) {
      const q = filterProject.trim().toLowerCase();
      const names = d.projects ?? [];
      if (!names.some((p) => p.name.toLowerCase().includes(q))) return false;
    }
    return true;
  };

  const load = () => {
    setError(null);
    return api.settings.designations
      .list()
      .then(setDesignations)
      .catch((e) => setError(te(e.message) || t('errors.designationsLoadFailed')));
  };

  useEffect(() => {
    setLoading(true);
    load().finally(() => setLoading(false));
  }, []);

  const addDesignation = () => {
    if (!canEdit) return;
    const sap_number = newSap.trim();
    const alias = newAlias.trim();
    const free_text = newFreeText.trim();
    if (!sap_number && !alias && !free_text) return;
    const sonarError = sonarDraftError(newSonar, t);
    if (sonarError) {
      setAddError(sonarError);
      return;
    }
    setAddError(null);
    api.settings.designations
      .create({ sap_number: sap_number || undefined, alias: alias || undefined, free_text: free_text || undefined, sonar: sonarPayload(newSonar) })
      .then((created) => {
        setNewSap('');
        setNewAlias('');
        setNewFreeText('');
        setNewSonar([{ code: '', share: '' }]);
        setDesignations((prev) => [...prev, created]);
      })
      .catch((e) => {
        if (isDesignationDuplicateError(e.message)) {
          setDuplicateModalOpen(true);
          return;
        }
        setAddError(te(e.message) || t('errors.designationAddFailed'));
      });
  };

  const openEdit = (d: Designation) => {
    if (!canEdit) return;
    setSaveError(null);
    setEditModal(d);
    setEditSap(formatSapNumberForDisplay(d.sap_number));
    setEditAlias(d.alias ?? '');
    setEditFreeText(d.free_text ?? (d.designation ?? ''));
    setEditStatus(d.status === 'inactive' ? 'inactive' : 'active');
    setEditSonar(sonarDraftsFrom(d));
  };

  /** Komunikat przed dezaktywacją; gdy detal jest w aktywnych projektach — wymienia je. Zwraca false, gdy użytkownik anuluje. */
  const confirmDeactivate = (d: Designation): boolean => {
    const activeProjects = (d.projects ?? []).filter((p) => p.status === 'active');
    if (activeProjects.length === 0) return window.confirm(t('designations.deactivateConfirm'));
    const shown = activeProjects.slice(0, 10).map((p) => p.name).join(', ');
    const names = activeProjects.length > 10 ? `${shown}, …` : shown;
    return window.confirm(t('designations.deactivateActiveProjects', { count: activeProjects.length, projects: names }));
  };

  const saveEdit = () => {
    if (!canEdit || !editModal) return;
    const sap_number = editSap.trim();
    const alias = editAlias.trim();
    const free_text = editFreeText.trim();
    if (!sap_number && !alias && !free_text) return;
    const sonarError = sonarDraftError(editSonar, t);
    if (sonarError) {
      setSaveError(sonarError);
      return;
    }
    if (editStatus === 'inactive' && editModal.status !== 'inactive' && !confirmDeactivate(editModal)) return;
    setSaveError(null);
    setSaving(true);
    api.settings.designations
      .update(editModal.id, {
        sap_number: sap_number || undefined,
        alias: alias || undefined,
        free_text: free_text || undefined,
        status: editStatus,
        sonar: sonarPayload(editSonar),
      })
      .then(() => {
        setEditModal(null);
        return load();
      })
      .catch((e) => {
        if (isDesignationDuplicateError(e.message)) {
          setEditModal(null);
          setDuplicateModalOpen(true);
          return;
        }
        setSaveError(te(e.message) || t('errors.saveFailed'));
      })
      .finally(() => setSaving(false));
  };

  const toggleStatus = (d: Designation) => {
    if (!canEdit || statusBusyId !== null) return;
    const inactive = d.status === 'inactive';
    if (!inactive && !confirmDeactivate(d)) return;
    setStatusBusyId(d.id);
    api.settings.designations
      .update(d.id, { status: inactive ? 'active' : 'inactive' })
      .then(() => load())
      .catch((e) => window.alert(te(e.message) || t('errors.saveFailed')))
      .finally(() => setStatusBusyId(null));
  };

  const designationLabel = (d: Designation) =>
    formatDetailSapAliasLabel(
      {
        sap_number: d.sap_number != null ? String(d.sap_number) : d.sap_number,
        alias: d.alias,
        free_text: d.free_text,
        designation: d.designation,
        id: d.id,
      },
      referenceDisplay
    );

  const openDeleteModal = (d: Designation) => {
    if (!canDelete) return;
    setDeleteModal({
      designation: d,
      projects: [],
      operations: [],
      sets: [],
      loading: true,
      saving: false,
      error: null,
    });
    api.settings.designations
      .deletePreview(d.id)
      .then((r) => {
        setDeleteModal((prev) =>
          prev
            ? {
                ...prev,
                loading: false,
                projects: r.projects ?? [],
                operations: r.operations ?? [],
                sets: r.sets ?? [],
              }
            : prev
        );
      })
      .catch((e) => {
        setDeleteModal((prev) =>
          prev ? { ...prev, loading: false, error: te(e.message) || t('errors.designationsLoadFailed') } : prev
        );
      });
  };

  const confirmDeleteDesignation = () => {
    if (!canDelete || !deleteModal || deleteModal.loading) return;
    const linked = deleteModal.projects.length > 0 || deleteModal.operations.length > 0 || deleteModal.sets.length > 0;
    const call = linked
      ? api.settings.designations.deleteWithLinks(deleteModal.designation.id)
      : api.settings.designations.delete(deleteModal.designation.id);
    setDeleteModal((prev) => (prev ? { ...prev, saving: true, error: null } : prev));
    call
      .then(() => {
        setDeleteModal(null);
        return load();
      })
      .catch((e) =>
        setDeleteModal((prev) =>
          prev ? { ...prev, saving: false, error: te(e.message) || t('errors.saveFailed') } : prev
        )
      );
  };

  const volumeUnitLabel = (unit: string | null | undefined) =>
    unit === 'monthly' ? t('common.unitMonthly') : unit === 'weekly' ? t('common.unitWeekly') : t('common.unitAnnual');

  const formatVolumePoints = (rows: VolumePoint[]) =>
    rows.map((row) => `${row.year}: ${row.volume_value} ${volumeUnitLabel(row.volume_unit)}`).join(', ');

  const formatVolumeSide = (
    mode: string,
    share: number | null,
    rows: VolumePoint[],
    fallbackValue: number | null,
    fallbackUnit: string | null
  ) => {
    if (mode === 'share' && share != null) return t('designations.deleteLinkedShare', { percent: share });
    if (rows.length > 0) return formatVolumePoints(rows);
    if (fallbackValue != null) return t('designations.deleteLinkedDefaultVolume', { value: fallbackValue, unit: volumeUnitLabel(fallbackUnit) });
    return t('designations.deleteNoOwnVolumes');
  };

  type DetSortCol = 'sap' | 'alias' | 'free_text' | 'status' | 'sonar_code' | 'sonar_share' | 'line' | 'project';
  const { sortCol, sortDir, toggle } = useTableSort<DetSortCol>('sap');

  const displayField = (value: string | number | null | undefined, formatSap = false) => {
    const s = value != null ? String(value).trim() : '';
    if (!s) return t('designations.emptyValue');
    return formatSap ? formatSapNumberForDisplay(value) : s;
  };

  const displayDesignations = useMemo(() => {
    const filtered = designations.filter(matchesFilters);
    return sortRows(filtered, sortCol, sortDir, (d, col) => {
      switch (col) {
        case 'sap':
          return formatSapNumberForDisplay(d.sap_number);
        case 'alias':
          return String(d.alias ?? '');
        case 'free_text':
          return String(d.free_text ?? d.designation ?? '');
        case 'status':
          return d.status === 'inactive' ? 'inactive' : 'active';
        case 'sonar_code':
          return sonarEntriesOf(d).map((entry) => entry.code).join(', ');
        case 'sonar_share':
          return sonarEntriesOf(d)[0]?.share != null ? Number(sonarEntriesOf(d)[0].share) : -1;
        case 'line':
          return (d.machine_lines ?? []).join(', ');
        case 'project':
          return (d.projects ?? []).map((p) => p.name).join(', ');
        default:
          return '';
      }
    });
  }, [designations, filterSap, filterAlias, filterFreeText, filterSonarCode, filterSonarShare, filterSlot, filterProject, filterStatus, sortCol, sortDir]);

  if (loading) return <p>{t('common.loading')}</p>;

  return (
    <div>
      <div style={{ marginBottom: '1rem' }}>
        <Link to="/administracja/ustawienia-bazy" style={{ color: 'var(--cap-green)' }}>
          {t('common.back', { target: t('settings.databaseSettings') })}
        </Link>
      </div>
      <h1 style={{ marginTop: 0 }}>{t('designations.title')}</h1>
      <p style={{ color: '#666', marginBottom: '1rem' }}>{t('designations.intro')}</p>

      {error && <p style={{ color: 'var(--cap-red)', marginBottom: 8 }}>{error}</p>}
      {addError && <p style={{ color: 'var(--cap-red)', marginBottom: 8 }}>{addError}</p>}

      {canEdit && (
      <div style={{ display: 'flex', gap: 8, marginBottom: '1rem', flexWrap: 'wrap', alignItems: 'center' }}>
        <input
          type="text"
          placeholder={t('designations.sapCol')}
          value={newSap}
          onChange={(e) => setNewSap(e.target.value)}
          onKeyDown={(e) => e.key === 'Enter' && addDesignation()}
          style={{ padding: '0.5rem', width: 140 }}
        />
        <input
          type="text"
          placeholder={t('designations.aliasCol')}
          value={newAlias}
          onChange={(e) => setNewAlias(e.target.value)}
          onKeyDown={(e) => e.key === 'Enter' && addDesignation()}
          style={{ padding: '0.5rem', width: 140 }}
        />
        <input
          type="text"
          placeholder={t('designations.freeTextCol')}
          value={newFreeText}
          onChange={(e) => setNewFreeText(e.target.value)}
          onKeyDown={(e) => e.key === 'Enter' && addDesignation()}
          style={{ padding: '0.5rem', width: 180 }}
        />
        <SonarFields rows={newSonar} onChange={setNewSonar} />
        <button
          onClick={addDesignation}
          style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {t('designations.addDetail')}
        </button>
      </div>
      )}

      <table style={{ width: '100%', borderCollapse: 'collapse', background: 'white', boxShadow: '0 1px 3px rgba(0,0,0,0.1)' }}>
        <thead>
          <tr style={{ background: '#f5f5f5' }}>
            <SortableTh label={t('designations.sapCol')} active={sortCol === 'sap'} direction={sortDir} onClick={() => toggle('sap')} />
            <SortableTh label={t('designations.aliasCol')} active={sortCol === 'alias'} direction={sortDir} onClick={() => toggle('alias')} />
            <SortableTh label={t('designations.freeTextCol')} active={sortCol === 'free_text'} direction={sortDir} onClick={() => toggle('free_text')} />
            <SortableTh label={t('designations.statusCol')} active={sortCol === 'status'} direction={sortDir} onClick={() => toggle('status')} />
            <SortableTh label={t('designations.sonarCodeCol')} active={sortCol === 'sonar_code'} direction={sortDir} onClick={() => toggle('sonar_code')} />
            <SortableTh label={t('designations.sonarShareCol')} active={sortCol === 'sonar_share'} direction={sortDir} onClick={() => toggle('sonar_share')} />
            <SortableTh label={t('designations.lineCol')} active={sortCol === 'line'} direction={sortDir} onClick={() => toggle('line')} />
            <SortableTh label={t('designations.projectCol')} active={sortCol === 'project'} direction={sortDir} onClick={() => toggle('project')} style={{ minWidth: 160 }} />
            {(canEdit || canDelete) && <th style={{ padding: '0.75rem', width: 180 }}>{t('designations.actions')}</th>}
          </tr>
          <tr style={{ background: '#fafafa' }}>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterSap')}
                value={filterSap}
                onChange={(e) => setFilterSap(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterAlias')}
                value={filterAlias}
                onChange={(e) => setFilterAlias(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterFreeText')}
                value={filterFreeText}
                onChange={(e) => setFilterFreeText(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <select
                value={filterStatus}
                onChange={(e) => setFilterStatus(e.target.value as 'all' | 'active' | 'inactive')}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              >
                <option value="all">{t('designations.statusAll')}</option>
                <option value="active">{t('designations.statusActive')}</option>
                <option value="inactive">{t('designations.statusInactive')}</option>
              </select>
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterSonarCode')}
                value={filterSonarCode}
                onChange={(e) => setFilterSonarCode(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterSonarShare')}
                value={filterSonarShare}
                onChange={(e) => setFilterSonarShare(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterLine')}
                value={filterSlot}
                onChange={(e) => setFilterSlot(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            <th style={{ padding: '4px 6px', verticalAlign: 'top' }}>
              <input
                type="text"
                placeholder={t('designations.filterProject')}
                value={filterProject}
                onChange={(e) => setFilterProject(e.target.value)}
                style={{ width: '100%', padding: 4, fontSize: 12 }}
              />
            </th>
            {(canEdit || canDelete) && <th style={{ padding: '4px 6px' }}></th>}
          </tr>
        </thead>
        <tbody>
          {displayDesignations.map((d) => (
            <tr key={d.id} style={d.status === 'inactive' ? { background: '#f3f3f3', color: '#757575' } : undefined}>
              <td style={{ padding: '0.75rem' }}>{displayField(d.sap_number, true)}</td>
              <td style={{ padding: '0.75rem' }}>{displayField(d.alias)}</td>
              <td style={{ padding: '0.75rem' }}>{displayField(d.free_text ?? d.designation)}</td>
              <td style={{ padding: '0.75rem' }}>
                <span
                  title={d.status === 'inactive' ? t('designations.inactiveHint') : undefined}
                  style={{ fontWeight: 600, color: d.status === 'inactive' ? '#757575' : '#2e7d32' }}
                >
                  {d.status === 'inactive' ? t('designations.statusInactive') : t('designations.statusActive')}
                </span>
              </td>
              <td style={{ padding: '0.75rem' }}>
                {sonarEntriesOf(d).length === 0
                  ? t('designations.emptyValue')
                  : sonarEntriesOf(d).map((entry) => <div key={entry.code}>{entry.code}</div>)}
              </td>
              <td style={{ padding: '0.75rem', whiteSpace: 'nowrap' }}>
                {sonarEntriesOf(d).length === 0
                  ? t('designations.emptyValue')
                  : sonarEntriesOf(d).map((entry) => <div key={entry.code}>{formatSonarShare(entry.share) || t('designations.emptyValue')}</div>)}
              </td>
              <td style={{ padding: '0.75rem' }}>
                {d.machine_lines && d.machine_lines.length > 0 ? d.machine_lines.join(', ') : t('designations.emptyValue')}
              </td>
              <td style={{ padding: '0.75rem', fontSize: 14 }}>
                {!d.projects || d.projects.length === 0 ? (
                  t('designations.emptyValue')
                ) : (
                  d.projects.map((p, i) => (
                    <span key={p.id}>
                      {i > 0 ? ', ' : null}
                      <Link to={`/projekty/${p.id}${scenarioQs}`} style={{ color: 'var(--cap-green)' }}>
                        {p.name}
                      </Link>
                    </span>
                  ))
                )}
              </td>
              {(canEdit || canDelete) && (
              <td style={{ padding: '0.75rem' }}>
                {canEdit && (
                <button
                  type="button"
                  disabled={statusBusyId === d.id}
                  onClick={() => toggleStatus(d)}
                  style={{ marginRight: 8, padding: '0.25rem 0.5rem', background: d.status === 'inactive' ? 'var(--cap-green)' : '#757575', color: 'white', border: 'none', borderRadius: 4 }}
                >
                  {d.status === 'inactive' ? t('designations.activate') : t('designations.deactivate')}
                </button>
                )}
                {canEdit && (
                <button
                  onClick={() => openEdit(d)}
                  style={{ marginRight: 8, padding: '0.25rem 0.5rem', background: '#2196f3', color: 'white', border: 'none', borderRadius: 4 }}
                >
                  {t('commonExtra.edit')}
                </button>
                )}
                {canDelete && (
                <button
                  type="button"
                  onClick={() => openDeleteModal(d)}
                  style={{ padding: '0.25rem 0.5rem', background: '#c62828', color: 'white', border: 'none', borderRadius: 4 }}
                >
                  {t('common.delete')}
                </button>
                )}
              </td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
      {designations.length === 0 && !error && <p style={{ color: '#999', marginTop: 8 }}>{t('designations.emptyList')}</p>}
      {designations.length > 0 &&
        (filterSap.trim() || filterAlias.trim() || filterFreeText.trim() || filterSonarCode.trim() || filterSonarShare.trim() || filterSlot.trim() || filterProject.trim() || filterStatus !== 'all') &&
        designations.filter(matchesFilters).length === 0 && (
          <p style={{ color: '#666', marginTop: 8 }}>{t('designations.noFilterResults')}</p>
        )}

      {duplicateModalOpen && (
        <div
          onMouseDown={(e) => {
            if (e.target === e.currentTarget) setDuplicateModalOpen(false);
          }}
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.5)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            zIndex: 120,
          }}
        >
          <div
            onMouseDown={(e) => e.stopPropagation()}
            style={{ background: 'white', padding: '1.5rem', borderRadius: 8, minWidth: 360, maxWidth: 'min(520px, 96vw)' }}
          >
            <h3 style={{ marginTop: 0 }}>{t('designations.duplicateExistsTitle')}</h3>
            <p style={{ margin: '0 0 1.25rem', lineHeight: 1.5, color: '#455a64' }}>{t('designations.duplicateExistsModal')}</p>
            <div style={{ display: 'flex', justifyContent: 'flex-end' }}>
              <button
                type="button"
                autoFocus
                onClick={() => setDuplicateModalOpen(false)}
                style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
              >
                {t('common.close')}
              </button>
            </div>
          </div>
        </div>
      )}

      {deleteModal && canDelete && (() => {
        const linked = deleteModal.projects.length > 0 || deleteModal.operations.length > 0 || deleteModal.sets.length > 0;
        const warn = !deleteModal.loading && linked;
        return (
        <div
          role="dialog"
          aria-modal="true"
          onMouseDown={(e) => {
            if (e.target === e.currentTarget && !deleteModal.saving) setDeleteModal(null);
          }}
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.45)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            zIndex: 110,
            padding: 16,
          }}
        >
          <div
            onMouseDown={(e) => e.stopPropagation()}
            style={{
              width: '100%',
              maxWidth: warn ? 640 : 480,
              maxHeight: '90vh',
              overflow: 'auto',
              padding: '1.35rem 1.5rem',
              borderRadius: 12,
              background: warn ? 'linear-gradient(180deg, #ffe0b2 0%, #fff3e0 28%, #fff8e1 100%)' : 'white',
              border: warn ? '3px solid #ff9800' : 'none',
              boxShadow: '0 12px 40px rgba(0,0,0,0.25)',
            }}
          >
            <h2 style={{ marginTop: 0, marginBottom: 12, color: warn ? '#e65100' : 'inherit', fontSize: '1.25rem' }}>
              {warn ? t('designations.deleteLinkedTitle') : t('designations.deleteNoOpsTitle')}
            </h2>
            <p style={{ margin: '0 0 12px', lineHeight: 1.5, color: warn ? '#4e342e' : '#455a64' }}>
              <strong>{designationLabel(deleteModal.designation)}</strong>
            </p>
            {deleteModal.loading ? (
              <p style={{ color: '#546e7a' }}>{t('designations.loadingRelatedOps')}</p>
            ) : warn ? (
              <>
                <p style={{ margin: '0 0 12px', lineHeight: 1.5, color: '#4e342e' }}>{t('designations.deleteLinkedBody')}</p>
                {deleteModal.projects.length > 0 && (
                  <>
                    <p style={{ margin: '0 0 8px', fontWeight: 600, color: '#bf360c' }}>{t('designations.deleteLinkedProjects')}</p>
                    <ul style={{ margin: '0 0 1rem', paddingLeft: '1.25rem', color: '#4e342e' }}>
                      {deleteModal.projects.map((project) => (
                        <li key={project.part_id} style={{ marginBottom: 10 }}>
                          <Link to={`/projekty/${project.project_id}${scenarioQs}`} style={{ color: '#1565c0', fontWeight: 500 }}>
                            {project.client} — {project.name}
                          </Link>
                          <span style={{ display: 'block', fontSize: 13, color: '#6d4c41', marginTop: 2 }}>
                            {t('designations.deleteLinkedProd')}: {formatVolumeSide(project.volume_mode, project.volume_share_percent, project.volumes, project.default_volume_value, project.default_volume_unit)}
                          </span>
                          <span style={{ display: 'block', fontSize: 13, color: '#6d4c41' }}>
                            {t('designations.deleteLinkedContract')}: {formatVolumeSide(project.contract_volume_mode, project.contract_volume_share_percent, project.contract_volumes, project.contract_default_volume_value, project.contract_default_volume_unit)}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </>
                )}
                {deleteModal.operations.length > 0 && (
                  <>
                    <p style={{ margin: '0 0 8px', fontWeight: 600, color: '#bf360c' }}>{t('designations.deleteLinkedOperations')}</p>
                    <ul style={{ margin: '0 0 1rem', paddingLeft: '1.25rem', color: '#4e342e' }}>
                      {deleteModal.operations.map((op) => (
                        <li key={op.id} style={{ marginBottom: 8, fontSize: 13 }}>
                          {t('designations.deleteLinkedOp', {
                            project: `${op.project_client} — ${op.project_name}`,
                            machine: op.machine_internal ?? '—',
                            phase: op.phase_name,
                          })}
                          {'. '}
                          {t('designations.deleteLinkedOpVolume', {
                            volume: `${op.volume_value} ${volumeUnitLabel(op.volume_unit)}`,
                          })}
                          {op.volumes.length > 0 ? ` (${formatVolumePoints(op.volumes)})` : ''}
                          {op.is_set ? ` — ${t('designations.deleteLinkedIsSet')}` : ''}
                          {op.has_children ? ` — ${t('designations.opHasChildren')}` : ''}
                        </li>
                      ))}
                    </ul>
                  </>
                )}
                {deleteModal.sets.length > 0 && (
                  <>
                    <p style={{ margin: '0 0 8px', fontWeight: 600, color: '#bf360c' }}>{t('designations.deleteLinkedSets')}</p>
                    <ul style={{ margin: '0 0 1rem', paddingLeft: '1.25rem', color: '#4e342e', fontSize: 13 }}>
                      {deleteModal.sets.map((set) => (
                        <li key={set.operation_id} style={{ marginBottom: 6 }}>
                          {set.project_client} — {set.project_name}, {t('designations.deleteLinkedMachine')} {set.machine_internal ?? '—'}, {set.phase_name}
                        </li>
                      ))}
                    </ul>
                  </>
                )}
                <p style={{ margin: '0 0 1rem', fontWeight: 600, color: '#e65100' }}>{t('designations.deleteLinkedQuestion')}</p>
              </>
            ) : (
              <p style={{ margin: '0 0 1rem', lineHeight: 1.5, color: '#455a64' }}>
                {t('designations.deleteNoOpsIntro')} {t('common.irreversible')}
              </p>
            )}
            {deleteModal.error && <p style={{ color: 'var(--cap-red)' }}>{deleteModal.error}</p>}
            <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', justifyContent: 'flex-end' }}>
              <button
                type="button"
                disabled={deleteModal.saving || deleteModal.loading}
                onClick={() => setDeleteModal(null)}
                style={{ padding: '0.5rem 1rem', background: '#9e9e9e', color: 'white', border: 'none', borderRadius: 6, fontWeight: 500 }}
              >
                {t('common.cancel')}
              </button>
              <button
                type="button"
                disabled={deleteModal.saving || deleteModal.loading}
                onClick={confirmDeleteDesignation}
                style={{
                  padding: '0.5rem 1rem',
                  background: warn ? '#e65100' : '#c62828',
                  color: 'white',
                  border: 'none',
                  borderRadius: 6,
                  fontWeight: 600,
                }}
              >
                {warn ? t('designations.deleteLinkedConfirm') : t('common.delete')}
              </button>
            </div>
          </div>
        </div>
        );
      })()}

      {editModal && canEdit && (
        <div
          onMouseDown={(e) => {
            if (e.target === e.currentTarget) setEditModal(null);
          }}
          style={{
            position: 'fixed',
            inset: 0,
            background: 'rgba(0,0,0,0.5)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            zIndex: 100,
          }}
        >
          <div
            onMouseDown={(e) => e.stopPropagation()}
            style={{ background: 'white', padding: '1.5rem', borderRadius: 8, minWidth: 360 }}
          >
            <h3 style={{ marginTop: 0 }}>{t('designations.editTitle')}</h3>
            {saveError && <p style={{ color: 'var(--cap-red)', marginBottom: 12 }}>{saveError}</p>}
            <div style={{ display: 'grid', gap: 8, marginBottom: 16 }}>
              <label>
                {t('designations.sapCol')}:{' '}
                <input type="text" value={editSap} onChange={(e) => setEditSap(e.target.value)} style={{ marginLeft: 8, padding: 6, width: 220 }} />
              </label>
              <label>
                {t('designations.aliasCol')}:{' '}
                <input type="text" value={editAlias} onChange={(e) => setEditAlias(e.target.value)} style={{ marginLeft: 8, padding: 6, width: 220 }} />
              </label>
              <label>
                {t('designations.freeTextCol')}:{' '}
                <input type="text" value={editFreeText} onChange={(e) => setEditFreeText(e.target.value)} style={{ marginLeft: 8, padding: 6, width: 220 }} />
              </label>
              <label>
                {t('designations.statusCol')}:{' '}
                <select value={editStatus} onChange={(e) => setEditStatus(e.target.value === 'inactive' ? 'inactive' : 'active')} style={{ marginLeft: 8, padding: 6 }}>
                  <option value="active">{t('designations.statusActive')}</option>
                  <option value="inactive">{t('designations.statusInactive')}</option>
                </select>
              </label>
              <SonarFields rows={editSonar} onChange={setEditSonar} />
            </div>
            <div style={{ display: 'flex', gap: 8 }}>
              <button
                onClick={saveEdit}
                disabled={saving || (!editSap.trim() && !editAlias.trim() && !editFreeText.trim())}
                style={{ padding: '0.5rem 1rem', background: 'var(--cap-green)', color: 'white', border: 'none', borderRadius: 4 }}
              >
                {t('common.save')}
              </button>
              <button
                onClick={() => setEditModal(null)}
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
