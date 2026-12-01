import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ClipboardList } from 'lucide-react';
import { SetInterviewResult } from '../../Api/SupervisorApi/supervisorApi';
import Button from '../../components/ui/Button';
import { Field, Input, Textarea } from '../../components/ui/Field';
import Modal from '../../components/ui/Modal';
import InterviewParticipants from './InterviewParticipants';
import styles from './InterviewEvaluation.module.css';

const MAX_ENTITIES = 5;

function parseRating(value) {
  const normalized = value.trim()
    .replace(/[٠-٩]/g, (digit) => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
    .replace(/[۰-۹]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit))
    .replace(/[,٫]/g, '.');

  if (!/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(normalized)) return null;

  const score = Number(normalized);
  return score <= 100 ? score : null;
}

export default function InterviewEvaluationModal({ interview, onClose, onSaved }) {
  const { t, i18n } = useTranslation('interviewEvaluation');
  const [rating, setRating] = useState('');
  const [ratingInvalid, setRatingInvalid] = useState(false);
  const [showForm, setShowForm] = useState(false);
  const [recommendation, setRecommendation] = useState('');
  const [tour, setTour] = useState(false);
  const [entities, setEntities] = useState(['']);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const inFlight = useRef(false);
  const form = useRef(null);
  const ratingErrorId = useId();
  const recommend = recommendation === 'accepted';

  useEffect(() => {
    form.current.elements.namedItem(showForm ? 'interviewer_position' : 'evaluation').focus();
  }, [showForm]);

  async function submit(event) {
    event.preventDefault();
    if (inFlight.current) return;

    const score = parseRating(rating);
    if (score === null) {
      setRatingInvalid(true);
      event.currentTarget.elements.namedItem('evaluation').focus();
      return;
    }
    if (!showForm) {
      setShowForm(true);
      return;
    }
    if (!recommendation) return;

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
      <form ref={form} className={styles.form} onSubmit={submit}>
        <div className={showForm ? styles.ratingStep : `${styles.ratingStep} ${styles.ratingStepWithAction}`}>
          <Field label={t('rating')}>
            <Input type="text" inputMode="decimal" name="evaluation" autoComplete="off" value={rating} disabled={saving}
              placeholder={t('ratingRange')} aria-required="true" aria-invalid={ratingInvalid}
              aria-describedby={ratingInvalid ? ratingErrorId : undefined}
              onChange={(event) => { setRating(event.target.value); setRatingInvalid(false); }} />
          </Field>
          {!showForm && <Button type="submit" icon={ClipboardList} className={styles.openForm}>
            {t('openForm')}
          </Button>}
          {ratingInvalid && <p id={ratingErrorId} role="alert" className={styles.error}>{t('invalidRating')}</p>}
        </div>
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
        {showForm && <Button type="submit" loading={saving}>{t('action.save', { ns: 'common' })}</Button>}
      </form>
    </Modal>
  );
}
