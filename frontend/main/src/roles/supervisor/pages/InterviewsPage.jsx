import layout from "../../../components/layout/PageLayout.module.css";
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { Check, X } from 'lucide-react';
import { getMyInterview } from '../../../Api/SupervisorApi/supervisorApi';
import Button from '../../../components/ui/Button';
import Loading from '../../../components/ui/Loading';
import Table from '../../../components/ui/Table';
import InterviewEvaluationModal from '../../../features/interviews/InterviewEvaluationModal';
import evaluationStyles from '../../../features/interviews/InterviewEvaluation.module.css';
import styles from './Pages.module.css';

export default function InterviewsPage() {
  const { t } = useTranslation('hr');
  const [loading, setLoading] = useState(true);
  const [interviews, setInterviews] = useState([]);
  const [selection, setSelection] = useState(null);
  const [now, setNow] = useState(Date.now);
  const nextStart = interviews.reduce((next, row) => {
    const start = Date.parse(row.starts_at);
    return row.application.status === 'for interview' && start > now ? Math.min(next, start) : next;
  }, Infinity);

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

  useEffect(() => {
    if (!Number.isFinite(nextStart)) return;
    const delay = Math.min(2_147_483_647, Math.max(0, nextStart - Date.now()));
    const timeout = window.setTimeout(() => setNow(Date.now()), delay);
    return () => window.clearTimeout(timeout);
  }, [nextStart, now]);

  const columns = [
    {
      key: 'applicant', header: t('interviews.applicant'),
      render: (row) => <strong className={styles.strong}>{row.application.full_name}</strong>,
    },
    { key: 'time', header: t('interviews.dateTime') },
    { key: 'location', header: t('interviews.location') },
    {
      key: 'actions', header: t('common:label.actions'),
      render: (row) => {
        if (row.application.status !== 'for interview') return t('common:status.applicant.interviewed');
        const start = Date.parse(row.starts_at);
        if (!Number.isFinite(start)) return t('interviewEvaluation:startUnavailable');
        if (start > now) return t('interviewEvaluation:scheduled');
        return (
          <div className={evaluationStyles.tableActions}>
            <Button size="sm" variant="success" icon={Check}
              onClick={() => setSelection({ interview: row, recommendation: 'accepted' })}
              aria-label={t('interviewEvaluation:openAcceptance', { name: row.application.full_name })}>
              {t('interviewEvaluation:acceptAction')}
            </Button>
            <Button size="sm" variant="danger" icon={X}
              onClick={() => setSelection({ interview: row, recommendation: 'not_accepted' })}
              aria-label={t('interviewEvaluation:openRejection', { name: row.application.full_name })}>
              {t('interviewEvaluation:rejectAction')}
            </Button>
          </div>
        );
      },
    },
  ];

  if (loading) return <div data-page-scroll=""><Loading /></div>;

  return (
    <div className={layout.stack} data-page-scroll="">
      <Table columns={columns} rows={interviews} emptyText={t('interviews.empty')} />
      {selection && <InterviewEvaluationModal key={selection.interview.id} interview={selection.interview}
        initialRecommendation={selection.recommendation}
        onClose={() => setSelection(null)} onSaved={(saved) => {
          setInterviews((rows) => rows.map((row) => row.id === saved.id ? saved : row));
          setSelection(null);
          toast.success(t('interviewEvaluation:saved'));
        }} />}
    </div>
  );
}
