import { useRef, useState } from 'react';
import { BriefcaseBusiness, Building2, MapPin, Pencil, Phone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import Button from '../../../components/ui/Button';
import Modal from '../../../components/ui/Modal';
import TableActionButton from '../../../components/ui/TableActionButton';
import { Field, Input } from '../../../components/ui/Field';
import { saveSupervisorJobTitle } from '../../../features/account/accountApi';
import AccountProfile, { ProfileHighlights } from '../../../features/account/AccountProfile';
import styles from '../../../features/account/AccountProfile.module.css';

function WorkDetails({ work_information: work, contact_information: contact }) {
  const { t } = useTranslation('account');
  const [saved, setSaved] = useState(work?.job_title ?? '');
  const [draft, setDraft] = useState(null);
  const [status, setStatus] = useState('');
  const input = useRef(null);
  const saving = status === 'saving';
  const location = work?.department_location;
  const editLabel = t('profile.editJobTitle');

  function close() {
    if (!saving) {
      setDraft(null);
      setStatus('');
    }
  }

  async function submit(event) {
    event.preventDefault();
    if (saving || draft.trim() === saved) return;
    setStatus('saving');
    try {
      const updated = await saveSupervisorJobTitle(draft.trim() || null);
      setSaved(updated ?? '');
      setDraft(null);
      setStatus('');
    } catch {
      setStatus('error');
    }
  }

  return (
    <>
      <ProfileHighlights title={t('profile.workDetails')} fields={[
        { label: t('profile.department'), value: work?.department, icon: Building2 },
        {
          label: t('profile.jobTitle'), value: saved, icon: BriefcaseBusiness,
          action: <TableActionButton label={editLabel} icon={Pencil} variant="ghost" onClick={() => setDraft(saved)} />,
        },
        {
          label: t('profile.departmentLocation'),
          value: location && <span className={styles.city}>{t(`common:city.${location}`, { defaultValue: location })}</span>,
          icon: MapPin,
        },
        { label: t('profile.phone'), value: contact?.phone_number, direction: 'ltr', icon: Phone },
      ]} />
      {draft !== null && (
        <Modal title={editLabel} size="small" initialFocusRef={input} onClose={close} footer={
          <>
            <Button variant="secondary" disabled={saving} onClick={close}>{t('common:action.cancel')}</Button>
            <Button type="submit" form="job-title" loading={saving} disabled={draft.trim() === saved}>
              {t('common:action.save')}
            </Button>
          </>
        }>
          <form id="job-title" onSubmit={submit}>
            <Field label={t('profile.jobTitle')} help={t('profile.jobTitleHint')}
              error={status === 'error' && t('profile.jobTitleError')}>
              <Input ref={input} dir="auto" maxLength={150} value={draft} disabled={saving}
                onChange={(event) => { setDraft(event.target.value); setStatus(''); }} />
            </Field>
          </form>
        </Modal>
      )}
    </>
  );
}

export default function ProfilePage() {
  return (
    <AccountProfile role="SUPERVISOR" endpoint="supervisor/profile">
      {(profile) => <WorkDetails {...profile} />}
    </AccountProfile>
  );
}
