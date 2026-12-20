import Button from "../../../components/ui/Button";
import Badge from "../../../components/ui/Badge";
import { formatSurveyDate } from "./surveyFields";
import styles from "./HrSurveys.module.css";

const tones = {
  draft: "neutral",
  scheduled: "blue",
  open: "green",
  closed: "neutral",
  archived: "neutral",
};

export function SurveyStatus({ survey, t }) {
  return <Badge tone={tones[survey.status]}>{t(`status.${survey.status}`)}</Badge>;
}

export function SurveySummary({ survey, t, locale }) {
  return (
    <div className={styles.stack}>
      <div className={styles.chips}>
        <SurveyStatus survey={survey} t={t} />
        {survey.is_anonymous && <Badge tone="blue">{t("anonymous")}</Badge>}
        {survey.training_program?.name && <bdi>{survey.training_program.name}</bdi>}
      </div>
      <div className={styles.chips}>
        {survey.opens_at && <span>{t("opens", { date: formatSurveyDate(survey.opens_at, locale) })}</span>}
        {survey.closes_at && <span>{t("closes", { date: formatSurveyDate(survey.closes_at, locale) })}</span>}
      </div>
      {survey.description && <p className={styles.preWrap} dir="auto">{survey.description}</p>}
    </div>
  );
}

export function SurveyPreview({ survey, t, locale }) {
  return (
    <>
      <SurveySummary survey={survey} t={t} locale={locale} />
      {survey.questions?.length > 0 && (
        <ol className={styles.preview}>
          {survey.questions.map((question) => (
            <li key={question.id}>
              <strong dir="auto">{question.prompt}</strong>
              <div className={styles.chips}>
                <span>{t(`typeLabels.${question.type}`)}</span>
                {question.required && <Badge>{t("required")}</Badge>}
                {question.type === "text" && question.max_length != null
                  && <span>{t("characterLimit", { count: question.max_length })}</span>}
                {question.min_value != null && <span>{t("minReading", { value: question.min_value })}</span>}
                {question.max_value != null && <span>{t("maxReading", { value: question.max_value })}</span>}
              </div>
              {question.helper_text && <p dir="auto">{question.helper_text}</p>}
              {question.options?.length > 0 && (
                <ul>{question.options.map(({ id, label }) => <li key={id} dir="auto">{label}</li>)}</ul>
              )}
            </li>
          ))}
        </ol>
      )}
    </>
  );
}

export function SurveyFailure({ error, t, onReload }) {
  if (!error) return null;
  const response = error.response?.data;
  const messages = Object.values(response?.errors ?? {}).flat();
  const stale = response?.reason === "survey_stale" || response?.data?.reason === "survey_stale"
    || response?.code === "survey_stale";
  return (
    <div className={styles.error} role="alert">
      {messages.length > 0
        ? <ul>{messages.map((message, index) => <li key={index}>{message}</li>)}</ul>
        : <p>{stale ? t("stale") : response?.message ?? t("requestFailed")}</p>}
      {onReload && <Button size="sm" variant="ghost" onClick={onReload}>{t("reload")}</Button>}
    </div>
  );
}
