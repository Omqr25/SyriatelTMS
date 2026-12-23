import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { ClipboardList } from 'lucide-react';
import { SetInterviewResult } from '../../Api/SupervisorApi/supervisorApi';
import Button from '../../components/ui/Button';
import { Field, Input, Textarea } from '../../components/ui/Field';
import DiscardChangesDialog from '../../components/ui/DiscardChangesDialog';
import Modal from '../../components/ui/Modal';
import useModalCloseGuard from '../../hooks/useModalCloseGuard';
import InterviewParticipants from './InterviewParticipants';
import styles from './InterviewEvaluation.module.css';

const MAX_ENTITIES = 5;

const INITIAL_VALUES = {
  rating: '',
  strengths: '',
  weaknesses: '',
  reason: '',
  tour: false,
  entities: [''],
};

function parseRating(value) {
  const normalized = value.trim()
    .replace(/[٠-٩]/g, (digit) => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
    .replace(/[۰-۹]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit))
    .replace(/[,٫]/g, '.');

  if (!/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(normalized)) return null;

  const score = Number(normalized);
  return score <= 100 ? score : null;
}

export default function InterviewEvaluationModal({ interview, initialRecommendation, onClose, onSaved }) {
  const { t, i18n } = useTranslation('interviewEvaluation');
  const [rating, setRating] = useState('');
  const [ratingInvalid, setRatingInvalid] = useState(false);
  const [showForm, setShowForm] = useState(false);
  const needsPosition = !interview.evaluation_context?.interviewer_position?.trim();
  const [interviewerPosition, setInterviewerPosition] = useState('');
  const [strengths, setStrengths] = useState('');
  const [weaknesses, setWeaknesses] = useState('');
  const [recommendation, setRecommendation] = useState(initialRecommendation);
  const [reason, setReason] = useState('');
  const [tour, setTour] = useState(false);
  const [entities, setEntities] = useState(['']);
  const [saving, setSaving] = useState(false);
  const [submitted, setSubmitted] = useState(false);
  const [error, setError] = useState('');
  const inFlight = useRef(false);
  const form = useRef(null);
  const ratingErrorId = useId();
  const recommend = recommendation === 'accepted';
  const initialValues = useMemo(() => ({
    ...INITIAL_VALUES,
    interviewer_position: '',
    recommendation: initialRecommendation,
  }), [initialRecommendation]);

  const currentValues = useMemo(() => ({
    rating,
    interviewer_position: interviewerPosition,
    strengths,
    weaknesses,
    recommendation,
    reason,
    tour,
    entities,
  }), [rating, interviewerPosition, strengths, weaknesses, recommendation, reason, tour, entities]);

  const guard = useModalCloseGuard({
    isOpen: !submitted,
    initialValues,
    currentValues,
    onClose,
    isSubmitting: saving,
  });

  useEffect(() => {
    const firstField = needsPosition ? 'interviewer_position' : 'strengths';
    form.current.elements.namedItem(showForm ? firstField : 'evaluation').focus();
  }, [showForm, needsPosition]);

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

    const feedback = {
      ...(needsPosition && { interviewer_position: interviewerPosition.trim() }),
      strengths: strengths.trim(),
      weaknesses: weaknesses.trim(),
      recommendation,
      reason: reason.trim(),
      ...(recommend && (tour ? { tour_all_units: true } : { hosting_entities: entities.map((name) => name.trim()) })),
    };

    inFlight.current = true;
    setSaving(true);
    setError('');
    try {
      const result = await SetInterviewResult(interview.id, { evaluation: score, feedback }, i18n.language);
      setSubmitted(true);
      onSaved(result.data);
    } catch (failure) {
      const response = failure.response?.data;
      const message = Object.values(response?.errors ?? {}).flat().find((entry) => typeof entry === 'string')
        ?? response?.message ?? t('saveError');
      setError(message);
      toast.error(message);
    } finally {
      inFlight.current = false;
      setSaving(false);
    }
  }

  return (
    <>
      <Modal title={t('title')} {...guard.modalProps}>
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
              positionField={needsPosition && <Field label={t('position')} help={t('savePosition')}><Input name="interviewer_position" value={interviewerPosition} maxLength={150} required onChange={(event) => setInterviewerPosition(event.target.value)} /></Field>} />
            <section className={styles.section}>
              <h4>{t('feedback')}</h4>
              <Field label={t('strengths')}><Textarea name="strengths" value={strengths} maxLength={2000} required onChange={(event) => setStrengths(event.target.value)} /></Field>
              <Field label={t('weaknesses')}><Textarea name="weaknesses" value={weaknesses} maxLength={2000} required onChange={(event) => setWeaknesses(event.target.value)} /></Field>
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
              <Field label={t('reason')}><Textarea name="reason" value={reason} maxLength={2000} required onChange={(event) => setReason(event.target.value)} /></Field>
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
      <DiscardChangesDialog {...guard.dialogProps} />
    </>
  );
}
