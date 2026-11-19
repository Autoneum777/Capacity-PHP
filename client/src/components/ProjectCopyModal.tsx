import { useMemo, useState } from 'react';
import { api } from '../api/client';
import { useI18n } from '../context/I18nContext';
import { useReferenceDisplay } from '../context/ReferenceDisplayContext';
import { formatDetailSapAliasLabel } from '../utils/detailLabel';
import { formatSopEop } from '../utils/sopEopFormat';
import { normalizeClientName } from '../utils/clientName';

type Props = {
  open: boolean;
  project: any;
  onClose: () => void;
  onCreated: (newProjectId: number) => void;
};

const btn = (bg: string): React.CSSProperties => ({
  padding: '0.4rem 0.9rem',
  background: bg,
  color: 'white',
  border: 'none',
  borderRadius: 4,
  cursor: 'pointer',
});

const SOP_EOP_RE = /^\s*(\d{1,2})\.(\d{2}|\d{4})\s*$|^\s*(\d{4})-(\d{1,2})\s*$/;

function idList(rows: any[] | undefined): number[] {
  return (rows ?? []).map((row) => Number(row.id)).filter((id) => Number.isFinite(id) && id > 0);
}

function partsRequiredByOperation(op: any): number[] {
  const ids = new Set<number>();
  const primary = Number(op?.part_id);
  if (Number.isFinite(primary) && primary > 0) ids.add(primary);
  for (const member of op?.set_members ?? []) {
    const id = Number(member?.part_id);
    if (Number.isFinite(id) && id > 0) ids.add(id);
  }
  return [...ids];
}

function operationUsesPart(op: any, partId: number): boolean {
  return partsRequiredByOperation(op).includes(partId);
}

