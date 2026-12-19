import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { getApplicantAnswers, supplementAnswers } from "../../../Api/HrApi/applicantsApi";
import Button from "../../../components/ui/Button";
import { Input, Select, Field } from "../../../components/ui/Field";
import styles from "./ApplicantDetailsModal.module.css";

export default function ApplicantAnswers({ applicationId, onSaved }) {
  const { t } = useTranslation("hr");
  const [result, setResult] = useState(null);

  useEffect(() => {
    const controller = new AbortController();
    getApplicantAnswers(applicationId, controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setResult(data);
      })
      .catch(() => {
        if (!controller.signal.aborted) setResult({ failed: true });
      });
    return () => controller.abort();
  }, [applicationId]);

  if (!result) return <p role="status">{t("applicationForm.loadingAnswers")}</p>;
  if (result.failed) return <p role="alert">{t("applicationForm.answersFailed")}</p>;
  return (
    <>
      <ApplicantAnswerList result={result} />
      {result.missing_questions?.map(question => (
        <MissingAnswer key={question.id} question={question}
          save={onSaved && (async (answer, source) => {
            const updated = await supplementAnswers(applicationId, [answer], source);
            // Concurrent saves can return out of order. Answers are append-only.
            setResult(current => current.answers.length > updated.answers.length ? current : updated);
            onSaved();
          })} />
      ))}
    </>
  );
}

export function ApplicantAnswerList({ result }) {
  const { t } = useTranslation("hr");
  if (result.application_form_id === null) return null;

  return (
    <section aria-label={t("applicationForm.answersTitle")}>
      <h5 className={styles.sub}>{t("applicationForm.answersTitle")}</h5>
      {result.answers.length === 0
        ? !result.missing_questions?.length && <p>{t("applicationForm.noAnswers")}</p>
        : (
          <dl className={styles.grid}>
            {result.answers.map((answer) => (
              <div key={answer.question_id}>
                <dt dir="auto">{answer.prompt}</dt>
                <dd dir="auto">
                  {answer.text_value ?? answer.numeric_value ?? answer.options.map(({ label }) => label).join(t("applicationForm.optionSeparator"))}
                </dd>
              </div>
            ))}
          </dl>
        )}
    </section>
  );
}

function MissingAnswer({ question, save }) {
  const { t } = useTranslation("hr");
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    const fields = new FormData(event.currentTarget);
    const answer = { question_id: question.id };
    if (question.type === "text") answer.text_value = fields.get("value").trim();
    else if (question.type === "number") answer.numeric_value = fields.get("value");
    else answer.option_ids = fields.getAll("value").map(Number);
    if (answer.text_value === "" || answer.option_ids?.length === 0) {
      setError(t("reuse.enterAnswer"));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await save(answer, fields.get("source"));
    } catch (failure) {
      const data = failure.response?.data;
      setError(Object.values(data?.errors ?? {}).flat()[0] || data?.message || t("reuse.saveFailed"));
      setBusy(false);
    }
  }

  return (
    <div className={styles.missing}>
      <div className={styles.missingRow}>
        <div>
          <strong dir="auto">{question.prompt}</strong>
          <div className={styles.incomplete}>{t("reuse.incomplete")}</div>
        </div>
        {save && !editing && (
          <Button size="sm" variant="secondary" onClick={() => setEditing(true)}>{t("reuse.complete")}</Button>
        )}
      </div>
      {editing && (
        <form className={styles.supplement} onSubmit={submit}>
          {question.type === "multiple_choice" ? (
            <fieldset>
              <legend>{t("reuse.answer")}</legend>
              {question.options.map(option => (
                <label key={option.id}>
                  <input type="checkbox" name="value" value={option.id} />
                  <bdi>{option.label}</bdi>
                </label>
              ))}
            </fieldset>
          ) : (
            <Field label={t("reuse.answer")} localizeValidation>
              {question.type === "single_choice" ? (
                <Select name="value" required defaultValue="">
                  <option value="">{t("reuse.choose")}</option>
                  {question.options.map(option => <option key={option.id} value={option.id}>{option.label}</option>)}
                </Select>
              ) : question.type === "number" ? (
                <Input name="value" required type="number" step="0.0001" min={question.min_value ?? undefined} max={question.max_value ?? undefined} />
              ) : (
                <Input name="value" required maxLength={100} dir="auto" />
              )}
            </Field>
          )}
          <Field label={t("reuse.source")} localizeValidation>
            <Select name="source" required defaultValue="">
              <option value="">{t("reuse.choose")}</option>
              {["phone", "email", "in_person", "document"].map(value =>
                <option key={value} value={value}>{t(`reuse.${value}`)}</option>)}
            </Select>
          </Field>
          <p>{t("reuse.permanent")}</p>
          {error && <p className={styles.incomplete} role="alert">{error}</p>}
          <div className={styles.files}>
            <Button type="submit" size="sm" loading={busy}>{t("common:action.save")}</Button>
            <Button size="sm" variant="secondary" disabled={busy} onClick={() => {
              setError(null);
              setEditing(false);
            }}>{t("common:action.cancel")}</Button>
          </div>
        </form>
      )}
    </div>
  );
}
