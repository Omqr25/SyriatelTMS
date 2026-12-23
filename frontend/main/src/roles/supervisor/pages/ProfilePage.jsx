import { useState } from 'react';
import { Building2, MapPin, Phone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import Button from '../../../components/ui/Button';
import Card from '../../../components/ui/Card';
import { Field, Input } from '../../../components/ui/Field';
import { saveSupervisorJobTitle } from '../../../features/account/accountApi';
import AccountProfile, { ProfileHighlights } from '../../../features/account/AccountProfile';
import styles from '../../../features/account/AccountProfile.module.css';

function JobTitleForm({ initialTitle }) {
  const { t } = useTranslation('account');
  const [saved, setSaved] = useState(initialTitle ?? '');
  const [title, setTitle] = useState(saved);
  const [status, setStatus] = useState('');
  const saving = status === 'saving';

  async function submit(event) {
    event.preventDefault();
    if (saving || title.trim() === saved) return;
    setStatus('saving');
    try {
      const updated = await saveSupervisorJobTitle(title.trim() || null);
      setSaved(updated ?? '');
      setTitle(updated ?? '');
      setStatus('saved');
    } catch {
      setStatus('error');
    }
  }

  return (
    <Card as="form" className={styles.jobTitle} onSubmit={submit}>
      <Field label={t('profile.jobTitle')} help={t('profile.jobTitleHint')}>
        <Input dir="auto" maxLength={150} value={title} disabled={saving}
          onChange={(event) => { setTitle(event.target.value); setStatus(''); }} />
      </Field>
      <Button type="submit" loading={saving} disabled={title.trim() === saved}>{t('common:action.save')}</Button>
      {status === 'saved' && <p role="status">{t('profile.jobTitleSaved')}</p>}
      {status === 'error' && <p role="alert">{t('profile.jobTitleError')}</p>}
    </Card>
  );
}

export default function ProfilePage() {
  const { t } = useTranslation('account');

  return (
    <AccountProfile role="SUPERVISOR" endpoint="supervisor/profile">
      {({ work_information: work, contact_information: contact }) => {
        const location = work?.department_location;

        return (
          <>
            <ProfileHighlights title={t('profile.workDetails')} fields={[
              { label: t('profile.department'), value: work?.department, icon: Building2 },
              {
                label: t('profile.departmentLocation'),
                value: location && <span className={styles.city}>{t(`common:city.${location}`, { defaultValue: location })}</span>,
                icon: MapPin,
              },
              { label: t('profile.phone'), value: contact?.phone_number, direction: 'ltr', icon: Phone },
            ]} />
            <JobTitleForm initialTitle={work?.job_title} />
          </>
        );
      }}
    </AccountProfile>
  );
}
