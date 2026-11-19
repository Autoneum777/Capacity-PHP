import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { getDocument, GlobalWorkerOptions, type PDFDocumentProxy } from 'pdfjs-dist';
import pdfWorker from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import { api, type FloorLayoutDefaults, type FloorLayoutRegion } from '../../api/client';
import { useI18n } from '../../context/I18nContext';
import { defaultLoadVisualSettings, loadColor, type LoadVisualSettings } from '../../utils/loadCellColors';
import { hexToRgba } from '../../utils/hexColor';
import { buildFloorLayoutLineLoadMap, type FloorLayoutLineLoadRow } from './floorLayoutLineLoad';
import type { CapacityMachineTrend } from '../../utils/capacityTrends';

GlobalWorkerOptions.workerSrc = pdfWorker;

export type FloorLayoutVizColorMode = 'custom' | 'load';

type DragState =
  | { type: 'draw'; anchor: { x: number; y: number } }
  | {
      type: 'move';
      id: string;
      start: { x: number; y: number };
      orig: { x: number; y: number; w: number; h: number };
    }
  | {
      type: 'resize';
      id: string;
      start: { x: number; y: number };
      orig: { x: number; y: number; w: number; h: number };
    };

export type FloorLayoutStageProps = {
  mode: 'view' | 'edit';
  versionId: string;
  hasPdf: boolean;
  regions: FloorLayoutRegion[];
  onRegionsChange?: (regions: FloorLayoutRegion[]) => void;
  defaults: FloorLayoutDefaults;
  year: number;
  scenarioId?: number;
  useContractualVolumes?: boolean;
  vizColorMode?: FloorLayoutVizColorMode;
  /** Gdy podane (Wizualizacja danych), obciążenie = max średnia wg typu jak na wykresach. */
  capacityMachines?: CapacityMachineTrend[];
  resolveLineLoadPercent?: (machines: CapacityMachineTrend[], line: string, year: number) => number | null;
  selectedId?: string | null;
  onSelectedIdChange?: (id: string | null) => void;
};

function clamp01(n: number): number {
  return Math.max(0, Math.min(1, n));
}

function regionLineLabel(r: FloorLayoutRegion, defaults: FloorLayoutDefaults): { fontSize: number; color: string } {
  return {
    fontSize: r.lineLabelFontSize ?? defaults.lineLabelFontSize ?? 20,
    color: r.lineLabelColor ?? defaults.lineLabelColor ?? '#111111',
  };
}

