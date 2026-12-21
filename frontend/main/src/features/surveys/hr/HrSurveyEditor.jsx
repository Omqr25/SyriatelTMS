import { useCallback, useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { programPhase } from "../../../roles/hr/workspace/programPresentation";
import { isFormDirty } from "../../../utils/formEquality";
import Button from "../../../components/ui/Button";
import DiscardChangesDialog from "../../../components/ui/DiscardChangesDialog";
import { Field, Input, Select, Textarea } from "../../../components/ui/Field";
import Modal from "../../../components/ui/Modal";
import useModalCloseGuard from "../../../hooks/useModalCloseGuard";
import { CohortField, SurveyCheckbox, SurveyQuestionFields } from "./HrSurveyFields";
import { SurveyFailure, SurveyPreview } from "./HrSurveySummary";
import HrSurveyAnalytics from "./HrSurveyAnalytics";
import { countEligibleSurveyTrainees, getSurvey, saveSurvey, surveyAction } from "./hrSurveyApi";
import { authoringFields, authoringPayload, damascusDateTimeInput, fromDamascusWallTime } from "./surveyFields";
import styles from "./HrSurveys.module.css";

function useLiveEligibleCount(program, includeCompleted) {
  const [reading, setReading] = useState(null);
  useEffect(() => {
    if (!program) return undefined;
    const request = new AbortController();
    countEligibleSurveyTrainees({
      training_program_id: program,
      include_completed_trainees: Number(includeCompleted),
    }, request.signal).then((value) => {
      if (!request.signal.aborted) setReading({ program, includeCompleted, value });
    }).catch(() => {
      if (!request.signal.aborted) setReading({ program, includeCompleted, failed: true });
    });
    return () => request.abort();
  }, [program, includeCompleted]);

  return reading?.program === program && reading?.includeCompleted === includeCompleted ? reading : null;
}

function AuthoringForm({ fields, setField, programs, nextKey, busy, submit, t }) {
  const eligible = useLiveEligibleCount(fields.training_program_id, fields.include_completed_trainees);
  return (
    <form id="hr-survey-draft" onSubmit={submit}>
      <fieldset disabled={busy} className={styles.plainFieldset}>
        <div className={styles.fields}>
          <Field label={t("titleField")}>
            <Input dir="auto" required maxLength={255} value={fields.title} onChange={(event) => setField("title", event.target.value)} />
          </Field>
          <CohortField programs={programs} title={t("cohort")} placeholder={t("selectCohort")}
            value={fields.training_program_id} required onChange={(event) => setField("training_program_id", event.target.value)} />
        </div>
        {fields.training_program_id && (
          <p role="status" className={styles.muted}>{eligible?.failed ? t("eligibilityFailed")
            : eligible ? t("eligible", { count: eligible.value }) : t("countingEligible")}</p>
        )}
        <Field label={t("description")}>
          <Textarea dir="auto" value={fields.description} maxLength={10000}
            onChange={(event) => setField("description", event.target.value)} />
        </Field>
        <div className={styles.fields}>
          <Field label={t("duration")}>
            <Input type="number" min="1" step="1" required value={fields.duration_value}
              onChange={(event) => setField("duration_value", event.target.value)} />
          </Field>
          <Field label={t("durationUnit")}>
            <Select value={fields.duration_unit} onChange={(event) => setField("duration_unit", event.target.value)}>
              <option value="h">{t("hours")}</option>
              <option value="d">{t("days")}</option>
            </Select>
          </Field>
        </div>
        <div className={styles.chips}>
          <SurveyCheckbox label={t("anonymous")} checked={fields.is_anonymous} onChange={(value) => setField("is_anonymous", value)} />
          <SurveyCheckbox label={t("includeCompleted")} checked={fields.include_completed_trainees}
            onChange={(value) => setField("include_completed_trainees", value)} />
          <SurveyCheckbox label={t("includeLateJoiners")} checked={fields.include_late_joiners}
            onChange={(value) => setField("include_late_joiners", value)} />
        </div>
        <SurveyQuestionFields questions={fields.questions} update={(value) => setField("questions", value)} nextKey={nextKey} t={t} />
      </fieldset>
    </form>
  );
}

function ActionButtons({ survey, dirty, busy, choose, t }) {
  if (!survey) return null;
  if (survey.status === "draft") {
    return (
      <>
        <Button variant="secondary" disabled={busy || dirty} onClick={() => choose("delete")}>{t("actions.delete")}</Button>
        <Button variant="dark" disabled={busy || dirty || !survey.questions?.length}
          onClick={() => choose("publish")}>{t("actions.publish")}</Button>
      </>
    );
  }
  const actions = {
    scheduled: ["unpublish", "cancel", "open_now"],
    open: ["deadline", "close"],
    closed: ["archive"],
  }[survey.status] ?? [];
  return actions.map((action) => (
    <Button key={action} variant="secondary" disabled={busy} onClick={() => choose(action)}>{t(`actions.${action}`)}</Button>
  ));
}

function LifecycleAction({ survey, action, busy, onSubmit, onCancel, t }) {
  const [startMode, setStartMode] = useState("now");
  const [opens, setOpens] = useState("");
  const [closes, setCloses] = useState("");
  const [cutoffMode, setCutoffMode] = useState("duration");
  const [dateError, setDateError] = useState(false);
  const minDateTime = damascusDateTimeInput(new Date());
  const publish = action === "publish";
  const setDeadline = action === "deadline";
  const schedule = publish && startMode === "scheduled";
  const isLaunch = publish || action === "open_now";
  const exactClose = isLaunch && cutoffMode === "exact";

  function submit(event) {
    event.preventDefault();
    const opensAt = schedule ? fromDamascusWallTime(opens) : undefined;
    const closesAt = exactClose || setDeadline ? fromDamascusWallTime(closes) : undefined;
    const now = Date.now();
    const minimum = setDeadline ? Math.max(now, Date.parse(survey.closes_at)) : Date.parse(opensAt) || now;
    if ((opensAt && Date.parse(opensAt) <= now) || (closesAt && Date.parse(closesAt) <= minimum)) {
      setDateError(true);
      return;
    }

    const endpoint = action === "open_now" ? "publish" : action === "cancel" ? "archive" : action;
    onSubmit(endpoint, {
      expected_revision: survey.revision,
      ...(isLaunch ? { start_mode: startMode, opens_at: opensAt, closes_at: closesAt } : {}),
      ...(setDeadline ? { closes_at: closesAt } : {}),
    });
  }

  return (
    <form className={styles.confirmation} onSubmit={submit}>
      <fieldset className={styles.plainFieldset} disabled={busy}>
        <strong>{t(`actions.${action}`)}</strong>
        <p>{t(`confirm.${action}`)}</p>
        {isLaunch && survey.eligible_count != null && (
          <p className={styles.muted}>{t("eligible", { count: survey.eligible_count })}</p>
        )}
        {publish && (
          <Field label={t("startMode")}>
            <Select value={startMode} onChange={(event) => { setStartMode(event.target.value); setDateError(false); }}>
              <option value="now">{t("immediately")}</option>
              <option value="scheduled">{t("schedule")}</option>
            </Select>
          </Field>
        )}
        {schedule && (
          <Field label={t("openingTime")}>
            <Input type="datetime-local" dir="ltr" required value={opens} min={minDateTime}
              onChange={(event) => { setOpens(event.target.value); setDateError(false); }} />
          </Field>
        )}
        {isLaunch && (
          <Field label={t("closingMode")}>
            <Select value={cutoffMode} onChange={(event) => { setCutoffMode(event.target.value); setDateError(false); }}>
              <option value="duration">{t("useDuration")}</option>
              <option value="exact">{t("exactClose")}</option>
            </Select>
          </Field>
        )}
        {(exactClose || setDeadline) && (
          <Field label={t("closingTime")}>
            <Input type="datetime-local" dir="ltr" required value={closes}
              min={schedule ? opens || minDateTime
                : setDeadline ? damascusDateTimeInput(new Date(survey.closes_at)) : minDateTime}
              onChange={(event) => { setCloses(event.target.value); setDateError(false); }} />
          </Field>
        )}
        {dateError && <p className={styles.error} role="alert">{t("invalidWindow")}</p>}
        <div className={styles.actions}>
          <Button variant="secondary" onClick={onCancel}>{t("cancelAction")}</Button>
          <Button type="submit" loading={busy}>{t(
            publish && schedule ? "schedule" : isLaunch ? "publishAndNotify" : `actions.${action}`,
          )}</Button>
        </div>
      </fieldset>
    </form>
  );
}

export default function HrSurveyEditor({ id, programs, availablePrograms, onClose, onChanged }) {
  const { t, i18n } = useTranslation("hrSurvey");
  const locale = i18n.resolvedLanguage;
  const key = useRef(0);
  const nextKey = useCallback(() => ++key.current, []);
  const [survey, setSurvey] = useState(null);
  const [fields, setFields] = useState(() => authoringFields(null, nextKey));
  const [initial, setInitial] = useState(fields);
  const [loading, setLoading] = useState(id != null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [loadError, setLoadError] = useState(null);
  const [version, reload] = useState(0);
  const [action, setAction] = useState(null);
  const [notice, setNotice] = useState(null);
  const inFlight = useRef(false);
  const storedId = useRef(id);
  const program = programs.find(({ id }) => id === survey?.training_program_id);
  const readOnly = Boolean(program && !availablePrograms.some(({ id }) => id === program.id));
  const editable = !readOnly && (!survey || survey.status === "draft");
  const dirty = editable && isFormDirty(initial, fields);
  const guard = useModalCloseGuard({ isDirty: dirty, isSubmitting: busy, onClose });

  const accept = useCallback((nextSurvey) => {
    storedId.current = nextSurvey.id;
    const nextFields = authoringFields(nextSurvey, nextKey);
    setSurvey(nextSurvey);
    setFields(nextFields);
    setInitial(nextFields);
    setAction(null);
  }, [nextKey]);

  useEffect(() => {
    if (storedId.current == null) return undefined;
    const request = new AbortController();
    setLoading(true);
    setLoadError(null);
    getSurvey(storedId.current, request.signal).then((value) => {
      if (!request.signal.aborted) accept(value);
    }).catch((reason) => {
      if (!request.signal.aborted) setLoadError(reason);
    }).finally(() => {
      if (!request.signal.aborted) setLoading(false);
    });
    return () => request.abort();
  }, [id, version, accept]);

  function setField(name, value) {
    setError(null);
    setNotice(null);
    setAction(null);
    const completed = name === "training_program_id" && programs.some((program) =>
      String(program.id) === value && programPhase(program) === "completed");
    setFields((current) => ({ ...current, [name]: value, ...(completed ? { include_completed_trainees: true } : {}) }));
  }

  function retry() {
    if (dirty && !window.confirm(t("discardForReload"))) return;
    setError(null);
    setNotice(null);
    reload((value) => value + 1);
  }

  async function run(request) {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const nextSurvey = await request();
      onChanged();
      if (nextSurvey == null) guard.forceClose();
      else {
        accept(nextSurvey);
        setNotice(t("saved"));
      }
      toast.success(t("saved"));
    } catch (reason) {
      setError(reason);
      const response = reason.response?.data;
      const messages = Object.values(response?.errors ?? {}).flat();
      const stale = response?.reason === "survey_stale" || response?.data?.reason === "survey_stale"
        || response?.code === "survey_stale";
      toast.error(messages.length > 0 ? messages.join(" ") : stale ? t("stale") : response?.message ?? t("requestFailed"));
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  function save(event) {
    event.preventDefault();
    if (dirty && fields.training_program_id) run(() => saveSurvey(survey?.id, authoringPayload(fields, survey?.revision), locale));
  }

  const title = survey ? survey.title : t("newSurvey");
  const canView = !loading && !loadError;
  const showAnalytics = ["open", "closed", "archived"].includes(survey?.status) && Boolean(survey?.published_at);

  return (
    <>
      <Modal title={title} {...guard.modalProps} dialogClassName={styles.dialog}>
        <div className={styles.stack}>
          {loading && <p role="status">{t("loading")}</p>}
          <SurveyFailure error={loadError} t={t} onReload={retry} />
          {canView && (
            <>
              {editable
                ? <AuthoringForm fields={fields} setField={setField} programs={availablePrograms}
                    nextKey={nextKey} busy={busy} submit={save} t={t} />
                : <SurveyPreview survey={survey} t={t} locale={locale} />}
              <SurveyFailure error={error} t={t} onReload={survey && error?.response?.status === 409 ? retry : undefined} />
              {notice && <p role="status" className={styles.saved}>{notice}</p>}
              {action && <LifecycleAction key={action} survey={survey} action={action} busy={busy} t={t}
                onCancel={() => { setAction(null); setError(null); }}
                onSubmit={(endpoint, data) => run(() => surveyAction(survey.id, endpoint, data, locale))} />}
              {!action && !readOnly && (
                <div className={styles.actions}>
                  {editable && <Button type="submit" form="hr-survey-draft" loading={busy} disabled={!dirty}>{t("saveDraft")}</Button>}
                  <ActionButtons survey={survey} busy={busy} dirty={dirty}
                    choose={(value) => { setError(null); setNotice(null); setAction(value); }} t={t} />
                </div>
              )}
              {showAnalytics && <HrSurveyAnalytics key={survey.id} id={survey.id} status={survey.status} t={t} locale={locale} />}
            </>
          )}
        </div>
      </Modal>
      <DiscardChangesDialog {...guard.dialogProps} />
    </>
  );
}
