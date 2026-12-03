import { useTranslation } from 'react-i18next';

export default function InterviewWindow({ interview, showDate = false }) {
  const { t, i18n } = useTranslation('hr');
  if (!interview.start_time || !interview.end_time) return interview.time ?? '—';

  const start = new Date(interview.start_time);
  const end = new Date(interview.end_time);
  const formatter = new Intl.DateTimeFormat(i18n.language, {
    ...(showDate && { dateStyle: 'medium' }), timeStyle: 'short', timeZone: 'Asia/Damascus',
  });

  return (
    <>
      <bdi>{formatter.formatRange(start, end)}</bdi>
      {' · '}{t('applicants.interviewMinutes', { count: interview.duration_minutes })}
    </>
  );
}
