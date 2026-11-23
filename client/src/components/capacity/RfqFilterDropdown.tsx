import React, { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { api } from '../../api/client';
import { useI18n } from '../../context/I18nContext';
import { projectStatusColor, useProjectStatuses } from '../../utils/projectStatuses';

type RfqOp = { id: number; label: string; machine_id: number; location: string | null };
type RfqPart = { id: number; label: string; operations: RfqOp[] };
type RfqProject = { id: number; name: string; client: string; parts: RfqPart[] };
type StatusGroup = {
  code: string;
  name: string;
  is_system: number;
  sort_order: number;
  default_in_calculator: number;
  projects: RfqProject[];
};

export type RfqFilterDropdownProps = {
  /** Czy filtr „projekty inne niż aktywne” jest aktywny (checkbox zaznaczony). */
  enabled: boolean;
  onEnabledChange: (v: boolean) => void;
  /** Zaznaczone ID operacji z projektów innych niż aktywne. */
  selectedOpIds: number[];
  onSelectedOpIdsChange: (ids: number[]) => void;
  /** Wywoływane po pobraniu listy — z ID operacji ze statusów włączonych domyślnie w administracji. */
  onDefaultsLoaded?: (defaultOpIds: number[]) => void;
};

type TipPos = { top: number; left: number; width: number; maxHeight: number };

export default function RfqFilterDropdown({
  enabled,
  onEnabledChange,
  selectedOpIds,
  onSelectedOpIdsChange,
  onDefaultsLoaded,
}: RfqFilterDropdownProps) {
  const { t, te } = useI18n();
  const projectStatuses = useProjectStatuses();
  const popId = useId();
  const anchorRef = useRef<HTMLDivElement | null>(null);
  const popRef = useRef<HTMLDivElement | null>(null);
  const onDefaultsLoadedRef = useRef(onDefaultsLoaded);
  onDefaultsLoadedRef.current = onDefaultsLoaded;

  const [open, setOpen] = useState(false);
  const [pos, setPos] = useState<TipPos | null>(null);
  const [tree, setTree] = useState<StatusGroup[] | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const [collapsedStatuses, setCollapsedStatuses] = useState<Set<string>>(() => new Set());
  const [expandedProjects, setExpandedProjects] = useState<Set<number>>(() => new Set());
  const [expandedParts, setExpandedParts] = useState<Set<number>>(() => new Set());

  const selectedSet = new Set(selectedOpIds);

  // Lista ładowana od razu (potrzebna do domyślnie zaznaczonych statusów), nie dopiero po otwarciu.
  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    setError(null);
    api.projects
      .rfqFilterTree()
      .then((data) => {
        if (cancelled) return;
        const groups = data.statuses ?? [];
        setTree(groups);
        const allProjects = groups.flatMap((g) => g.projects);
        if (allProjects.length === 1) {
          setExpandedProjects(new Set([allProjects[0].id]));
        }
        onDefaultsLoadedRef.current?.(data.default_operation_ids ?? []);
      })
      .catch((e) => {
        if (!cancelled) setError(te(String(e?.message ?? '')) || t('calculator.rfqFilter.loadError'));
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const updatePos = () => {
    const el = anchorRef.current;
    if (!el) return;
    const r = el.getBoundingClientRect();
    const margin = 8;
    const width = Math.min(520, Math.max(280, window.innerWidth - margin * 2));
    const spaceBelow = window.innerHeight - r.bottom - margin;
    const spaceAbove = r.top - margin;
    const preferBelow = spaceBelow >= 180 || spaceBelow >= spaceAbove;
    const maxHeight = Math.min(480, Math.max(140, preferBelow ? spaceBelow : spaceAbove));
    let left = r.left;
    left = Math.max(margin, Math.min(left, window.innerWidth - width - margin));
    const top = preferBelow ? r.bottom + 4 : Math.max(margin, r.top - 4 - maxHeight);
    setPos({ top, left, width, maxHeight });
  };

  useEffect(() => {
    if (!open) { setPos(null); return; }
    updatePos();
  }, [open]);

  useEffect(() => {
    if (!open) return;
    const handler = () => updatePos();
    window.addEventListener('resize', handler);
    window.addEventListener('scroll', handler, true);
    return () => {
      window.removeEventListener('resize', handler);
      window.removeEventListener('scroll', handler, true);
    };
  }, [open]);

  // Close on outside click
  useEffect(() => {
    if (!open) return;
    const handler = (e: MouseEvent) => {
      if (
        anchorRef.current && !anchorRef.current.contains(e.target as Node) &&
        popRef.current && !popRef.current.contains(e.target as Node)
      ) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [open]);

  // Helpers for selection
  const allOpsInStatus = (g: StatusGroup) => g.projects.flatMap((p) => p.parts.flatMap((pt) => pt.operations.map((o) => o.id)));
  const allOpsInProject = (p: RfqProject) => p.parts.flatMap((pt) => pt.operations.map((o) => o.id));
  const allOpsInPart = (pt: RfqPart) => pt.operations.map((o) => o.id);

  const isAllSelected = (ids: number[]) => ids.length > 0 && ids.every((id) => selectedSet.has(id));
  const isSomeSelected = (ids: number[]) => !isAllSelected(ids) && ids.some((id) => selectedSet.has(id));

  const setMany = (ids: number[], on: boolean) => {
    const next = new Set(selectedSet);
    if (on) ids.forEach((id) => next.add(id)); else ids.forEach((id) => next.delete(id));
    onSelectedOpIdsChange([...next]);
  };
  const toggleGroup = (ids: number[]) => setMany(ids, !isAllSelected(ids));

  const toggle = (opId: number) => {
    const next = new Set(selectedSet);
    if (next.has(opId)) next.delete(opId); else next.add(opId);
    onSelectedOpIdsChange([...next]);
  };
  const selectAll = () => {
    if (!tree) return;
    onSelectedOpIdsChange(tree.flatMap((g) => allOpsInStatus(g)));
  };
  const selectNone = () => onSelectedOpIdsChange([]);

  const totalOps = tree ? tree.flatMap((g) => allOpsInStatus(g)).length : 0;
  const selectedCount = selectedOpIds.length;
  const summaryLabel = enabled
    ? selectedCount === 0
      ? t('calculator.rfqFilter.summaryNone')
      : totalOps > 0 && selectedCount === totalOps
        ? t('calculator.rfqFilter.summaryAll')
        : t('calculator.rfqFilter.summaryCount', { count: selectedCount })
    : '';

  const statusTitle = (g: StatusGroup) => (g.is_system ? projectStatuses.label(g.code) : g.name);

  return (
    <div ref={anchorRef} style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
      <label style={{ display: 'inline-flex', alignItems: 'center', gap: 5, cursor: 'pointer', userSelect: 'none' }}>
        <input
          type="checkbox"
          checked={enabled}
          onChange={(e) => {
            onEnabledChange(e.target.checked);
            if (e.target.checked && !open) setOpen(true);
          }}
        />
        <span>{t('calculator.rfqFilter.label')}</span>
      </label>
      {enabled && (
        <button
          type="button"
          aria-haspopup="listbox"
          aria-expanded={open}
          aria-controls={open ? popId : undefined}
          onClick={() => setOpen((o) => !o)}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 4,
            padding: '2px 8px',
            border: '1px solid #bbb',
            borderRadius: 4,
            background: selectedCount > 0 ? '#e3f2fd' : '#fff',
            cursor: 'pointer',
            fontSize: 13,
            fontWeight: selectedCount > 0 ? 600 : 400,
            color: selectedCount > 0 ? '#1565c0' : '#333',
            minWidth: 72,
          }}
        >
          {summaryLabel || t('calculator.rfqFilter.choose')}
          <span style={{ fontSize: 10 }}>{open ? '▲' : '▼'}</span>
        </button>
      )}

      {open && pos && enabled &&
        createPortal(
          <div
            ref={popRef}
            id={popId}
            role="dialog"
            aria-label={t('calculator.rfqFilter.filterAria')}
            style={{
              position: 'fixed',
              top: pos.top,
              left: pos.left,
              width: pos.width,
              maxHeight: pos.maxHeight,
              overflowY: 'auto',
              background: '#fff',
              border: '1px solid #bbb',
              borderRadius: 6,
              boxShadow: '0 4px 16px rgba(0,0,0,0.15)',
              zIndex: 9999,
              fontSize: 13,
            }}
          >
            {/* Toolbar */}
            <div style={{ display: 'flex', gap: 8, padding: '6px 10px', borderBottom: '1px solid #e0e0e0', background: '#f5f5f5', alignItems: 'center', flexWrap: 'wrap' }}>
              <span style={{ fontWeight: 600, flex: 1 }}>{t('calculator.rfqFilter.projectsTitle')}</span>
              <button type="button" onClick={selectAll} style={linkBtnStyle}>{t('common.selectAll')}</button>
              <button type="button" onClick={selectNone} style={linkBtnStyle}>{t('common.deselectAll')}</button>
            </div>

            {loading && <div style={{ padding: '12px 14px', color: '#888' }}>{t('calculator.rfqFilter.loading')}</div>}
            {error && <div style={{ padding: '12px 14px', color: '#c62828' }}>{error}</div>}
            {tree && tree.length === 0 && <div style={{ padding: '12px 14px', color: '#888' }}>{t('calculator.rfqFilter.noProjects')}</div>}

            {tree && tree.map((group) => {
              const groupOps = allOpsInStatus(group);
              const groupSel = isAllSelected(groupOps);
              const groupSome = isSomeSelected(groupOps);
              const groupCollapsed = collapsedStatuses.has(group.code);
              const toggleCollapsed = () => setCollapsedStatuses((prev) => {
                const n = new Set(prev);
                n.has(group.code) ? n.delete(group.code) : n.add(group.code);
                return n;
              });
              return (
                <div key={group.code}>
                  {/* Status group header */}
                  <div
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      gap: 6,
                      padding: '6px 10px',
                      background: '#eceff1',
                      borderTop: '1px solid #cfd8dc',
                      borderBottom: '1px solid #cfd8dc',
                      position: 'sticky',
                      top: 0,
                      zIndex: 1,
                    }}
                  >
                    <IndeterminateCheckbox checked={groupSel} indeterminate={groupSome} onChange={() => toggleGroup(groupOps)} />
                    <button
                      type="button"
                      style={{ background: 'none', border: 'none', cursor: 'pointer', padding: 0, fontSize: 11, color: '#666', lineHeight: 1 }}
                      onClick={toggleCollapsed}
                    >
                      {groupCollapsed ? '▸' : '▾'}
                    </button>
                    <span
                      style={{
                        width: 10,
                        height: 10,
                        borderRadius: '50%',
                        background: projectStatusColor(group.code),
                        display: 'inline-block',
                      }}
                    />
                    <span style={{ fontWeight: 700, flex: 1, cursor: 'pointer' }} onClick={toggleCollapsed}>
                      {statusTitle(group)}
                    </span>
                    <span style={{ color: '#666', fontSize: 11 }}>
                      {groupOps.filter((id) => selectedSet.has(id)).length}/{groupOps.length}
                    </span>
                  </div>

                  {!groupCollapsed && group.projects.map((project) => {
                    const projectOps = allOpsInProject(project);
                    const projSel = isAllSelected(projectOps);
                    const projSome = isSomeSelected(projectOps);
                    const projExpanded = expandedProjects.has(project.id);
                    const toggleProjectExpanded = () => setExpandedProjects((prev) => {
                      const n = new Set(prev);
                      n.has(project.id) ? n.delete(project.id) : n.add(project.id);
                      return n;
                    });
                    return (
                      <div key={project.id} style={{ borderBottom: '1px solid #f0f0f0' }}>
                        {/* Project row */}
                        <div style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '5px 10px 5px 18px', background: '#fafafa' }}>
                          <IndeterminateCheckbox
                            checked={projSel}
                            indeterminate={projSome}
                            onChange={() => toggleGroup(projectOps)}
                          />
                          <button
                            type="button"
                            style={{ background: 'none', border: 'none', cursor: 'pointer', padding: 0, fontSize: 11, color: '#666', lineHeight: 1 }}
                            onClick={toggleProjectExpanded}
                          >
                            {projExpanded ? '▾' : '▸'}
                          </button>
                          <span style={{ fontWeight: 600, flex: 1, cursor: 'pointer' }} onClick={toggleProjectExpanded}>
                            {project.name}
                          </span>
                          <span style={{ color: '#888', fontSize: 11 }}>
                            {projectOps.filter((id) => selectedSet.has(id)).length}/{projectOps.length}
                          </span>
                        </div>

                        {/* Parts */}
                        {projExpanded && project.parts.map((part) => {
                          const partOps = allOpsInPart(part);
                          const partSel = isAllSelected(partOps);
                          const partSome = isSomeSelected(partOps);
                          const partExpanded = expandedParts.has(part.id);
                          const hasMultipleOps = part.operations.length > 1;
                          const togglePartExpanded = () => setExpandedParts((prev) => {
                            const n = new Set(prev);
                            n.has(part.id) ? n.delete(part.id) : n.add(part.id);
                            return n;
                          });
                          return (
                            <div key={part.id} style={{ borderBottom: '1px solid #f0f0f0' }}>
                              {/* Part row */}
                              <div style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '4px 10px 4px 30px' }}>
                                <IndeterminateCheckbox
                                  checked={partSel}
                                  indeterminate={partSome}
                                  onChange={() => toggleGroup(partOps)}
                                />
                                {hasMultipleOps && (
                                  <button
                                    type="button"
                                    style={{ background: 'none', border: 'none', cursor: 'pointer', padding: 0, fontSize: 10, color: '#888', lineHeight: 1 }}
                                    onClick={togglePartExpanded}
                                  >
                                    {partExpanded ? '▾' : '▸'}
                                  </button>
                                )}
                                {!hasMultipleOps && <span style={{ width: 14 }} />}
                                <span
                                  style={{ flex: 1, cursor: hasMultipleOps ? 'pointer' : 'default' }}
                                  onClick={hasMultipleOps ? togglePartExpanded : undefined}
                                >
                                  {part.label}
                                </span>
                                {!hasMultipleOps && (
                                  <span style={{ color: '#888', fontSize: 11 }}>{part.operations[0]?.label ?? ''}</span>
                                )}
                              </div>

                              {/* Operations — tylko gdy wiele maszyn i rozwinięte */}
                              {hasMultipleOps && partExpanded && part.operations.map((op) => (
                                <div
                                  key={op.id}
                                  style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '3px 10px 3px 52px', background: '#fdfcf8' }}
                                >
                                  <input
                                    type="checkbox"
                                    checked={selectedSet.has(op.id)}
                                    onChange={() => toggle(op.id)}
                                  />
                                  <span style={{ color: '#555' }}>{op.label}</span>
                                </div>
                              ))}
                            </div>
                          );
                        })}
                      </div>
                    );
                  })}
                </div>
              );
            })}
          </div>,
          document.body
        )}
    </div>
  );
}

const linkBtnStyle: React.CSSProperties = {
  background: 'none',
  border: 'none',
  cursor: 'pointer',
  color: '#1565c0',
  fontSize: 12,
  padding: '1px 4px',
  textDecoration: 'underline',
};

function IndeterminateCheckbox({
  checked,
  indeterminate,
  onChange,
}: {
  checked: boolean;
  indeterminate: boolean;
  onChange: () => void;
}) {
  const ref = useRef<HTMLInputElement | null>(null);
  useEffect(() => {
    if (ref.current) ref.current.indeterminate = indeterminate;
  }, [indeterminate]);
  return <input type="checkbox" ref={ref} checked={checked} onChange={onChange} />;
}
