import TableActionButton from "../../../components/ui/TableActionButton";
import { useCallback, useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { Check, CalendarClock, Notebook, UserPlus, X } from 'lucide-react';
import { cancelInterviewApi, getAllInterviewApi } from '../../../Api/HrApi/interviewApi';
import { acceptApplicant } from '../../../Api/HrApi/applicantsApi';
import EnrollmentDialog from '../components/EnrollmentDialog';
import Button from '../../../components/ui/Button';
import Loading from '../../../components/ui/Loading';
import Modal from '../../../components/ui/Modal';
import HrPageActions from '../components/HrPageActions';
import PaginatedTable from '../../../components/ui/PaginatedTable';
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
  const [activation, setActivation] = useState(null);
  const [appointment, setAppointment] = useState(null);
  const [cancellation, setCancellation] = useState(null);
  const [cancelling, setCancelling] = useState(false);
  const [cancelError, setCancelError] = useState('');
  const cancelInFlight = useRef(false);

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

  async function perform(id, action, successMessage) {
    setPendingId(id);
    try {
      await action(id);
      toast.success(successMessage);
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

  async function confirmCancellation() {
    if (cancelInFlight.current) return;
    cancelInFlight.current = true;
    setCancelling(true);
    setCancelError('');
    try {
      const { id, interview_id, schedule_version } = cancellation;
      await cancelInterviewApi(id, interview_id, schedule_version, i18n.language);
      setInterviews((rows) => rows.filter((row) => row.id !== id));
      setCancellation(null);
      toast.success(t('interviews.cancelled'));
      await getAllInterviews();
    } catch (error) {
      setCancelError(error.response?.data?.message || t('interviews.cancelError'));
    } finally {
      cancelInFlight.current = false;
      setCancelling(false);
    }
  }

  const columns = [
    {
      key: 'name', header: t('interviews.applicant'),
      render: (row) => <strong className={styles.strong}>{row.name}</strong>,
    },
    { key: 'supervisor', sortValue: row => row.supervisor?.name, header: t('interviews.supervisor'), render: (row) => row.supervisor?.name ?? '—' },
    {
      key: 'date', sortValue: row => row.starts_at ?? row.time, compact: true, header: t('interviews.date'),
      render: (row) => <bdi>{row.starts_at?.slice(0, 10) || row.time?.split(' ')[0] || '—'}</bdi>,
    },
    {
      key: 'time', sortValue: row => row.starts_at?.slice(11, 16) || row.time?.split(' ')[1], compact: true, header: t('interviews.time'),
      render: (row) => <bdi>{row.starts_at?.slice(11, 16) || row.time?.split(' ')[1] || '—'}</bdi>,
    },
    { key: 'location', header: t('interviews.location') },
    {
      key: 'status', compact: true, header: t('common:label.status'),
      render: (row) => <StatusBadge kind="applicant" status={row.status} />,
    },
    {
      key: 'evaluation', compact: true, header: t('interviews.rating'),
      render: (row) => row.evaluation != null ? <span className={styles.good}>{row.evaluation} %</span>
        : <span className={styles.muted}>{t('interviews.pendingRating')}</span>,
    },
    {
      key: 'actions', align: 'center', compact: true, header: t('common:label.actions'),
      render: (row) => (
        <div className={evaluationStyles.tableActions}>
          {row.status === 'for interview' && row.evaluation == null && row.interview_id &&
            row.starts_at && row.supervisor?.id && Number.isInteger(row.schedule_version) && (
              <>
                <TableActionButton icon={CalendarClock} label={t('interviews.reschedule')} onClick={() => setAppointment(row)} />
                <TableActionButton variant="danger" icon={X}
                  label={t('interviews.cancelTitle', { name: row.name })}
                  onClick={() => { setCancelError(''); setCancellation(row); }} />
              </>
          )}
          {row.interview_id && row.evaluation != null && (
            <TableActionButton icon={Notebook} label={t('interviewEvaluation:view')} onClick={() => showFeedback(row.interview_id)} />
          )}
          {row.status === 'interviewed' && (
            <TableActionButton variant="success" icon={Check} label={t('interviews.finalAccept')}
              loading={pendingId === row.id} disabled={pendingId != null} onClick={() => perform(row.id, acceptApplicant, t("interviews.toast.accepted"))} />
          )}
          {row.status === 'accepted' && (
            <TableActionButton variant="success" icon={UserPlus} loading={pendingId === row.id} disabled={pendingId != null}
              label={t('interviews.activateAccount')}
              onClick={() => setActivation(row)} />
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
          <PaginatedTable defaultSortKey="date" targetId={interviews.find(row => String(row.interview_id) === feedback)?.id} columns={columns} rows={interviews} emptyText={t('interviews.empty')} />
        </>
      )}
      {/^[1-9]\d*$/.test(feedback) && (
        <InterviewFeedbackModal key={feedback} interviewId={feedback} onClose={() => showFeedback(null)} />
      )}
      {activation && <EnrollmentDialog applicant={activation} onClose={() => setActivation(null)}
        onSaved={() => { setActivation(null); getAllInterviews(); }} />}
      {appointment && (
        <ScheduleInterviewModal key={appointment.interview_id}
          applicant={{ id: appointment.id, name: appointment.name, supervisors: appointment.supervisor }}
          appointment={appointment} onClose={() => setAppointment(null)} update={getAllInterviews} />
      )}
      {cancellation && (
        <Modal size="small" title={t('interviews.cancelTitle', { name: cancellation.name })}
          onClose={() => { if (!cancelInFlight.current) setCancellation(null); }}
          footer={
            <>
              <Button variant="secondary" disabled={cancelling} onClick={() => setCancellation(null)}>
                {t('interviews.keepAppointment')}
              </Button>
              <Button variant="danger" loading={cancelling} onClick={confirmCancellation}>
                {t('interviews.confirmCancellation')}
              </Button>
            </>
          }
        >
          <div className={styles.interviewCancellation}>
            <p>{t('interviews.cancelPrompt')}</p>
            {cancelError && <p role="alert">{cancelError}</p>}
          </div>
        </Modal>
      )}
    </>
  );
}