export default function ProjectCopyModal({ open, project, onClose, onCreated }: Props) {
  const { t, te } = useI18n();
  const { referenceDisplay } = useReferenceDisplay();
  const partList: any[] = project?.parts ?? [];
  const opList: any[] = project?.operations ?? [];
  const [name, setName] = useState(`${t('projectCopy.namePrefix')} ${project?.name ?? ''}`.trim());
  const [client, setClient] = useState(normalizeClientName(project?.client ?? ''));
  const [changePeriod, setChangePeriod] = useState(false);
  const [sop, setSop] = useState(formatSopEop(project?.sop));
  const [eop, setEop] = useState(formatSopEop(project?.eop));
  const [partIds, setPartIds] = useState<Set<number>>(() => new Set(idList(partList)));
  const [opIds, setOpIds] = useState<Set<number>>(() => new Set(idList(opList)));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const partLabel = (part: any) =>
    formatDetailSapAliasLabel(
      {
        sap_number: part?.detail?.sap_number,
        alias: part?.detail?.alias,
        free_text: part?.detail?.free_text,
        designation: part?.designation,
        id: part?.id,
      },
      referenceDisplay
    );

  const opLabel = (op: any) => {
    const machine = op?.machine_number != null && String(op.machine_number).trim() !== '' ? String(op.machine_number) : '?';
    const type = op?.machine_type ? ` (${op.machine_type})` : '';
    const phase = op?.phase_name || '—';
    const cycle = op?.cycle_time_seconds ?? '?';
    const setMark = Number(op?.is_set) === 1 ? ' · set' : '';
    return `${machine}${type} · ${phase} · ${cycle}s${setMark}`;
  };

  const opsByPart = useMemo(() => {
    const map = new Map<number, any[]>();
    for (const op of opList) {
      const partId = Number(op.part_id);
      const list = map.get(partId) ?? [];
      list.push(op);
      map.set(partId, list);
    }
    return map;
  }, [project]);

  if (!open) return null;

  const selectedPartCount = partList.filter((part) => partIds.has(Number(part.id))).length;
  const selectedOpCount = opList.filter((op) => opIds.has(Number(op.id))).length;
  const partsOn = selectedPartCount > 0;

  const togglePart = (partId: number, on: boolean) => {
    setPartIds((prev) => {
      const next = new Set(prev);
      if (on) next.add(partId);
      else next.delete(partId);
      return next;
    });
    if (!on) {
      setOpIds((prev) => {
        const next = new Set(prev);
        for (const op of opList) {
          if (operationUsesPart(op, partId)) next.delete(Number(op.id));
        }
        return next;
      });
    }
  };

  const setAllParts = (on: boolean) => {
    if (!on) {
      setPartIds(new Set());
      setOpIds(new Set());
      return;
    }
    setPartIds(new Set(idList(partList)));
  };

  const toggleOp = (op: any, on: boolean) => {
    const opId = Number(op.id);
    if (on) {
      setPartIds((prev) => {
        const next = new Set(prev);
        for (const id of partsRequiredByOperation(op)) next.add(id);
        return next;
      });
      setOpIds((prev) => new Set(prev).add(opId));
      return;
    }
    setOpIds((prev) => {
      const next = new Set(prev);
      next.delete(opId);
      return next;
    });
  };

  const setAllOps = (on: boolean) => {
    if (!on) {
      setOpIds(new Set());
      return;
    }
    setPartIds((prev) => {
      const next = new Set(prev);
      for (const op of opList) {
        for (const id of partsRequiredByOperation(op)) next.add(id);
      }
      return next;
    });
    setOpIds(new Set(idList(opList)));
  };

  const submit = () => {
    setError('');
    if (!name.trim()) {
      setError(t('projectCopy.nameRequired'));
      return;
    }
    if (changePeriod && (!SOP_EOP_RE.test(sop) || !SOP_EOP_RE.test(eop))) {
      setError(t('projectCopy.periodInvalid'));
      return;
    }
    const selectedParts = partList.map((part) => Number(part.id)).filter((id) => partIds.has(id));
    const selectedOps = opList.map((op) => Number(op.id)).filter((id) => opIds.has(id));
    setSaving(true);
    api.projects
      .copy(project.id, {
        name: name.trim(),
        client: normalizeClientName(client) || undefined,
        ...(changePeriod ? { sop: sop.trim(), eop: eop.trim() } : {}),
        part_ids: selectedParts,
        operation_ids: selectedOps,
        include: {
          parts: selectedParts.length > 0,
          operations: selectedOps.length > 0,
        },
      })
      .then((created: { id: number }) => onCreated(Number(created.id)))
      .catch((err: { message?: string }) => setError(te(err?.message) || t('projectCopy.failed')))
      .finally(() => setSaving(false));
  };

  const checkbox = (label: string, checked: boolean, onChange: (v: boolean) => void, enabled = true, hint?: string, indeterminate = false) => (
    <label
      style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '4px 0', opacity: enabled ? 1 : 0.5, cursor: enabled ? 'pointer' : 'default' }}
    >
      <input
        type="checkbox"
        checked={enabled && checked}
        disabled={!enabled}
        ref={(el) => {
          if (el) el.indeterminate = enabled && indeterminate;
        }}
        onChange={(e) => onChange(e.target.checked)}
      />
      <span>
        {label}
        {!enabled && hint ? <span style={{ color: '#888', fontSize: 12 }}> — {hint}</span> : null}
      </span>
    </label>
  );

  const bulkLinks = (onAll: () => void, onNone: () => void) => (
    <span style={{ marginLeft: 8, fontWeight: 400, fontSize: 12 }}>
      <button type="button" onClick={onAll} style={{ background: 'none', border: 'none', color: 'var(--cap-green)', cursor: 'pointer', padding: 0 }}>
        {t('projectCopy.selectAll')}
      </button>
      {' · '}
      <button type="button" onClick={onNone} style={{ background: 'none', border: 'none', color: '#666', cursor: 'pointer', padding: 0 }}>
        {t('projectCopy.selectNone')}
      </button>
    </span>
  );

  const listBox: React.CSSProperties = {
    margin: '2px 0 8px 24px',
    maxHeight: 180,
    overflowY: 'auto',
    border: '1px solid #eee',
    borderRadius: 4,
    padding: '4px 8px',
  };
  const sectionTitle: React.CSSProperties = { fontWeight: 600, margin: '14px 0 6px' };
  const input: React.CSSProperties = { padding: '0.35rem', width: '100%', maxWidth: 360, boxSizing: 'border-box' };

  return (
    <div
      onMouseDown={(e) => {
        if (e.target === e.currentTarget && !saving) onClose();
      }}
      style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.5)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 100 }}
    >
      <div style={{ background: 'white', borderRadius: 8, padding: '1.5rem', width: 640, maxWidth: '94vw', maxHeight: '92vh', overflowY: 'auto' }}>
        <h3 style={{ marginTop: 0 }}>{t('projectCopy.modalTitle')}</h3>

        <div style={{ marginBottom: 8 }}>
          <label style={{ display: 'block', fontSize: 13, marginBottom: 2 }}>{t('projectCopy.name')}</label>
          <input type="text" value={name} onChange={(e) => setName(e.target.value)} style={input} autoFocus />
        </div>
        <div style={{ marginBottom: 8 }}>
          <label style={{ display: 'block', fontSize: 13, marginBottom: 2 }}>{t('projectCopy.client')}</label>
          <input type="text" value={client} onChange={(e) => setClient(e.target.value.toUpperCase())} style={input} />
        </div>
        <p style={{ margin: '6px 0', fontSize: 13 }}>
          <strong>{t('projectCopy.statusLabel')}:</strong>{' '}
          <span style={{ background: '#ff9800', color: 'white', padding: '0.15rem 0.5rem', borderRadius: 4 }}>{t('projectCopy.statusInfo')}</span>
        </p>

        <div style={sectionTitle}>{t('projectCopy.periodTitle')}</div>
        <label style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '4px 0' }}>
          <input type="radio" checked={!changePeriod} onChange={() => setChangePeriod(false)} />
          <span>
            {t('projectCopy.periodKeep', {
              sop: formatSopEop(project?.sop) || '—',
              eop: formatSopEop(project?.eop) || '—',
            })}
          </span>
        </label>
        <label style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '4px 0' }}>
          <input type="radio" checked={changePeriod} onChange={() => setChangePeriod(true)} />
          <span>{t('projectCopy.periodChange')}</span>
        </label>
        {changePeriod && (
          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', margin: '6px 0 0 24px' }}>
            <label style={{ fontSize: 13 }}>
              {t('projectCopy.sop')}
              <br />
              <input type="text" value={sop} onChange={(e) => setSop(e.target.value)} style={{ padding: '0.35rem', width: 130 }} />
            </label>
            <label style={{ fontSize: 13 }}>
              {t('projectCopy.eop')}
              <br />
              <input type="text" value={eop} onChange={(e) => setEop(e.target.value)} style={{ padding: '0.35rem', width: 130 }} />
            </label>
          </div>
        )}

        <div style={sectionTitle}>{t('projectCopy.contentTitle')}</div>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap' }}>
            {checkbox(
              t('projectCopy.optParts', { selected: selectedPartCount, n: partList.length }),
              selectedPartCount === partList.length && partList.length > 0,
              setAllParts,
              partList.length > 0,
              undefined,
              selectedPartCount > 0 && selectedPartCount < partList.length
            )}
            {partList.length > 0 && bulkLinks(() => setAllParts(true), () => setAllParts(false))}
          </div>
          {partList.length > 0 && (
            <div style={listBox}>
              {partList.map((part) => (
                <label key={part.id} style={{ display: 'flex', alignItems: 'flex-start', gap: 8, margin: '3px 0', cursor: 'pointer', fontSize: 13 }}>
                  <input
                    type="checkbox"
                    checked={partIds.has(Number(part.id))}
                    onChange={(e) => togglePart(Number(part.id), e.target.checked)}
                    style={{ marginTop: 2 }}
                  />
                  <span>{partLabel(part)}</span>
                </label>
              ))}
            </div>
          )}
        </div>

        <div>
          <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap' }}>
            {checkbox(
              t('projectCopy.optOperations', { selected: selectedOpCount, n: opList.length }),
              selectedOpCount === opList.length && opList.length > 0,
              setAllOps,
              partsOn && opList.length > 0,
              t('projectCopy.requiresParts'),
              selectedOpCount > 0 && selectedOpCount < opList.length
            )}
            {partsOn && opList.length > 0 && bulkLinks(() => setAllOps(true), () => setAllOps(false))}
          </div>
          {partsOn && opList.length > 0 && (
            <div style={listBox}>
              {partList.map((part) => {
                const ops = opsByPart.get(Number(part.id)) ?? [];
                if (ops.length === 0 || !partIds.has(Number(part.id))) return null;
                return (
                  <div key={part.id} style={{ marginBottom: 6 }}>
                    <div style={{ fontSize: 12, color: '#666', margin: '4px 0 2px' }}>{partLabel(part)}</div>
                    {ops.map((op) => (
                      <label key={op.id} style={{ display: 'flex', alignItems: 'flex-start', gap: 8, margin: '2px 0 2px 8px', cursor: 'pointer', fontSize: 13 }}>
                        <input
                          type="checkbox"
                          checked={opIds.has(Number(op.id))}
                          onChange={(e) => toggleOp(op, e.target.checked)}
                          style={{ marginTop: 2 }}
                        />
                        <span>{opLabel(op)}</span>
                      </label>
                    ))}
                  </div>
                );
              })}
            </div>
          )}
        </div>

        <p style={{ fontSize: 12, color: '#666', margin: '10px 0 0' }}>{t('projectCopy.notCopied')}</p>

        {error && <p style={{ color: '#c62828', margin: '10px 0 0' }}>{error}</p>}

        <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end', marginTop: 16 }}>
          <button type="button" onClick={onClose} disabled={saving} style={btn('#9e9e9e')}>
            {t('projectCopy.cancel')}
          </button>
          <button type="button" onClick={submit} disabled={saving || !name.trim()} style={btn('var(--cap-green)')}>
            {saving ? t('projectCopy.creating') : t('projectCopy.submit')}
          </button>
        </div>
      </div>
    </div>
  );
}
