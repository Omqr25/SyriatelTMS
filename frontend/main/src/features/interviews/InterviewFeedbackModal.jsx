import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { getInterviewFeedback } from '../../Api/HrApi/interviewApi';
import Button from '../../components/ui/Button';
import Modal from '../../components/ui/Modal';
import InterviewParticipants, { InterviewValue } from './InterviewParticipants';
import styles from './InterviewEvaluation.module.css';

export default function InterviewFeedbackModal({ interviewId, onClose, savedRecord, children }) {
  const { t, i18n } = useTranslation('interviewEvaluation');
  const [result, setResult] = useState(null);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (savedRecord) return;
    const controller = new AbortController();
    getInterviewFeedback(interviewId, controller.signal, i18n.language).then((record) => {
      if (!controller.signal.aborted) setResult({ record });
    }).catch(() => {
      if (!controller.signal.aborted) setResult({ failed: true });
    });
    return () => controller.abort();
  }, [interviewId, attempt, i18n.language, savedRecord]);

  const record = savedRecord ?? result?.record;
  const feedback = record?.feedback;
  return (
    <Modal title={t('title')} onClose={onClose}>
      <div className={styles.review}>
        {children}
        {!savedRecord && !result && <p role="status">{t('loading')}</p>}
        {result?.failed && (
          <>
            <p role="alert" className={styles.error}>{t('loadError')}</p>
            <Button size="sm" variant="secondary" onClick={() => { setResult(null); setAttempt(attempt + 1); }}>
              {t('retry')}
            </Button>
          </>
        )}
        {record && (
          <>
            <dl className={styles.details}><InterviewValue label={t('rating')} value={record.evaluation} /></dl>
            {feedback ? (
              <>
                <InterviewParticipants details={feedback} />
                <section className={styles.section}>
                  <h4>{t('feedback')}</h4>
                  <dl className={`${styles.details} ${styles.reviewDetails}`}>
                    <InterviewValue label={t('strengths')} value={feedback.strengths} />
                    <InterviewValue label={t('weaknesses')} value={feedback.weaknesses} />
                    <InterviewValue label={t('recommendation')} value={t(feedback.recommendation)} />
                    <InterviewValue label={t('reason')} value={feedback.reason} />
                    {feedback.recommendation === 'accepted' && <InterviewValue label={t('hosting')}
                      value={feedback.tour_all_units ? t('tour') : (feedback.hosting_entities ?? []).join('\n')} />}
                  </dl>
                </section>
              </>
            ) : record.interview_note && (
              <dl className={styles.details}><InterviewValue label={t('legacyNote')} value={record.interview_note} /></dl>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}
