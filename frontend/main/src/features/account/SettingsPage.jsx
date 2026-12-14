import { Input } from "../../components/ui/Field";
import { Eye, EyeOff, ShieldCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router-dom';
import BackLink from '../../components/ui/BackLink';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import usePasswordSettings from './usePasswordSettings';
import styles from './SettingsPage.module.css';

const passwordFields = [
  { name: 'currentPassword', autoComplete: 'current-password' },
  { name: 'newPassword', autoComplete: 'new-password', hintId: 'new-password-hint' },
  { name: 'confirmPassword', autoComplete: 'new-password' },
];

export default function SettingsPage() {
  const { t } = useTranslation('account');
  const { state } = useLocation();
  const { minimum, form, visible, errors, status, required, updateField, toggleVisibility, handleSubmit } = usePasswordSettings();
  const saving = status === 'saving';

  return (
    <div className={styles.layout} data-page-scroll="">
      {!required && !saving && <BackLink to="../settings" state={state} replace />}
      <Card as="div" className={styles.page}>
        <header className={styles.heading}>
          <div className={styles.icon}><ShieldCheck size={24} aria-hidden="true" /></div>
          <div>
            <p>{t('settings.passwordDescription')}</p>
          </div>
        </header>

        {required && <p className={styles.required} role="status">{t('settings.passwordRequired')}</p>}

        <form className={styles.form} onSubmit={handleSubmit} aria-busy={saving} noValidate>
          {passwordFields.map(({ name, autoComplete, hintId }) => {
            const errorId = errors[name] ? `${name}-error` : undefined;
            const label = t(`settings.${name}`);

            return (
              <div className={styles.field} key={name}>
                <label htmlFor={name}>{label}</label>
                <div className={`${styles.inputWrapper} ${errorId ? styles.invalid : ''}`}>
                  <Input
                    id={name}
                    name={name}
                    type={visible[name] ? 'text' : 'password'}
                    value={form[name]}
                    onChange={(event) => updateField(name, event.target.value)}
                    autoComplete={autoComplete}
                    aria-invalid={Boolean(errorId)}
                    aria-describedby={[hintId, errorId].filter(Boolean).join(' ') || undefined}
                    disabled={saving}
                    required
                  />
                  <button
                    type="button"
                    className={styles.visibilityButton}
                    onClick={() => toggleVisibility(name)}
                    aria-label={t(visible[name] ? 'settings.hidePassword' : 'settings.showPassword', { field: label })}
                    disabled={saving}
                  >
                    {visible[name] ? <EyeOff size={18} aria-hidden="true" /> : <Eye size={18} aria-hidden="true" />}
                  </button>
                </div>
                {hintId && <p id={hintId} className={styles.hint}>{t('settings.passwordHint', { minimum })}</p>}
                {errorId && <p id={errorId} role="alert" className={styles.error}>{t(errors[name], { minimum })}</p>}
              </div>
            );
          })}

          {status === 'failure' && <p role="alert" className={styles.error}>{t('settings.failure')}</p>}
          <div className={styles.actions}>
            <Button type="submit" loading={saving}>
              {t(saving ? 'settings.saving' : 'settings.saveChanges')}
            </Button>
          </div>
        </form>
      </Card>
    </div>
  );
}
