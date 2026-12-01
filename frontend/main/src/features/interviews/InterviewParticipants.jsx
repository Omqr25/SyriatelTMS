import { useTranslation } from 'react-i18next';
import styles from './InterviewEvaluation.module.css';

export function InterviewValue({ label, value }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd><bdi>{value ?? '—'}</bdi></dd>
    </div>
  );
}

export default function InterviewParticipants({ details, positionField }) {
  const { t } = useTranslation('interviewEvaluation');

  return (
    <>
      <section className={styles.section}>
        <h4>{t('interviewer')}</h4>
        <dl className={styles.details}>
          <InterviewValue label={t('name')} value={details.interviewer_name} />
          <InterviewValue label={t('department')} value={details.department} />
          {!positionField && <InterviewValue label={t('position')} value={details.interviewer_position} />}
        </dl>
        {positionField}
      </section>
      <section className={styles.section}>
        <h4>{t('applicant')}</h4>
        <dl className={styles.details}>
          <InterviewValue label={t('name')} value={details.applicant_name} />
          <InterviewValue label={t('university')} value={details.university} />
          <InterviewValue label={t('specialization')} value={details.specialization} />
          <InterviewValue label={t('interviewDate')} value={details.interview_date} />
        </dl>
      </section>
    </>
  );
}
