import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { CalendarClock, Notebook, UserPlus } from 'lucide-react';
import { getAllInterviewApi } from '../../../Api/HrApi/interviewApi';
import { acceptApplicant } from '../../../Api/HrApi/applicantsApi';
import { activeTraineeAccountApi } from '../../../Api/HrApi/traineesApi';
import Button from '../../../components/ui/Button';
import Loading from '../../../components/ui/Loading';
import HrPageActions from '../components/HrPageActions';
import Table from '../../../components/ui/Table';
import InterviewFeedbackModal from '../../../features/interviews/InterviewFeedbackModal';
import evaluationStyles from '../../../features/interviews/InterviewEvaluation.module.css';
import StatusBadge from '../components/StatusBadge';
import ScheduleInterviewModal from '../components/ScheduleInterviewModal';
import styles from './Pages.module.css';

export default function InterviewsPage() {
  const { t, i18n } = useTranslation('hr');
  const [search, setSearch] = useSearchParams();
  const feedback = search.get('feedback') ?? '';
  const [interviews, setInterviews] = useState([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [pendingId, setPendingId] = useState(null);
  const [appointment, setAppointment] = useState(null);

  const getAllInterviews = useCallback(async () => {
    try {
      const result = await getAllInterviewApi();
      setInterviews(result.data);
    } catch (error) {
      toast.error(error.response?.data?.message || t('interviewEvaluation:loadError'));
    }
  }, [t]);

  useEffect(() => {
    getAllInterviews().finally(() => setLoading(false));
  }, [getAllInterviews]);

  async function perform(id, action) {
    setPendingId(id);
    try {
      const result = await action(id);
      toast.success(result.message);
      setRefreshing(true);
      await getAllInterviews();
    } catch (error) {
      toast.error(error.response?.data?.message || error.message);
    } finally {
      setRefreshing(false);
      setPendingId(null);
    }
  }

  function showFeedback(id) {
    const next = new URLSearchParams(search);
    if (id === null) next.delete('feedback');
    else next.set('feedback', id);
    setSearch(next, { replace: id === null });
  }

  const columns = [
    {
      key: 'applicant', header: t('interviews.applicant'),
      render: (row) => <strong className={styles.strong}>{row.name}</strong>,
    },
    { key: 'supervisor', header: t('interviews.supervisor'), render: (row) => row.supervisor?.name ?? '—' },
    { key: 'time', header: t('interviews.dateTime') },
    { key: 'location', header: t('interviews.location') },
    {
      key: 'status', header: t('common:label.status'),
      render: (row) => <StatusBadge kind="applicant" status={row.status} />,
    },
    {
      key: 'rating', header: t('interviews.rating'),
      render: (row) => row.evaluation != null ? <span className={styles.good}>{row.evaluation} %</span>
        : <span className={styles.muted}>{t('interviews.pendingRating')}</span>,
    },
    {
      key: 'actions', header: t('common:label.actions'),
      render: (row) => (
        <div className={evaluationStyles.tableActions}>
          {row.status === 'for interview' && row.evaluation == null && row.interview_id &&
            row.starts_at && row.supervisor?.id && Number.isInteger(row.schedule_version) && (
              <Button size="sm" variant="secondary" icon={CalendarClock} onClick={() => setAppointment(row)}>
                {t('interviews.reschedule')}
              </Button>
          )}
          {row.interview_id && row.evaluation != null && (
            <Button size="sm" variant="secondary" icon={Notebook} onClick={() => showFeedback(row.interview_id)}>
              {t('interviewEvaluation:view')}
            </Button>
          )}
          {row.status === 'interviewed' && (
            <Button size="sm" variant="success" loading={pendingId === row.id} disabled={pendingId != null}
              onClick={() => perform(row.id, acceptApplicant)}>{t('interviews.finalAccept')}</Button>
          )}
          {row.status === 'accepted' && (
            <Button size="sm" variant="success" icon={UserPlus} loading={pendingId === row.id} disabled={pendingId != null}
              aria-label={t('interviews.activateAccount')}
              onClick={() => perform(row.id, (id) => activeTraineeAccountApi(id, i18n.language))} />
          )}
        </div>
      ),
    },
  ];

  return (
    <>
      {loading ? <Loading /> : (
        <>
          <HrPageActions update={refreshing} />
          <Table columns={columns} rows={interviews} emptyText={t('interviews.empty')} />
        </>
      )}
      {/^[1-9]\d*$/.test(feedback) && (
        <InterviewFeedbackModal key={feedback} interviewId={feedback} onClose={() => showFeedback(null)} />
      )}
      {appointment && (
        <ScheduleInterviewModal key={appointment.interview_id}
          applicant={{ id: appointment.id, name: appointment.name, supervisors: appointment.supervisor }}
          appointment={appointment} onClose={() => setAppointment(null)} update={getAllInterviews} />
      )}
    </>
  );
}
