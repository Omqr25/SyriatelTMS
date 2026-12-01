import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SetInterviewResult } from '../../Api/SupervisorApi/supervisorApi';
import Button from '../../components/ui/Button';
import { Field, Input, Textarea } from '../../components/ui/Field';
import Modal from '../../components/ui/Modal';
import InterviewParticipants from './InterviewParticipants';
import styles from './InterviewEvaluation.module.css';

const MAX_ENTITIES = 5;

export default function InterviewEvaluationModal({ interview, onClose, onSaved }) {
  const { t, i18n } = useTranslation('interviewEvaluation');
  const [rating, setRating] = useState('');
  const [recommendation, setRecommendation] = useState('');
  const [tour, setTour] = useState(false);
  const [entities, setEntities] = useState(['']);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const inFlight = useRef(false);
  const score = Number(rating);
  const showForm = rating !== '' && score >= 0 && score <= 100;
  const recommend = recommendation === 'accepted';

  async function submit(event) {
    event.preventDefault();
    if (inFlight.current || !showForm || !recommendation) return;

    const values = new FormData(event.currentTarget);
    const feedback = {
      interviewer_position: values.get('interviewer_position').trim(),
      strengths: values.get('strengths').trim(),
      weaknesses: values.get('weaknesses').trim(),
      recommendation,
      reason: values.get('reason').trim(),
      ...(recommend && (tour ? { tour_all_units: true } : { hosting_entities: entities.map((name) => name.trim()) })),
    };

    inFlight.current = true;
    setSaving(true);
    setError('');
    try {
      const result = await SetInterviewResult(interview.id, { evaluation: score, feedback }, i18n.language);
      onSaved(result.data);
    } catch (failure) {
      const response = failure.response?.data;
      setError(Object.values(response?.errors ?? {}).flat().find((message) => typeof message === 'string')
        ?? response?.message ?? t('saveError'));
    } finally {
      inFlight.current = false;
      setSaving(false);
    }
  }

  return (
    <Modal title={t('title')} onClose={() => !inFlight.current && onClose()}>
      <form className={styles.form} onSubmit={submit}>
        <Field label={t('rating')}>
          <Input type="number" min="0" max="100" step="0.01" required value={rating} disabled={saving}
            onChange={(event) => setRating(event.target.value)} />
        </Field>
        <fieldset aria-label={t('title')} className={styles.fields} hidden={!showForm} disabled={!showForm || saving}>
          <InterviewParticipants details={interview.evaluation_context ?? { applicant_name: interview.application.full_name }}
            positionField={<Field label={t('position')}><Input name="interviewer_position" maxLength={150} required /></Field>} />
          <section className={styles.section}>
            <h4>{t('feedback')}</h4>
            <Field label={t('strengths')}><Textarea name="strengths" maxLength={2000} required /></Field>
            <Field label={t('weaknesses')}><Textarea name="weaknesses" maxLength={2000} required /></Field>
            <fieldset className={styles.choice}>
              <legend>{t('recommendation')}</legend>
              {['accepted', 'not_accepted'].map((value) => (
                <label key={value} className={styles.option}>
                  <input type="radio" name="recommendation" value={value} checked={recommendation === value} required
                    onChange={() => setRecommendation(value)} />
                  {t(value)}
                </label>
              ))}
            </fieldset>
            <Field label={t('reason')}><Textarea name="reason" maxLength={2000} required /></Field>
          </section>
          {recommend && (
            <section className={styles.section}>
              <h4>{t('hosting')}</h4>
              <label className={styles.option}>
                <input type="checkbox" checked={tour} onChange={(event) => setTour(event.target.checked)} />
                {t('tour')}
              </label>
              {!tour && (
                <div className={styles.hosting}>
                  {entities.map((name, index) => (
                    <div className={styles.entity} key={index}>
                      <Field label={t('entity', { number: index + 1 })}>
                        <Input value={name} maxLength={150} required onChange={(event) => setEntities(
                          entities.map((current, position) => position === index ? event.target.value : current),
                        )} />
                      </Field>
                      {entities.length > 1 && <Button size="sm" variant="secondary" type="button"
                        aria-label={t('removeEntity', { number: index + 1 })}
                        onClick={() => setEntities(entities.filter((_, position) => position !== index))}>
                        {t('remove')}
                      </Button>}
                    </div>
                  ))}
                  {entities.length < MAX_ENTITIES && <Button size="sm" variant="secondary" type="button"
                    onClick={() => setEntities([...entities, ''])}>{t('addEntity')}</Button>}
                </div>
              )}
            </section>
          )}
        </fieldset>
        {error && <p role="alert" className={styles.error}>{error}</p>}
        <Button type="submit" disabled={!showForm} loading={saving}>{t('action.save', { ns: 'common' })}</Button>
      </form>
    </Modal>
  );
}
