import { useCallback, useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useParams } from "react-router-dom";
import { CalendarDays, Clock } from "lucide-react";
import BackLink from "../../components/ui/BackLink";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card from "../../components/ui/Card";
import Loading from "../../components/ui/Loading";
import Modal from "../../components/ui/Modal";
import useEvaluationDiscardGuard from "../evaluation/useEvaluationDiscardGuard";
import SurveyQuestionField from "./SurveyQuestionField";
import { getTraineeSurvey, saveSurveyDraft, submitSurvey } from "./traineeSurveyApi";
import { effectiveSurveyStatus, statusTone, surveyTimeFormatter, traineeSurveysPath } from "./surveyPresentation";
import styles from "./TraineeSurveys.module.css";

const AUTOSAVE_DELAY = 1600;
const ANSWER_FIELDS = { text: "text_value", number: "numeric_value" };

function valuesFromSurvey(survey) {
  return Object.fromEntries((survey.response?.answers ?? []).map((answer) => [
    answer.question_id,
    answer.text_value ?? answer.numeric_value ?? answer.option_ids ?? "",
  ]));
}

function normalizeDecimal(value) {
  return value.replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
    .replace(/٫/g, ".")
    .replace(/−/g, "-");
}

function serializeAnswers(questions, values) {
  return questions.flatMap(({ id, type }) => {
    const value = values[id];
    if (Array.isArray(value)) return value.length ? [{ question_id: id, option_ids: value }] : [];
    if (typeof value !== "string" || !value.trim()) return [];
    const normalized = type === "number" ? normalizeDecimal(value.trim()) : value;
    return [{ question_id: id, [ANSWER_FIELDS[type]]: normalized }];
  });
}

function hasAnswer(value) {
  return typeof value === "string" ? value.trim().length > 0 : Boolean(value?.length);
}

function validationErrors(details, answers) {
  return Object.fromEntries(Object.entries(details.errors ?? {}).flatMap(([path, messages]) => {
    const [section, position] = path.split(".");
    const id = section === "questions" ? position : answers[position]?.question_id;
    return id ? [[id, messages[0]]] : [];
  }));
}

function Countdown({ remainingMs }) {
  const { t, i18n } = useTranslation("traineeSurvey");
  const remaining = Math.max(1, Math.ceil(remainingMs / 1000));
  const units = [
    ["day", Math.floor(remaining / 86400)],
    ["hour", Math.floor((remaining % 86400) / 3600)],
    ["minute", Math.floor((remaining % 3600) / 60)],
    ["second", remaining % 60],
  ];
  const number = new Intl.NumberFormat(i18n.language);
  const duration = units.filter(([, count]) => count > 0).slice(0, 2)
    .map(([unit, count]) => t(`duration.${unit}`, { value: number.format(count) })).join(" ");
  return (
    <p className={styles.countdown} data-urgent={remainingMs <= 7200000}>
      <Clock size={16} aria-hidden="true" />
      {t("countdown", { duration })}
    </p>
  );
}

