import { useMemo, useState } from 'react';
import type { SonarMultiProjectDetail } from '../../api/client';
import { useI18n } from '../../context/I18nContext';

/** part_id -> zaznaczone lata do nadpisania */
export type SonarYearSelection = Map<number, Set<number>>;

type Props = {
  details: SonarMultiProjectDetail[];
  currentYear: number;
  selected: SonarYearSelection;
  onChange: (next: SonarYearSelection) => void;
  onApply: () => void;
  onClose: () => void;
};

type Part = SonarMultiProjectDetail['parts'][number];

const escapeHtml = (value: string) =>
  value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

const fmt = (value: number | null) => (value === null ? '—' : Math.round(value).toLocaleString());

const buttonStyle = { padding: '0.35rem 0.8rem', border: '1px solid #bbb', borderRadius: 4, background: '#f5f5f5', cursor: 'pointer' } as const;
const smallButton = { ...buttonStyle, padding: '0 6px', fontSize: 11 } as const;

function TriCheckbox({ checked, indeterminate, onChange }: { checked: boolean; indeterminate: boolean; onChange: () => void }) {
  return (
    <input
      type="checkbox"
      checked={checked}
      ref={(el) => {
        if (el) el.indeterminate = indeterminate;
      }}
      onChange={onChange}
    />
  );
}

