import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { Check } from 'lucide-react';
import { getMyInterview } from '../../../Api/SupervisorApi/supervisorApi';
import Button from '../../../components/ui/Button';
import Loading from '../../../components/ui/Loading';
import PageHeader from '../../../components/ui/PageHeader';
import Table from '../../../components/ui/Table';
import InterviewEvaluationModal from '../../../features/interviews/InterviewEvaluationModal';
import InterviewWindow from '../../../features/interviews/InterviewWindow';
import styles from './Pages.module.css';

export default function InterviewsPage() {
  const { t } = useTranslation('hr');
  const [loading, setLoading] = useState(true);
  const [interviews, setInterviews] = useState([]);
  const [interview, setInterview] = useState(null);

  useEffect(() => {
    let active = true;
    getMyInterview().then((result) => {
      if (active) setInterviews(result.data);
    }).catch(() => {
      if (active) toast.error(t('interviewEvaluation:loadError'));
    }).finally(() => {
      if (active) setLoading(false);
    });
    return () => { active = false; };
  }, [t]);

  const columns = [
    {
      key: 'applicant', header: t('interviews.applicant'),
      render: (row) => <strong className={styles.strong}>{row.application.full_name}</strong>,
    },
    { key: 'time', header: t('interviews.dateTime'), render: (row) => <InterviewWindow interview={row} showDate /> },
    { key: 'location', header: t('interviews.location') },
    {
      key: 'actions', header: t('common:label.actions'),
      render: (row) => row.application.status === 'for interview' ? (
        <Button size="sm" variant="success" icon={Check} onClick={() => setInterview(row)}
          aria-label={t('interviewEvaluation:open', { name: row.application.full_name })} />
      ) : t('common:status.applicant.interviewed'),
    },
  ];

  if (loading) return <Loading />;

  return (
    <>
      <PageHeader title={t('nav.interviews')} />
      <Table columns={columns} rows={interviews} emptyText={t('interviews.empty')} />
      {interview && <InterviewEvaluationModal key={interview.id} interview={interview}
        onClose={() => setInterview(null)} onSaved={(saved) => {
          setInterviews((rows) => rows.map((row) => row.id === saved.id ? saved : row));
          setInterview(null);
          toast.success(t('interviewEvaluation:saved'));
        }} />}
    </>
  );
}