function SurveyForm({ id }) {
  const { t, i18n } = useTranslation("traineeSurvey");
  const [survey, setSurvey] = useState(null);
  const [values, setValues] = useState({});
  const [savedValues, setSavedValues] = useState({});
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [loadVersion, setLoadVersion] = useState(0);
  const [now, setNow] = useState(Date.now);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState({});
  const [conflicted, setConflicted] = useState(false);
  const [confirmSubmit, setConfirmSubmit] = useState(false);
  const lastAttempt = useRef(null);
  const inFlight = useRef(false);

  useEffect(() => {
    const request = new AbortController();
    getTraineeSurvey(id, request.signal).then((result) => {
      if (request.signal.aborted) return;
      const initial = valuesFromSurvey(result);
      lastAttempt.current = null;
      setSurvey(result);
      setNow(Date.now());
      setValues(initial);
      setSavedValues(initial);
      setLoadError("");
      setError("");
      setFieldErrors({});
      setConflicted(false);
    }).catch((failure) => {
      if (request.signal.aborted) return;
      const status = failure.response?.status;
      setLoadError(status === 403 || status === 404 ? "unavailable" : "loadError");
    }).finally(() => {
      if (!request.signal.aborted) setLoading(false);
    });
    return () => request.abort();
  }, [id, loadVersion]);

  useEffect(() => {
    if (!survey?.can_respond) return undefined;
    const tick = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(tick);
  }, [survey?.can_respond]);

  const deadline = survey?.can_respond ? survey.closes_at : null;
  useEffect(() => {
    if (!deadline) return undefined;
    let request;
    function refreshDeadline() {
      if (document.visibilityState === "hidden" || inFlight.current) return;
      request?.abort();
      request = new AbortController();
      const { signal } = request;
      getTraineeSurvey(id, signal).then((latest) => {
        if (signal.aborted || inFlight.current) return;
        setSurvey((current) => current?.can_respond && current.closes_at === deadline
          ? { ...current, closes_at: latest.closes_at, status: latest.status, can_respond: latest.can_respond }
          : current);
      }).catch(() => {});
    }

    const cutoff = window.setTimeout(refreshDeadline, Math.min(2_147_483_647, Math.max(0, Date.parse(deadline) - Date.now())));
    const poll = window.setInterval(refreshDeadline, 30_000);
    window.addEventListener("focus", refreshDeadline);
    return () => {
      request?.abort();
      window.clearTimeout(cutoff);
      window.clearInterval(poll);
      window.removeEventListener("focus", refreshDeadline);
    };
  }, [id, deadline]);

  const remaining = Date.parse(survey?.closes_at) - now;
  const canRespond = survey?.can_respond && remaining > 0;
  const dirty = values !== savedValues;
  useEvaluationDiscardGuard(Boolean(canRespond && dirty), Boolean(busy), t("discard"));

  const persist = useCallback(async (action) => {
    if (inFlight.current || loading || conflicted || !survey?.can_respond || Date.parse(survey.closes_at) <= Date.now()) return;
    const answers = serializeAnswers(survey.questions, values);
    const payload = { answers, expected_revision: survey.response?.revision ?? 0 };
    inFlight.current = true;
    lastAttempt.current = values;
    setBusy(action);
    setError("");
    setFieldErrors({});
    try {
      const result = action === "submit" ? await submitSurvey(id, payload) : await saveSurveyDraft(id, payload);
      setSurvey(result);
      setSavedValues(values);
      if (action === "submit") setValues(valuesFromSurvey(result));
    } catch (failure) {
      const { data: details = {}, status } = failure.response ?? {};
      const reason = details.data?.reason ?? details.reason;
      if (status === 409) {
        setConflicted(true);
        setError(t(`conflict.${reason}`, { defaultValue: t("conflict.default") }));
      } else if (status === 422) {
        setFieldErrors(validationErrors(details, answers));
        setError(t("validationError"));
      } else {
        setError(t(action === "submit" ? "submitError" : "saveError"));
      }
    } finally {
      inFlight.current = false;
      setBusy("");
    }
  }, [conflicted, id, loading, survey, t, values]);

  useEffect(() => {
    if (!canRespond || !dirty || busy || conflicted || confirmSubmit || lastAttempt.current === values) return undefined;
    const timer = window.setTimeout(() => void persist("autosave"), AUTOSAVE_DELAY);
    return () => window.clearTimeout(timer);
  }, [busy, canRespond, confirmSubmit, conflicted, dirty, persist, values]);

  function reload() {
    if (canRespond && dirty && !window.confirm(t("discard"))) return;
    setLoading(true);
    setLoadError("");
    setLoadVersion((value) => value + 1);
  }

  function reviewSubmission(event) {
    event.preventDefault();
    if (busy || !canRespond || conflicted) return;
    const missing = survey.questions.filter((question) => question.required && !hasAnswer(values[question.id]));
    if (missing.length) {
      setError(t("validationError"));
      setFieldErrors(Object.fromEntries(missing.map(({ id: questionId }) => [questionId, t("answerRequired")])));
      return;
    }
    setConfirmSubmit(true);
  }

  function changeValue(questionId, value) {
    setValues((previous) => ({ ...previous, [questionId]: value }));
    if (fieldErrors[questionId]) setFieldErrors((previous) => ({ ...previous, [questionId]: undefined }));
  }

  const status = survey ? effectiveSurveyStatus(survey, now) : undefined;
  const isSubmitted = status === "submitted";
  const formatter = surveyTimeFormatter(i18n.language);
  const lastSaved = survey?.last_saved_at ?? survey?.response?.last_saved_at;
  const submittedAt = survey?.submitted_at ?? survey?.response?.submitted_at;

  return (
    <div className={styles.formPage} data-page-scroll="">
      <nav className={styles.formNavigation}><BackLink to={traineeSurveysPath}>{t("back")}</BackLink></nav>
      {loading && !survey && <Loading />}
      {loadError && (
        <Card className={styles.message} role="alert">
          <p>{t(loadError)}</p>
          {loadError !== "unavailable" && <Button variant="secondary" onClick={reload}>{t("retry")}</Button>}
        </Card>
      )}
      {survey && (
        <>
          <Card as="header" padded={false} className={styles.formOverview}>
            <div className={styles.formTitle}>
              <h1><bdi>{survey.title}</bdi></h1>
              <Badge tone={statusTone(status)}>{t(`status.${status}`)}</Badge>
            </div>
            {survey.description && <p className={styles.description}><bdi>{survey.description}</bdi></p>}
            {survey.closes_at && (
              <div className={styles.timing}>
                <div className={styles.deadline}>
                  <CalendarDays size={16} aria-hidden="true" />
                  <div>
                    <span>{t("deadlineLabel")}</span>
                    <time dateTime={survey.closes_at}><bdi>{formatter.format(new Date(survey.closes_at))}</bdi></time>
                  </div>
                </div>
                {canRespond && <Countdown remainingMs={remaining} />}
              </div>
            )}
            {survey.is_anonymous && <p>{t("anonymous")}</p>}
            {isSubmitted && submittedAt && (
              <p role="status">{t("receipt", { date: formatter.format(new Date(submittedAt)) })}</p>
            )}
            {status === "closed" && (
              <div className={styles.footer}>
                <p>{t("closed")}</p>
                <Button variant="secondary" size="sm" disabled={loading || Boolean(busy)} onClick={reload}>
                  {t("refresh")}
                </Button>
              </div>
            )}
          </Card>
          <form className={styles.answerForm} aria-label={survey.title} noValidate onSubmit={reviewSubmission}>
            {!(isSubmitted && survey.is_anonymous) && survey.questions.map((question, index) => (
              <SurveyQuestionField
                key={question.id}
                question={question}
                index={index}
                value={values[question.id]}
                error={fieldErrors[question.id]}
                disabled={!canRespond || conflicted || busy === "submit"}
                onChange={(value) => changeValue(question.id, value)}
              />
            ))}
            {error && (
              <Card className={styles.message}>
                <p className={styles.error} role="alert">{error}</p>
                {conflicted && <Button variant="secondary" size="sm" disabled={loading} onClick={reload}>{t("refresh")}</Button>}
              </Card>
            )}
            {canRespond && (
              <Card padded={false} className={styles.formFooter}>
                <p role="status">
                  {busy === "autosave" || busy === "draft" ? t("saving")
                    : lastSaved ? t("lastSaved", { date: formatter.format(new Date(lastSaved)) }) : t("draftHelp")}
                </p>
                <div className={styles.formActions}>
                  <Button type="submit" loading={busy === "submit"} disabled={Boolean(busy) || loading || conflicted}>
                    {t("submit")}
                  </Button>
                  <Button
                    variant="secondary"
                    loading={busy === "draft"}
                    disabled={Boolean(busy) || loading || conflicted}
                    onClick={() => void persist("draft")}
                  >
                    {t("saveDraft")}
                  </Button>
                </div>
              </Card>
            )}
          </form>
        </>
      )}
      {confirmSubmit && (
        <Modal size="small" title={t("confirmTitle")} onClose={() => setConfirmSubmit(false)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setConfirmSubmit(false)}>{t("cancel")}</Button>
              <Button
                disabled={!canRespond}
                onClick={() => {
                  setConfirmSubmit(false);
                  void persist("submit");
                }}
              >
                {t("submit")}
              </Button>
            </>
          }
        >
          <p>{t("confirmBody")}</p>
        </Modal>
      )}
    </div>
  );
}

export default function TraineeSurveyPage() {
  const { surveyId } = useParams();
  return <SurveyForm key={surveyId} id={surveyId} />;
}
