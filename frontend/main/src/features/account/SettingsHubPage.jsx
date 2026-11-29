import { ChevronRight, Globe2, LockKeyhole, Moon, Settings, UserRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import Card from '../../components/ui/Card';
import { useThemePreference } from '../../theme';
import styles from './SettingsHubPage.module.css';

function RowLabel({ icon: Icon, title, subtitle }) {
  return (
    <>
      <span className={styles.icon}><Icon size={19} aria-hidden="true" /></span>
      <span className={styles.label}>
        <strong>{title}</strong>
        {subtitle && <span>{subtitle}</span>}
      </span>
    </>
  );
}

export default function SettingsHubPage() {
  const { t, i18n } = useTranslation('account');
  const { dark, toggleTheme } = useThemePreference();
  const arabic = i18n.resolvedLanguage === 'ar';
  const nextLanguage = arabic ? 'en' : 'ar';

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
      </Card>
    </div>
  );
}
