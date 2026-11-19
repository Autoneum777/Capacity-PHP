import { useI18n } from '../../context/I18nContext';
import { FLOOR_LAYOUT_BASIC_COLORS } from './floorLayoutBasicColors';

type Props = {
  value: string;
  onChange: (color: string) => void;
  disabled?: boolean;
};

export default function FloorLayoutColorPicker({ value, onChange, disabled }: Props) {
  const { t } = useI18n();
  const norm = value.toLowerCase();

  return (
    <div style={{ marginTop: 4, opacity: disabled ? 0.5 : 1 }}>
      <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 6 }}>
        <input type="color" value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
        <span style={{ fontSize: 12, color: '#666', fontFamily: 'monospace' }}>{value}</span>
      </div>
      <div role="listbox" aria-label={t('floorLayout.basicColors')} style={{ display: 'flex', flexWrap: 'wrap', gap: 5 }}>
        {FLOOR_LAYOUT_BASIC_COLORS.map((c) => {
          const selected = norm === c.toLowerCase();
          const isWhite = c.toLowerCase() === '#ffffff';
          return (
            <button
              key={c}
              type="button"
              role="option"
              aria-selected={selected}
              title={c}
              disabled={disabled}
              onClick={() => onChange(c)}
              style={{
                width: 24,
                height: 24,
                padding: 0,
                borderRadius: 4,
                cursor: disabled ? 'not-allowed' : 'pointer',
                background: c,
                border: selected ? '2px solid #1565c0' : isWhite ? '1px solid #bdbdbd' : '1px solid rgba(0,0,0,0.2)',
                boxShadow: selected ? '0 0 0 1px #fff inset' : undefined,
              }}
            />
          );
        })}
      </div>
    </div>
  );
}