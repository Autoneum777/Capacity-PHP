import { useState } from 'react';
import { api } from '../../api/client';
import { useI18n } from '../../context/I18nContext';

/** Administracja: eksport narzędzi do Excela i import (dodawanie / aktualizacja) z pliku Excel. */
export default function ToolsImportExport() {
  const { t } = useI18n();
  const [file, setFile] = useState<File | null>(null);
  const [fileKey, setFileKey] = useState(0);
  const [confirm, setConfirm] = useState('');
  const [downloading, setDownloading] = useState(false);
  const [importing, setImporting] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  const download = () => {
    setDownloading(true);
    setError('');
    setMessage('');
    api.admin
      .downloadToolsExport()
      .then(() => setMessage(t('toolsAdmin.downloaded')))
      .catch((e: Error) => setError(e.message || t('toolsAdmin.downloadFailed')))
      .finally(() => setDownloading(false));
  };

  const run = () => {
    if (!file) {
      setError(t('toolsAdmin.fileRequired'));
      return;
    }
    const phrase = confirm.trim();
    if (phrase !== t('toolsAdmin.confirmPhrase')) {
      setError(t('toolsAdmin.confirmRequired'));
      return;
    }
    if (!window.confirm(t('toolsAdmin.confirmDialog'))) return;
    setImporting(true);
    setError('');
    setMessage('');
    api.admin
      .importTools(file, phrase)
      .then((r) => {
        const parts = [
          t('toolsAdmin.importDone'),
          `${t('toolsAdmin.created')}: ${r.created}`,
          `${t('toolsAdmin.updated')}: ${r.updated}`,
          `${t('toolsAdmin.unchanged')}: ${r.unchanged}`,
        ];
        if (r.skipped > 0) parts.push(`${t('toolsAdmin.skipped')}: ${r.skipped}`);
        if (r.errors?.length) parts.push(`${t('toolsAdmin.errors')}: ${r.errors.slice(0, 5).join('; ')}${r.errors.length > 5 ? '…' : ''}`);
        if (r.backup_file) parts.push(t('adminSettingsExtra.backupFileNote', { file: r.backup_file }));
        setMessage(parts.join(' '));
        setFile(null);
        setFileKey((k) => k + 1);
        setConfirm('');
      })
      .catch((e: Error) => setError(e.message || t('toolsAdmin.importFailed')))
      .finally(() => setImporting(false));
  };

  return (
    <div
      style={{
        background: 'white',
        borderRadius: 8,
        padding: '1rem',
        boxShadow: '0 1px 3px rgba(0,0,0,0.1)',
        maxWidth: 760,
        marginBottom: '1rem',
      }}
    >
      <h3 style={{ margin: '0 0 10px' }}>{t('toolsAdmin.title')}</h3>
      <p style={{ margin: '0 0 12px', fontSize: 14, color: '#555', lineHeight: 1.5 }}>{t('toolsAdmin.intro')}</p>
      {error && <p style={{ margin: '0 0 10px', padding: '0.6rem', background: '#ffebee', color: '#c62828', borderRadius: 6, fontSize: 14 }}>{error}</p>}
      {message && <p style={{ margin: '0 0 10px', padding: '0.6rem', background: '#e8f5e9', color: '#1b5e20', borderRadius: 6, fontSize: 14 }}>{message}</p>}
      <div style={{ marginBottom: 14 }}>
        <button
          type="button"
          onClick={download}
          disabled={downloading}
          style={{ padding: '0.5rem 1rem', background: '#2e7d32', color: 'white', border: 'none', borderRadius: 4 }}
        >
          {downloading ? t('adminSettingsExtra.downloading') : t('toolsAdmin.download')}
        </button>
      </div>
      <label style={{ display: 'block', marginBottom: 10, fontSize: 14 }}>
        {t('adminSettingsExtra.xlsxFile')}{' '}
        <input
          key={fileKey}
          type="file"
          accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
          onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          style={{ marginLeft: 8 }}
        />
      </label>
      <label style={{ display: 'block', marginBottom: 12, fontSize: 14 }}>
        {t('adminSettingsExtra.machinesImportConfirmLabel')}{' '}
        <code style={{ background: '#f5f5f5', padding: '2px 6px', borderRadius: 4 }}>{t('toolsAdmin.confirmPhrase')}</code>
        <input
          type="text"
          value={confirm}
          onChange={(e) => setConfirm(e.target.value)}
          style={{ display: 'block', marginTop: 6, width: '100%', maxWidth: 280, padding: 6 }}
          autoComplete="off"
        />
      </label>
      <button
        type="button"
        onClick={run}
        disabled={importing}
        style={{ padding: '0.5rem 1rem', background: '#1565c0', color: 'white', border: 'none', borderRadius: 4 }}
      >
        {importing ? t('adminSettingsExtra.importing') : t('toolsAdmin.upload')}
      </button>
    </div>
  );
}
