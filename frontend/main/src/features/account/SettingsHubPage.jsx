import { BellRing, ChevronRight, Globe2, LockKeyhole, Moon, Settings, UserRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import Card from '../../components/ui/Card';
import { useNotifications } from '../../context/NotificationContext';
import { useThemePreference } from '../../theme';
import styles from './SettingsHubPage.module.css';

const PUSH_ENABLED_STATES = new Set(['enabled', 'disabling', 'disable-failed']);
const PUSH_DISABLED_STATES = new Set(['registering', 'disabling', 'blocked', 'unavailable']);

function getPushSubtitleKey(pushStatus, pushEnabled) {
  if (pushStatus === 'blocked') return 'hr:notificationsPage.browserPushBlocked';
  if (pushStatus === 'unavailable') return 'hr:notificationsPage.browserPushUnavailable';
  return pushEnabled ? 'hr:notificationsPage.pushEnabledHint' : 'hr:notificationsPage.pushOffHint';
}

function getPushErrorKey(pushStatus) {
  if (pushStatus === 'failed') return 'hr:notificationsPage.browserPushError';
  if (pushStatus === 'disable-failed') return 'hr:notificationsPage.disableBrowserPushError';
  return null;
}

function RowLabel({ icon: Icon, title, subtitle, error }) {
  return (
    <>
      <span className={styles.icon}><Icon size={19} aria-hidden="true" /></span>
      <span className={styles.label}>
        <strong>{title}</strong>
        {subtitle && <span>{subtitle}</span>}
        {error && <span className={styles.error} role="alert">{error}</span>}
      </span>
    </>
  );
}

export default function SettingsHubPage() {
  const { t, i18n } = useTranslation(['account', 'hr']);
  const { dark, toggleTheme } = useThemePreference();
  const { pushStatus = 'unavailable', enableBrowserPush, disableBrowserPush } = useNotifications() ?? {};
  const arabic = i18n.resolvedLanguage === 'ar';
  const nextLanguage = arabic ? 'en' : 'ar';

  const pushEnabled = PUSH_ENABLED_STATES.has(pushStatus);
  const pushDisabled = PUSH_DISABLED_STATES.has(pushStatus) || !enableBrowserPush;
  const pushSubtitleKey = getPushSubtitleKey(pushStatus, pushEnabled);
  const pushErrorKey = getPushErrorKey(pushStatus);

  const handlePushToggle = () => {
    if (['enabled', 'disable-failed'].includes(pushStatus)) {
      disableBrowserPush?.();
    } else if (['available', 'failed'].includes(pushStatus)) {
      enableBrowserPush?.();
    }
  };

  return (
    <div className={styles.page}>
      <header className={styles.heading}>
        <span className={styles.icon}><Settings size={23} aria-hidden="true" /></span>
        <h1>{t('settings.title')}</h1>
      </header>

      <Card className={styles.group} padded={false} aria-label={t('settings.account')}>
        <Link className={styles.row} to="../profile">
          <RowLabel icon={UserRound} title={t('profile.title')} subtitle={t('profile.menuDescription')} />
          <ChevronRight size={18} className={styles.chevron} aria-hidden="true" />
        </Link>
        <Link className={styles.row} to="password">
          <RowLabel icon={LockKeyhole} title={t('settings.changePassword')} />
          <ChevronRight size={18} className={styles.chevron} aria-hidden="true" />
        </Link>
      </Card>

      <h2 className={styles.groupTitle}>{t('settings.preferences')}</h2>
      <Card className={styles.group} padded={false} aria-label={t('settings.preferences')}>
        <button
          className={styles.row}
          type="button"
          onClick={() => i18n.changeLanguage(nextLanguage)}
        >
          <RowLabel icon={Globe2} title={t('settings.language')} />
          <bdi className={styles.language} lang={nextLanguage}>{arabic ? 'English' : 'العربية'}</bdi>
        </button>
        <button
          className={styles.row}
          type="button"
          role="switch"
          aria-checked={dark}
          aria-label={t('settings.nightMode')}
          onClick={toggleTheme}
        >
          <RowLabel icon={Moon} title={t('settings.nightMode')} />
          <span className={styles.switch} aria-hidden="true" />
        </button>
        <button
          className={styles.row}
          type="button"
          role="switch"
          aria-checked={pushEnabled}
          aria-label={t('hr:notificationsPage.pushTitle')}
          disabled={pushDisabled}
          onClick={handlePushToggle}
        >
          <RowLabel
            icon={BellRing}
            title={t('hr:notificationsPage.pushTitle')}
            subtitle={t(pushSubtitleKey)}
            error={pushErrorKey ? t(pushErrorKey) : null}
          />
          <span className={styles.switch} aria-hidden="true" />
        </button>
      </Card>
    </div>
  );
}
