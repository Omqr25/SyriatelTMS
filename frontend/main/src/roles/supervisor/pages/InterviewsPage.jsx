import TableActionButton from "../../../components/ui/TableActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import { useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { Check, Eye, X } from 'lucide-react';
import { getMyInterview } from '../../../Api/SupervisorApi/supervisorApi';
import Loading from '../../../components/ui/Loading';
import PaginatedTable from '../../../components/ui/PaginatedTable';
import InterviewFeedbackModal from '../../../features/interviews/InterviewFeedbackModal';
import InterviewEvaluationModal from '../../../features/interviews/InterviewEvaluationModal';
import evaluationStyles from '../../../features/interviews/InterviewEvaluation.module.css';
import styles from './Pages.module.css';

export default function InterviewsPage() {
  const { t } = useTranslation('hr');
  const [query] = useSearchParams();
  const recordId = query.get('record');
  const record = useRef(null);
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

  useEffect(() => {
    if (!loading && recordId && record.current) {
      record.current.scrollIntoView?.({ block: 'center' });
      record.current.focus({ preventScroll: true });
    }
  }, [interviews, loading, recordId]);

  const columns = [
    {
      key: 'applicant', sortValue: row => row.application.full_name, header: t('interviews.applicant'),
      render: (row) => String(row.id) === recordId
        ? <strong ref={record} tabIndex={-1} className={styles.strong}>{row.application.full_name}</strong>
        : <strong className={styles.strong}>{row.application.full_name}</strong>,
    },
    { key: 'time', sortValue: row => row.starts_at ?? row.time, compact: true, header: t('interviews.dateTime') },
    { key: 'location', header: t('interviews.location') },
    {
      key: 'actions', align: 'center', compact: true, header: t('common:label.actions'),
      render: (row) => {
        if (row.evaluation != null) {
          return <TableActionButton icon={Eye} label={t('interviewEvaluation:view')}
            onClick={() => setSelection({ interview: row })} />;
        }
        if (row.application.status !== 'for interview') return t('common:status.applicant.interviewed');
        const start = Date.parse(row.starts_at);
        if (!Number.isFinite(start)) return t('interviewEvaluation:startUnavailable');
        if (start > now) return t('interviewEvaluation:scheduled');
        return (
          <div className={evaluationStyles.tableActions}>
            <TableActionButton variant="success" icon={Check}
              onClick={() => setSelection({ interview: row, recommendation: 'accepted' })}
              label={t('interviewEvaluation:openAcceptance', { name: row.application.full_name })} />
            <TableActionButton variant="danger" icon={X}
              onClick={() => setSelection({ interview: row, recommendation: 'not_accepted' })}
              label={t('interviewEvaluation:openRejection', { name: row.application.full_name })} />
          </div>
        );
      },
    },
  ];

  if (loading) return <div data-page-scroll=""><Loading /></div>;

  return (
    <div className={layout.stack} data-page-scroll="">
      <PaginatedTable defaultSortKey="time" targetId={recordId} columns={columns} rows={interviews} emptyText={t('interviews.empty')} />
      {selection?.interview.evaluation != null ? (
        <InterviewFeedbackModal savedRecord={selection.interview} onClose={() => setSelection(null)} />
      ) : selection && <InterviewEvaluationModal key={selection.interview.id} interview={selection.interview}
        initialRecommendation={selection.recommendation}
        onClose={() => setSelection(null)} onSaved={(saved) => {
          const position = saved.feedback?.interviewer_position;
          setInterviews((rows) => rows.map((row) => {
            if (row.id === saved.id) return saved;
            if (row.evaluation != null || !position) return row;
            return { ...row, evaluation_context: { ...row.evaluation_context, interviewer_position: position } };
          }));
          setSelection(null);
          toast.success(t('interviewEvaluation:saved'));
        }} />}
    </div>
  );
}