export default function SonarMultiProjectDialog({ details, currentYear, selected, onChange, onApply, onClose }: Props) {
  const { t } = useI18n();
  const [filter, setFilter] = useState('');
  const [copied, setCopied] = useState(false);
  const [collapsed, setCollapsed] = useState<Set<number>>(new Set());

  const visible = useMemo(() => {
    const needle = filter.trim().toLowerCase();
    if (!needle) return details;
    return details.filter(
      (d) =>
        d.label.toLowerCase().includes(needle) ||
        d.codes.toLowerCase().includes(needle) ||
        d.parts.some((p) => p.project.toLowerCase().includes(needle)),
    );
  }, [details, filter]);

  const yearsOf = (part: Part) => part.year_options.map((o) => o.year);
  const selectedOf = (part: Part) => selected.get(part.part_id) ?? new Set<number>();
  const chosenCount = (part: Part) => yearsOf(part).filter((y) => selectedOf(part).has(y)).length;
  const totalChosen = details.reduce((sum, d) => sum + d.parts.reduce((s, p) => s + chosenCount(p), 0), 0);
  const withoutChoice = details.filter((d) => d.parts.every((p) => chosenCount(p) === 0)).length;

  const update = (mutate: (next: SonarYearSelection) => void) => {
    const next: SonarYearSelection = new Map(Array.from(selected, ([k, v]) => [k, new Set(v)]));
    mutate(next);
    onChange(next);
  };

  const setPartYears = (next: SonarYearSelection, part: Part, years: number[]) => {
    if (years.length === 0) next.delete(part.part_id);
    else next.set(part.part_id, new Set(years));
  };

  const toggleYear = (part: Part, year: number) =>
    update((next) => {
      const current = new Set(next.get(part.part_id) ?? []);
      if (current.has(year)) current.delete(year);
      else current.add(year);
      setPartYears(next, part, Array.from(current));
    });

  const togglePart = (part: Part) =>
    update((next) => {
      const all = chosenCount(part) === part.year_options.length;
      setPartYears(next, part, all ? [] : yearsOf(part));
    });

  const toggleDetail = (detail: SonarMultiProjectDetail) =>
    update((next) => {
      const all = detail.parts.every((p) => chosenCount(p) === p.year_options.length);
      detail.parts.forEach((p) => setPartYears(next, p, all ? [] : yearsOf(p)));
    });

  const selectAll = () => update((next) => details.forEach((d) => d.parts.forEach((p) => setPartYears(next, p, yearsOf(p)))));
  const selectNone = () => update((next) => next.clear());
  const selectActive = () =>
    update((next) => {
      next.clear();
      details.forEach((d) => d.parts.filter((p) => p.project_status === 'active').forEach((p) => setPartYears(next, p, yearsOf(p))));
    });

  const toggleCollapsed = (id: number) =>
    setCollapsed((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });

  const rowsForExport = () => {
    const header = [
      t('adminSettingsExtra.sonarMultiColSap'),
      t('adminSettingsExtra.sonarMultiColAlias'),
      t('adminSettingsExtra.sonarMultiColDesc'),
      t('adminSettingsExtra.sonarMultiColSonar'),
      t('adminSettingsExtra.sonarMultiColProject'),
      t('adminSettingsExtra.sonarMultiColStatus'),
      t('adminSettingsExtra.sonarMultiColEop'),
      t('adminSettingsExtra.sonarMultiColYear'),
      t('adminSettingsExtra.sonarMultiColBefore'),
      t('adminSettingsExtra.sonarMultiColAfter'),
      t('adminSettingsExtra.sonarMultiColChosen'),
    ];
    const rows = details.flatMap((d) =>
      d.parts.flatMap((p) =>
        p.year_options.map((o) => [
          d.sap,
          d.alias,
          d.free_text,
          d.codes,
          p.project,
          p.project_status,
          p.eop_text,
          o.year,
          o.before === null ? '' : Math.round(o.before),
          Math.round(o.after),
          selectedOf(p).has(o.year) ? t('adminSettingsExtra.sonarMultiYes') : t('adminSettingsExtra.sonarMultiNo'),
        ]),
      ),
    );
    return [header, ...rows];
  };

  const copyList = async () => {
    const text = rowsForExport()
      .map((row) => row.map((cell) => String(cell ?? '').replace(/[\t\r\n]+/g, ' ')).join('\t'))
      .join('\n');
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const area = document.createElement('textarea');
      area.value = text;
      document.body.appendChild(area);
      area.select();
      document.execCommand('copy');
      document.body.removeChild(area);
    }
    setCopied(true);
    window.setTimeout(() => setCopied(false), 2500);
  };

  const openInNewWindow = () => {
    const rows = rowsForExport();
    const win = window.open('', '_blank');
    if (!win) return;
    const [header, ...body] = rows;
    const html =
      `<!doctype html><html><head><meta charset="utf-8"><title>${escapeHtml(t('adminSettingsExtra.sonarMultiTitle'))}</title>` +
      '<style>body{font-family:Segoe UI,Arial,sans-serif;font-size:13px;margin:16px}table{border-collapse:collapse}' +
      'th,td{border:1px solid #ccc;padding:4px 8px;text-align:left;user-select:text}th{background:#eee;position:sticky;top:0}</style></head><body>' +
      `<h3>${escapeHtml(t('adminSettingsExtra.sonarMultiTitle'))}</h3>` +
      `<table><thead><tr>${header.map((h) => `<th>${escapeHtml(String(h))}</th>`).join('')}</tr></thead><tbody>` +
      body.map((row) => `<tr>${row.map((c) => `<td>${escapeHtml(String(c ?? ''))}</td>`).join('')}</tr>`).join('') +
      '</tbody></table></body></html>';
    win.document.open();
    win.document.write(html);
    win.document.close();
  };

  return (
    <div
      style={{
        position: 'fixed',
        inset: 0,
        background: 'rgba(0,0,0,0.45)',
        zIndex: 1000,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        padding: 16,
      }}
    >
      <div
        role="dialog"
        aria-modal="true"
        style={{
          background: 'white',
          borderRadius: 8,
          width: 'min(1100px, 100%)',
          maxHeight: '92vh',
          display: 'flex',
          flexDirection: 'column',
          boxShadow: '0 8px 30px rgba(0,0,0,0.3)',
        }}
      >
        <div style={{ padding: '14px 18px', borderBottom: '1px solid #ddd' }}>
          <h3 style={{ margin: 0 }}>{t('adminSettingsExtra.sonarMultiTitle')}</h3>
          <p style={{ margin: '6px 0 0', fontSize: 13, color: '#555', lineHeight: 1.45 }}>
            {t('adminSettingsExtra.sonarMultiIntro', { n: details.length, year: currentYear })}
          </p>
        </div>

        <div style={{ padding: '10px 18px', display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center', borderBottom: '1px solid #eee' }}>
          <input
            type="search"
            value={filter}
            onChange={(e) => setFilter(e.target.value)}
            placeholder={t('adminSettingsExtra.sonarMultiFilter')}
            style={{ padding: 6, minWidth: 220 }}
          />
          <button type="button" style={buttonStyle} onClick={selectAll}>
            {t('adminSettingsExtra.sonarVolSelectAll')}
          </button>
          <button type="button" style={buttonStyle} onClick={selectNone}>
            {t('adminSettingsExtra.sonarVolSelectNone')}
          </button>
          <button type="button" style={buttonStyle} onClick={selectActive}>
            {t('adminSettingsExtra.sonarMultiOnlyActive')}
          </button>
          <button type="button" style={buttonStyle} onClick={() => setCollapsed(new Set())}>
            {t('adminSettingsExtra.sonarMultiExpandAll')}
          </button>
          <button type="button" style={buttonStyle} onClick={() => setCollapsed(new Set(details.map((d) => d.designation_id)))}>
            {t('adminSettingsExtra.sonarMultiCollapseAll')}
          </button>
          <span style={{ flex: 1 }} />
          <button type="button" style={buttonStyle} onClick={copyList}>
            {copied ? t('adminSettingsExtra.sonarMultiCopied') : t('adminSettingsExtra.sonarMultiCopy')}
          </button>
          <button type="button" style={buttonStyle} onClick={openInNewWindow}>
            {t('adminSettingsExtra.sonarMultiNewWindow')}
          </button>
        </div>

        <div style={{ overflow: 'auto', padding: '8px 18px', flex: 1, fontSize: 13 }}>
          {visible.map((d) => {
            const detailTotal = d.parts.reduce((s, p) => s + p.year_options.length, 0);
            const detailChosen = d.parts.reduce((s, p) => s + chosenCount(p), 0);
            const open = !collapsed.has(d.designation_id);
            return (
              <div key={d.designation_id} style={{ borderBottom: '1px solid #eee', padding: '6px 0' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                  <button type="button" style={smallButton} onClick={() => toggleCollapsed(d.designation_id)} aria-label="toggle">
                    {open ? '▾' : '▸'}
                  </button>
                  <TriCheckbox
                    checked={detailTotal > 0 && detailChosen === detailTotal}
                    indeterminate={detailChosen > 0 && detailChosen < detailTotal}
                    onChange={() => toggleDetail(d)}
                  />
                  <strong>{d.label}</strong>
                  <span style={{ color: '#666' }}>[{d.codes}]</span>
                  <span style={{ color: detailChosen > 0 ? '#2e7d32' : '#b26a00' }}>
                    ({detailChosen}/{detailTotal})
                  </span>
                </div>
                {open
                  ? d.parts.map((p) => {
                      const chosen = chosenCount(p);
                      const total = p.year_options.length;
                      return (
                        <div key={p.part_id} style={{ marginLeft: 34, marginTop: 4 }}>
                          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                            <TriCheckbox
                              checked={total > 0 && chosen === total}
                              indeterminate={chosen > 0 && chosen < total}
                              onChange={() => togglePart(p)}
                            />
                            <span style={{ fontWeight: 600 }}>{p.project}</span>
                            <span style={{ color: '#666' }}>
                              {p.project_status}
                              {p.side ? ` · ${p.side}` : ''} · EOP {p.eop_text || '—'}
                            </span>
                          </div>
                          <div style={{ marginLeft: 26, display: 'flex', flexWrap: 'wrap', gap: '4px 14px', marginTop: 2 }}>
                            {p.year_options.map((o) => (
                              <label
                                key={o.year}
                                style={{ background: selectedOf(p).has(o.year) ? '#e8f5e9' : '#fafafa', padding: '1px 6px', borderRadius: 4, border: '1px solid #e0e0e0' }}
                              >
                                <input type="checkbox" checked={selectedOf(p).has(o.year)} onChange={() => toggleYear(p, o.year)} />{' '}
                                <strong>{o.year}</strong>: {fmt(o.before)} → {fmt(o.after)}
                              </label>
                            ))}
                            {total === 0 ? <span style={{ color: '#999' }}>{t('adminSettingsExtra.sonarMultiNoYears')}</span> : null}
                          </div>
                        </div>
                      );
                    })
                  : null}
              </div>
            );
          })}
        </div>

        <div style={{ padding: '12px 18px', borderTop: '1px solid #ddd', display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
          <span style={{ fontSize: 13, color: withoutChoice > 0 ? '#b26a00' : '#2e7d32' }}>
            {t('adminSettingsExtra.sonarMultiSummary', { chosen: totalChosen, without: withoutChoice })}
          </span>
          <span style={{ flex: 1 }} />
          <button type="button" style={buttonStyle} onClick={onClose}>
            {t('adminSettingsExtra.sonarMultiClose')}
          </button>
          <button
            type="button"
            onClick={onApply}
            style={{ padding: '0.4rem 1rem', background: '#1565c0', color: 'white', border: 'none', borderRadius: 4, cursor: 'pointer' }}
          >
            {t('adminSettingsExtra.sonarMultiApply')}
          </button>
        </div>
      </div>
    </div>
  );
}
