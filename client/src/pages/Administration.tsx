import { Link } from 'react-router-dom';
import { AdminHubList, adminHubCardStyle } from '../components/AdminHubCards';
import { useI18n } from '../context/I18nContext';
import { useAuth } from '../context/AuthContext';
import { scenarioNavQuery, useScenarioMode } from '../context/ScenarioModeContext';

export default function Administration() {
  const { t } = useI18n();
  const { hasPermission, hasAnyPermission } = useAuth();
  const { activeScenarioId, appSection } = useScenarioMode();
  const adminQuery = scenarioNavQuery(activeScenarioId);
  const limitedAdmin = appSection === 'scenarios' || appSection === 'calloffs';
  return (
    <div>
      <h1 style={{ marginTop: 0 }}>{t('admin.title')}</h1>
      <p style={{ color: '#666', marginBottom: '1.5rem' }}>
        {limitedAdmin
          ? appSection === 'scenarios'
            ? t('admin.subtitleScenario')
            : t('admin.subtitleCallOffs')
          : t('admin.subtitle')}
      </p>

      <AdminHubList>
        {!limitedAdmin && hasPermission('admin_database.view') && (
          <Link to="/administracja/ustawienia-bazy" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.databaseSettings')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.databaseSettingsDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasPermission('admin_settings.view') && (
          <Link to="/administracja/ustawienia-administracyjne" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.adminSettings')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.adminSettingsDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasPermission('admin_settings.view') && (
          <Link to="/administracja/raporty" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('adminReports.title')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('adminReports.cardDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasPermission('admin_settings.view') && (
          <Link to="/administracja/layout" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.floorLayout')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.floorLayoutDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasPermission('admin_attachments.view') && (
          <Link to="/administracja/zalaczniki" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.attachments')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.attachmentsDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasPermission('admin_ocu.view') && (
          <Link to="/administracja/dane-do-ocu" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.ocuData')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.ocuDataDesc')}</p>
          </Link>
        )}

        {!limitedAdmin && hasAnyPermission(['user_management.view', 'role_management.view']) && (
          <Link to="/administracja/uzytkownicy-i-uprawnienia" style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('layout.usersAndPermissions')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.usersPermissionsSubtitle')}</p>
          </Link>
        )}

        {hasPermission('change_history.view') && (
          <Link to={`/administracja/historia-zmian${adminQuery}`} style={adminHubCardStyle}>
            <strong style={{ fontSize: '1.1rem' }}>{t('admin.changeHistory')}</strong>
            <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.changeHistoryDesc')}</p>
          </Link>
        )}

        <Link to="/administracja/instrukcja" style={adminHubCardStyle}>
          <strong style={{ fontSize: '1.1rem' }}>{t('admin.userManual')}</strong>
          <p style={{ margin: '0.5rem 0 0', color: '#666', fontSize: 14 }}>{t('admin.userManualDesc')}</p>
        </Link>
      </AdminHubList>
    </div>
  );
}
