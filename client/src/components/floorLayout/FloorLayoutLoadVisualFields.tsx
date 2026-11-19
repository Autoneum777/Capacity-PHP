import type { LoadVisualSettings } from '../../utils/loadCellColors';
import { useI18n } from '../../context/I18nContext';
import FloorLayoutColorPicker from './FloorLayoutColorPicker';

type Props = {
  value: LoadVisualSettings;
  onChange: (next: LoadVisualSettings) => void;
  compact?: boolean;
};

function Band({
  label,
  enabled,
  from,
  to,
  color,
  onEnabled,
  onFrom,
  onTo,
  onColor,
}: {
  label: string;
  enabled: boolean;
  from: number;
  to: number;
  color: string;
  onEnabled: (v: boolean) => void;
  onFrom: (v: number) => void;
  onTo: (v: number) => void;
  onColor: (v: string) => void;
}) {
  return (
    <div style={{ marginBottom: 10, fontSize: 13 }}>
      <label style={{ display: 'flex', gap: 6, alignItems: 'center', marginBottom: 4 }}>
        <input type="checkbox" checked={enabled} onChange={(e) => onEnabled(e.target.checked)} />
        {label}
      </label>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, alignItems: 'center', opacity: enabled ? 1 : 0.5 }}>
        <input
          type="number"
          step={0.01}
          value={from}
          disabled={!enabled}
          onChange={(e) => onFrom(Number(e.target.value))}
          style={{ width: 64, padding: 2 }}
        />
        <span>–</span>
        <input
          type="number"
          step={0.01}
          value={to}
          disabled={!enabled}
          onChange={(e) => onTo(Number(e.target.value))}
          style={{ width: 64, padding: 2 }}
        />
        <span>%</span>
      </div>
      <FloorLayoutColorPicker value={color} disabled={!enabled} onChange={onColor} />
    </div>
  );
}

export default function FloorLayoutLoadVisualFields({ value, onChange, compact }: Props) {
  const { t } = useI18n();
  const set = (patch: Partial<LoadVisualSettings>) => onChange({ ...value, ...patch });

  return (
    <div style={compact ? { fontSize: 13 } : undefined}>
      <label style={{ display: 'flex', gap: 6, alignItems: 'center', marginBottom: 8, fontSize: 13 }}>
        <input
          type="checkbox"
          checked={value.colorize_load_cells}
          onChange={(e) => set({ colorize_load_cells: e.target.checked })}
        />
        {t('floorLayout.loadColorizeEnabled')}
      </label>
      <Band
        label={t('floorLayout.loadBandOk')}
        enabled={value.ok_enabled}
        from={value.ok_from}
        to={value.ok_to}
        color={value.ok_color}
        onEnabled={(ok_enabled) => set({ ok_enabled })}
        onFrom={(ok_from) => set({ ok_from })}
        onTo={(ok_to) => set({ ok_to })}
        onColor={(ok_color) => set({ ok_color })}
      />
      <Band
        label={t('floorLayout.loadBandWarn')}
        enabled={value.warn_enabled}
        from={value.warn_from}
        to={value.warn_to}
        color={value.warn_color}
        onEnabled={(warn_enabled) => set({ warn_enabled })}
        onFrom={(warn_from) => set({ warn_from })}
        onTo={(warn_to) => set({ warn_to })}
        onColor={(warn_color) => set({ warn_color })}
      />
      <Band
        label={t('floorLayout.loadBandDanger')}
        enabled={value.danger_enabled}
        from={value.danger_from}
        to={value.danger_to}
        color={value.danger_color}
        onEnabled={(danger_enabled) => set({ danger_enabled })}
        onFrom={(danger_from) => set({ danger_from })}
        onTo={(danger_to) => set({ danger_to })}
        onColor={(danger_color) => set({ danger_color })}
      />
    </div>
  );
}