export default function FloorLayoutStage({
  mode,
  versionId,
  hasPdf,
  regions,
  onRegionsChange,
  defaults,
  year,
  scenarioId,
  useContractualVolumes,
  vizColorMode = 'custom',
  capacityMachines,
  resolveLineLoadPercent,
  selectedId = null,
  onSelectedIdChange,
}: FloorLayoutStageProps) {
  const { t, te } = useI18n();
  const loadVisual = useMemo<LoadVisualSettings>(
    () => ({ ...defaultLoadVisualSettings, ...(defaults.loadVisual ?? {}) }),
    [defaults.loadVisual]
  );
  const [lineLoad, setLineLoad] = useState<Record<string, FloorLayoutLineLoadRow>>({});
  const [hoverId, setHoverId] = useState<string | null>(null);
  const [tipPos, setTipPos] = useState<{ x: number; y: number } | null>(null);
  const [pageIndex, setPageIndex] = useState(0);
  const [pageCount, setPageCount] = useState(1);
  const [canvasSize, setCanvasSize] = useState({ w: 0, h: 0 });
  const [pdfError, setPdfError] = useState<string | null>(null);

  const canvasRef = useRef<HTMLCanvasElement>(null);
  const stageRef = useRef<HTMLDivElement>(null);
  const pdfDocRef = useRef<PDFDocumentProxy | null>(null);
  const [draftRect, setDraftRect] = useState<{ x: number; y: number; w: number; h: number } | null>(null);
  const [drag, setDrag] = useState<DragState | null>(null);

  const regionsRef = useRef(regions);
  regionsRef.current = regions;

  const pageRegions = useMemo(() => regions.filter((r) => r.page === pageIndex), [regions, pageIndex]);
  const editing = mode === 'edit' && !!onRegionsChange;

  const lineLoadFromMachines = useMemo(() => {
    if (!capacityMachines?.length) return null;
    return buildFloorLayoutLineLoadMap(capacityMachines, year, resolveLineLoadPercent);
  }, [capacityMachines, year, resolveLineLoadPercent]);

  useEffect(() => {
    if (lineLoadFromMachines) {
      setLineLoad(lineLoadFromMachines);
      return;
    }
    api.admin.floorLayout
      .lineCapacity({ year, scenarioId, useContractualVolumes })
      .then((r) => setLineLoad((r.lines ?? {}) as Record<string, FloorLayoutLineLoadRow>))
      .catch(() => setLineLoad({}));
  }, [lineLoadFromMachines, year, scenarioId, useContractualVolumes]);

  const renderPdfPage = useCallback(async (page: number) => {
    const canvas = canvasRef.current;
    if (!pdfDocRef.current || !canvas) return;
    const pdfPage = await pdfDocRef.current.getPage(page + 1);
    const viewport = pdfPage.getViewport({ scale: 1.5 });
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    canvas.width = viewport.width;
    canvas.height = viewport.height;
    setCanvasSize({ w: viewport.width, h: viewport.height });
    await pdfPage.render({ canvasContext: ctx, viewport }).promise;
  }, []);

  useEffect(() => {
    if (!hasPdf || !versionId) {
      pdfDocRef.current = null;
      setPageCount(1);
      return;
    }
    let cancelled = false;
    setPdfError(null);
    (async () => {
      try {
        const blob = await api.admin.floorLayout.fetchPdfBlob(versionId);
        const buf = await blob.arrayBuffer();
        const doc = await getDocument({ data: buf }).promise;
        if (cancelled) return;
        pdfDocRef.current = doc;
        setPageCount(doc.numPages);
        setPageIndex(0);
        await renderPdfPage(0);
      } catch (e: unknown) {
        if (!cancelled) setPdfError(e instanceof Error ? te(e.message) : t('floorLayout.pdfLoadFailed'));
      }
    })();
    return () => {
      cancelled = true;
      pdfDocRef.current = null;
    };
  }, [hasPdf, versionId, renderPdfPage, te, t]);

  useEffect(() => {
    if (!hasPdf || !pdfDocRef.current) return;
    void renderPdfPage(pageIndex);
  }, [pageIndex, hasPdf, renderPdfPage]);

  const normFromClient = useCallback(
    (clientX: number, clientY: number): { x: number; y: number } | null => {
      const el = stageRef.current;
      if (!el || canvasSize.w <= 0) return null;
      const rect = el.getBoundingClientRect();
      const x = (clientX - rect.left) / rect.width;
      const y = (clientY - rect.top) / rect.height;
      if (x < 0 || x > 1 || y < 0 || y > 1) return null;
      return { x, y };
    },
    [canvasSize.w]
  );

  const patchRegions = useCallback(
    (next: FloorLayoutRegion[]) => onRegionsChange?.(next),
    [onRegionsChange]
  );

  const updateRegionGeom = useCallback(
    (id: string, patch: Partial<Pick<FloorLayoutRegion, 'x' | 'y' | 'w' | 'h'>>) => {
      patchRegions(regionsRef.current.map((r) => (r.id === id ? { ...r, ...patch } : r)));
    },
    [patchRegions]
  );

  const finishDraw = useCallback(() => {
    if (!onRegionsChange || drag?.type !== 'draw') return;
    if (!draftRect || draftRect.w < 0.01 || draftRect.h < 0.01) {
      setDraftRect(null);
      setDrag(null);
      return;
    }
    const region: FloorLayoutRegion = {
      id: `r_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
      lineNumber: '',
      page: pageIndex,
      x: draftRect.x,
      y: draftRect.y,
      w: draftRect.w,
      h: draftRect.h,
      fillColor: defaults.fillColor,
      fillOpacity: defaults.fillOpacity,
    };
    patchRegions([...regionsRef.current, region]);
    onSelectedIdChange?.(region.id);
    setDraftRect(null);
    setDrag(null);
  }, [onRegionsChange, drag, draftRect, pageIndex, defaults.fillColor, defaults.fillOpacity, patchRegions, onSelectedIdChange]);

  useEffect(() => {
    if (!drag || !editing) return;
    const onMove = (e: MouseEvent) => {
      const p = normFromClient(e.clientX, e.clientY);
      if (!p) return;
      if (drag.type === 'draw') {
        const s = drag.anchor;
        setDraftRect({
          x: Math.min(s.x, p.x),
          y: Math.min(s.y, p.y),
          w: Math.abs(p.x - s.x),
          h: Math.abs(p.y - s.y),
        });
        return;
      }
      if (drag.type === 'move') {
        const dx = p.x - drag.start.x;
        const dy = p.y - drag.start.y;
        let nx = drag.orig.x + dx;
        let ny = drag.orig.y + dy;
        nx = clamp01(Math.min(nx, 1 - drag.orig.w));
        ny = clamp01(Math.min(ny, 1 - drag.orig.h));
        updateRegionGeom(drag.id, { x: nx, y: ny });
        return;
      }
      if (drag.type === 'resize') {
        let nw = drag.orig.w + (p.x - drag.start.x);
        let nh = drag.orig.h + (p.y - drag.start.y);
        nw = Math.max(0.01, Math.min(1 - drag.orig.x, nw));
        nh = Math.max(0.01, Math.min(1 - drag.orig.y, nh));
        updateRegionGeom(drag.id, { w: nw, h: nh });
      }
    };
    const onUp = () => {
      if (drag.type === 'draw') finishDraw();
      else setDrag(null);
    };
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
    return () => {
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
    };
  }, [drag, editing, normFromClient, updateRegionGeom, finishDraw]);

  const onOverlayMouseDown = (e: React.MouseEvent) => {
    if (!editing) return;
    if (e.button !== 0) return;
    if (e.target !== e.currentTarget) return;
    const p = normFromClient(e.clientX, e.clientY);
    if (!p) return;
    setDrag({ type: 'draw', anchor: p });
    setDraftRect({ x: p.x, y: p.y, w: 0, h: 0 });
    onSelectedIdChange?.(null);
  };

  const onRegionMouseDown = (e: React.MouseEvent, r: FloorLayoutRegion) => {
    if (!editing) return;
    if (e.button !== 0) return;
    e.stopPropagation();
    onSelectedIdChange?.(r.id);
    const p = normFromClient(e.clientX, e.clientY);
    if (!p) return;
    setDrag({
      type: 'move',
      id: r.id,
      start: p,
      orig: { x: r.x, y: r.y, w: r.w, h: r.h },
    });
  };

  const onResizeMouseDown = (e: React.MouseEvent, r: FloorLayoutRegion) => {
    if (!editing) return;
    e.stopPropagation();
    e.preventDefault();
    onSelectedIdChange?.(r.id);
    const p = normFromClient(e.clientX, e.clientY);
    if (!p) return;
    setDrag({
      type: 'resize',
      id: r.id,
      start: p,
      orig: { x: r.x, y: r.y, w: r.w, h: r.h },
    });
  };

  const regionFill = (r: FloorLayoutRegion): string => {
    if (mode === 'edit') return r.fillColor;
    if (vizColorMode !== 'load' || !r.lineNumber) return r.fillColor;
    const load = lineLoad[r.lineNumber]?.load_percent;
    if (load == null) return r.fillColor;
    return loadColor(load, loadVisual);
  };

  const hoverRegion = hoverId ? regions.find((r) => r.id === hoverId) : null;
  const hoverData = hoverRegion?.lineNumber ? lineLoad[hoverRegion.lineNumber] : undefined;

  return (
    <div>
      {pageCount > 1 && (
        <div style={{ marginBottom: 8, display: 'flex', gap: 8, alignItems: 'center' }}>
          <button type="button" disabled={pageIndex <= 0} onClick={() => setPageIndex((p) => p - 1)}>←</button>
          {t('floorLayout.page', { current: pageIndex + 1, total: pageCount })}
          <button type="button" disabled={pageIndex >= pageCount - 1} onClick={() => setPageIndex((p) => p + 1)}>→</button>
        </div>
      )}
      {pdfError && <p style={{ color: '#c62828' }}>{pdfError}</p>}
      {!hasPdf && <p style={{ color: '#666' }}>{t('floorLayout.noPdf')}</p>}
      {hasPdf && !pdfError && (
        <div ref={stageRef} style={{ position: 'relative', display: 'inline-block', maxWidth: '100%', boxShadow: '0 2px 12px rgba(0,0,0,0.12)', lineHeight: 0 }}>
          <canvas ref={canvasRef} style={{ display: 'block', maxWidth: '100%', height: 'auto' }} />
          {canvasSize.w > 0 && (
            <div
              onMouseDown={editing ? onOverlayMouseDown : undefined}
              onMouseMove={(e) => {
                if (mode === 'view' && hoverId) setTipPos({ x: e.clientX, y: e.clientY });
              }}
              onMouseLeave={() => {
                if (drag?.type === 'draw') finishDraw();
                setHoverId(null);
                setTipPos(null);
              }}
              style={{ position: 'absolute', inset: 0, cursor: editing ? 'crosshair' : 'default' }}
            >
              {pageRegions.map((r) => {
                const bg = regionFill(r);
                const fillOpacity =
                  mode === 'view' && vizColorMode === 'load' ? defaults.fillOpacity : r.fillOpacity;
                const fillBg = hexToRgba(bg, fillOpacity);
                const lineLabel = regionLineLabel(r, defaults);
                const isHover = hoverId === r.id;
                const isSel = selectedId === r.id;
                return (
                  <div
                    key={r.id}
                    role="presentation"
                    onMouseEnter={(e) => {
                      setHoverId(r.id);
                      setTipPos({ x: e.clientX, y: e.clientY });
                    }}
                    onMouseLeave={() => {
                      setHoverId(null);
                      setTipPos(null);
                    }}
                    onMouseDown={(e) => onRegionMouseDown(e, r)}
                    style={{
                      position: 'absolute',
                      left: `${r.x * 100}%`,
                      top: `${r.y * 100}%`,
                      width: `${r.w * 100}%`,
                      height: `${r.h * 100}%`,
                      border: isSel ? '2px solid #1565c0' : isHover ? '2px solid #ff9800' : '1px solid rgba(0,0,0,0.35)',
                      boxSizing: 'border-box',
                      cursor: editing ? 'move' : 'default',
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'center',
                      overflow: 'hidden',
                    }}
                  >
                    <div
                      aria-hidden
                      style={{
                        position: 'absolute',
                        inset: 0,
                        background: fillBg,
                        pointerEvents: 'none',
                      }}
                    />
                    {r.lineNumber ? (
                      <span
                        style={{
                          position: 'relative',
                          zIndex: 1,
                          fontSize: lineLabel.fontSize,
                          fontWeight: 800,
                          color: lineLabel.color,
                          opacity: 1,
                          textShadow: '0 0 3px #fff, 0 1px 2px #fff',
                          pointerEvents: 'none',
                          textAlign: 'center',
                          lineHeight: 1.1,
                          padding: '0 4px',
                          maxWidth: '100%',
                          overflow: 'hidden',
                          textOverflow: 'ellipsis',
                          whiteSpace: 'nowrap',
                        }}
                      >
                        {r.lineNumber}
                      </span>
                    ) : null}
                    {editing && isSel && (
                      <div
                        role="presentation"
                        onMouseDown={(e) => onResizeMouseDown(e, r)}
                        style={{
                          position: 'absolute',
                          right: -5,
                          bottom: -5,
                          width: 12,
                          height: 12,
                          background: '#1565c0',
                          border: '2px solid #fff',
                          borderRadius: 2,
                          cursor: 'nwse-resize',
                          boxShadow: '0 1px 4px rgba(0,0,0,0.35)',
                        }}
                      />
                    )}
                  </div>
                );
              })}
              {draftRect && (
                <div
                  style={{
                    position: 'absolute',
                    left: `${draftRect.x * 100}%`,
                    top: `${draftRect.y * 100}%`,
                    width: `${draftRect.w * 100}%`,
                    height: `${draftRect.h * 100}%`,
                    border: '2px dashed #1565c0',
                    background: 'rgba(33,150,243,0.15)',
                    pointerEvents: 'none',
                  }}
                />
              )}
            </div>
          )}
        </div>
      )}
      {mode === 'view' && hoverRegion && tipPos && (
        <div
          style={{
            position: 'fixed',
            left: Math.min(tipPos.x + 14, window.innerWidth - 340),
            top: Math.min(tipPos.y + 14, window.innerHeight - 240),
            zIndex: 8000,
            width: 320,
            maxHeight: 220,
            overflow: 'auto',
            padding: '12px 14px',
            background: '#263238',
            color: '#eceff1',
            borderRadius: 8,
            fontSize: 13,
            boxShadow: '0 8px 24px rgba(0,0,0,0.35)',
            pointerEvents: 'none',
          }}
        >
          <strong>
            {t('floorLayout.tooltipLine', { line: hoverRegion.lineNumber || '—' })}
            {hoverData?.load_percent != null ? ` · ${hoverData.load_percent}%` : ''}
          </strong>
          {hoverData?.max_type_count != null && hoverData.max_type_count > 0 ? (
            <p style={{ margin: '6px 0 0', fontSize: 12, color: '#b0bec5' }}>
              {t('calculator.maxTypeAvgLoadsWithCount', { count: hoverData.max_type_count })}
            </p>
          ) : null}
          {!hoverData?.detail_breakdown?.length ? (
            <p style={{ margin: '8px 0 0', color: '#b0bec5' }}>{t('floorLayout.noDetails')}</p>
          ) : (
            <ul style={{ margin: '8px 0 0', paddingLeft: '1.1rem' }}>
              {hoverData.detail_breakdown.slice(0, 12).map((d, i) => (
                <li key={i} style={{ marginBottom: 4 }}>
                  {d.detail_label} ({d.contribution_percent}%) — {d.project_label}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}