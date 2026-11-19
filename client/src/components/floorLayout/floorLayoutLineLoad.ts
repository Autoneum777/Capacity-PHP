import { lineKey, lineLoadPercent, type CapacityMachineTrend } from '../../utils/capacityTrends';
import { maxTypeAverageLoadDetails } from '../../utils/maxTypeAverageLoad';

export type FloorLayoutDetailRow = {
  project_label: string;
  detail_label: string;
  contribution_percent: number;
  has_rfq?: boolean;
};

export type FloorLayoutLineLoadRow = {
  line: string;
  load_percent: number;
  max_type_count?: number;
  detail_breakdown: FloorLayoutDetailRow[];
};

type YearCell = {
  load_percent?: number;
  detail_breakdown?: FloorLayoutDetailRow[];
};

function mergeDetailBreakdown(machines: CapacityMachineTrend[], year: number): FloorLayoutDetailRow[] {
  const bucket = new Map<string, FloorLayoutDetailRow>();
  for (const m of machines) {
    const cell = m.years[year] as YearCell | undefined;
    for (const item of cell?.detail_breakdown ?? []) {
      const project_label = String(item.project_label ?? '');
      const detail_label = String(item.detail_label ?? '');
      const key = `${project_label}|${detail_label}`;
      const contrib = Number(item.contribution_percent ?? 0);
      const existing = bucket.get(key);
      if (!existing) {
        bucket.set(key, {
          project_label,
          detail_label,
          contribution_percent: Number.isFinite(contrib) ? contrib : 0,
          has_rfq: !!item.has_rfq,
        });
        continue;
      }
      existing.contribution_percent =
        Math.round((existing.contribution_percent + (Number.isFinite(contrib) ? contrib : 0)) * 100) / 100;
      existing.has_rfq = existing.has_rfq || !!item.has_rfq;
    }
  }
  return Array.from(bucket.values()).sort(
    (a, b) => (b.contribution_percent ?? 0) - (a.contribution_percent ?? 0)
  );
}

export function buildFloorLayoutLineLoadMap(
  machines: CapacityMachineTrend[],
  year: number,
  resolveLineLoad: (machines: CapacityMachineTrend[], line: string, year: number) => number | null = lineLoadPercent
): Record<string, FloorLayoutLineLoadRow> {
  const out: Record<string, FloorLayoutLineLoadRow> = {};
  const lineSet = new Set<string>();
  for (const m of machines) {
    const lk = lineKey(m.location);
    if (lk !== '—') lineSet.add(lk);
  }
  for (const line of lineSet) {
    const onLine = machines.filter((m) => lineKey(m.location) === line);
    const load = resolveLineLoad(machines, line, year);
    if (load == null) continue;
    const agg = maxTypeAverageLoadDetails(onLine, (m) => Number(m.years[year]?.load_percent ?? 0));
    out[line] = {
      line,
      load_percent: load,
      max_type_count: agg?.count,
      detail_breakdown: mergeDetailBreakdown(onLine, year),
    };
  }
  return out;
}