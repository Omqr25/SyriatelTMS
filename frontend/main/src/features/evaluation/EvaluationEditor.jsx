import BackLink from "../../components/ui/BackLink";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { useNavigate, useParams } from "react-router-dom";
import {
  createEvaluationApi, createReEvaluationApi, getEvaluationFormApi,
} from "../../Api/SupervisorApi/supervisorApi";
import Button from "../../components/ui/Button";
import Card from "../../components/ui/Card";
import { Field, Select, Textarea } from "../../components/ui/Field";
import Loading from "../../components/ui/Loading";
import Modal from "../../components/ui/Modal";
import PageHeader from "../../components/ui/PageHeader";
import CriterionInfo from "./CriterionInfo";
import EvaluationProfile from "./EvaluationProfile";
import useEvaluationDiscardGuard from "./useEvaluationDiscardGuard";
import { TableHead } from "../../components/ui/Table";
import { useTableSort } from "../../components/ui/useTableSort";
import tableStyles from "../../components/ui/Table.module.css";
import styles from "./Evaluation.module.css";

const RATINGS = [1, 2, 3, 4, 5];

function summarize(criteria, entries) {
  let total = 0;
  let weighted = 0;
  let answered = 0;

  for (const criterion of criteria) {
    const rating = Number(entries[criterion.id]?.rating);
    if (!rating) continue;
    const weight = Math.round(Number(criterion.weight) * 10000);
    weighted += rating * weight;
    total += weight;
    answered += 1;
  }

  const round = (factor) => (Math.floor((weighted * factor + Math.floor(total / 2)) / total) / 100).toFixed(2);
  const ready = total > 0 && answered === criteria.length;
  return { answered, rating: ready ? round(100) : null, percentage: ready ? round(2000) : null };
}

export default function EvaluationEditor({ isReevaluation = false }) {
  const { id } = useParams();
  const navigate = useNavigate();
  const { t, i18n } = useTranslation("evaluation");
  const locale = i18n.resolvedLanguage;
  const returnPath = isReevaluation ? "/supervisor/evaluations?tab=reevaluation" : "/supervisor/evaluations";
  const [form, setForm] = useState(null);
  const [entries, setEntries] = useState({});
  const [generalNotes, setGeneralNotes] = useState("");
  const [hiring, setHiring] = useState("");
  const [attempt, setAttempt] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [conflict, setConflict] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [error, setError] = useState("");
  const [validation, setValidation] = useState(false);
  const dirty = Boolean(Object.keys(entries).length || generalNotes || hiring);

  useEvaluationDiscardGuard(dirty, busy, t("discard"));

  useEffect(() => {
    setForm(null);
    setEntries({});
    setGeneralNotes("");
    setHiring("");
    setConflict(false);
  }, [id, isReevaluation]);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setError("");
    getEvaluationFormApi(id, isReevaluation, locale, controller.signal).then(({ data }) => {
      if (controller.signal.aborted) return;
      setForm(data);
      setEntries({});
      setValidation(false);
      setConflict(false);
    }).catch(() => {
      if (!controller.signal.aborted) setError(t("loadError"));
    }).finally(() => {
      if (!controller.signal.aborted) setLoading(false);
    });

    return () => controller.abort();
    // Changing language must not reload the same bilingual payload and discard entered ratings.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id, isReevaluation, attempt]);

  const criteria = form?.criteria ?? [];
  const summary = summarize(criteria, entries);
  const complete = summary.answered === criteria.length;
  const noteMissing = (entry) => ["1", "2"].includes(entry.rating) && !entry.note?.trim();
  const allNotesPresent = criteria.every(({ id: criterionId }) => !noteMissing(entries[criterionId] ?? {}));

  function change(criterionId, field, value) {
    setEntries((previous) => ({
      ...previous,
      [criterionId]: { ...previous[criterionId], [field]: value },
    }));
  }

  function cancel() {
    if (!busy && (!dirty || window.confirm(t("discard")))) navigate(returnPath);
  }

  function review(event) {
    event.preventDefault();
    if (busy || conflict || loading || !form) return;
    setValidation(true);
    if (!complete || !allNotesPresent || !hiring) {
      event.currentTarget.querySelector(":invalid")?.focus();
      return;
    }
    setError("");
    setConfirming(true);
  }

  async function submit() {
    if (busy || !confirming || conflict) return;
    setBusy(true);
    const payload = {
      catalog_token: form.catalog_token,
      answers: criteria.map(({ id: criterionId }) => ({
        criterion_id: criterionId,
        rating: Number(entries[criterionId].rating),
        note: entries[criterionId].note?.trim() || null,
      })),
      general_notes: generalNotes.trim() || null,
      potential_for_hiring: hiring === "yes",
    };
    try {
      await (isReevaluation ? createReEvaluationApi : createEvaluationApi)(id, payload, locale);
      toast.success(t("savedTitle"));
      navigate(returnPath, { replace: true });
    } catch (failure) {
      const response = failure.response;
      const message = response?.data?.message || t("submitError");
      setConflict(response?.status === 409);
      setError(message);
      toast.error(message);
      setConfirming(false);
    } finally {
      setBusy(false);
    }
  }

  const criterionName = row => locale === "ar" ? row.name_ar : row.name_en;
  const columns = [
    { key: "criterion", header: t("criterion"), sortValue: criterionName },
    { key: "rating", header: t("rating"), sortValue: row => entries[row.id]?.rating },
    { key: "notes", header: t("notes"), sortValue: row => entries[row.id]?.note },
  ];
  const { rows, sort, onSort } = useTableSort(criteria, columns);
  const score = (
    <dl className={styles.results} aria-live="polite">
      <div><dt>{t("overall")}</dt><dd><bdi>{summary.rating === null ? "—" : summary.rating + " / 5"}</bdi></dd></div>
      <div><dt>{t("percentage")}</dt><dd><bdi>{summary.percentage === null ? "—" : summary.percentage + "%"}</bdi></dd></div>
    </dl>
  );

  return (
    <section className={styles.page} data-page-scroll="">
      <PageHeader title={t("title")} action={
        <BackLink onClick={cancel} disabled={busy}>{t("backToEvaluations")}</BackLink>
      } />
      {loading ? <Loading /> : (
        <>
          {error && <p role="alert" className={styles.error}>{error}</p>}
          {conflict && (
            <div className={styles.retry}>
              <p>{t("reloadHint")}</p>
              <Button variant="secondary" onClick={() => setAttempt((value) => value + 1)}>{t("reload")}</Button>
            </div>
          )}
          {!form ? (
            <div className={styles.actions}>
              <Button variant="secondary" onClick={cancel}>{t("common:action.cancel")}</Button>
              <Button onClick={() => setAttempt((value) => value + 1)}>{t("reload")}</Button>
            </div>
          ) : (
            <form className={styles.page} onSubmit={review} noValidate>
              <Card className={styles.metadata}>
                <EvaluationProfile profile={form.profile} date={form.date} />
                {form.request_reason && <p><strong>{t("requestReason")}</strong> {form.request_reason}</p>}
              </Card>
              <div className={tableStyles.wrap}>
                <table className={`${tableStyles.table} ${styles.editorTable}`}>
                  <colgroup><col /><col /><col /><col /></colgroup>
                  <TableHead columns={columns} sort={sort} onSort={onSort} />
                  <tbody>
                    {rows.map((criterion, index) => {
                      const entry = entries[criterion.id] ?? {};
                      const name = criterionName(criterion);
                      const description = locale === "ar" ? criterion.description_ar : criterion.description_en;
                      const requiresNote = ["1", "2"].includes(entry.rating);
                      const ratingError = validation && !entry.rating;
                      const noteError = validation && noteMissing(entry);
                      return (
                        <tr key={criterion.id}>
                          <td className={tableStyles.number}>{index + 1}</td>
                          <td><strong>{name}</strong> <CriterionInfo name={name} description={description} /></td>
                          <td>
                            <span className={styles.mobileLabel}>{t("rating")}</span>
                            <Select aria-label={t("ratingFor", { name })} value={entry.rating ?? ""}
                              onChange={(event) => change(criterion.id, "rating", event.target.value)}
                              required aria-invalid={ratingError} aria-describedby={ratingError ? `rating-${criterion.id}` : undefined}>
                              <option value="" disabled>{t("selectRating")}</option>
                              {RATINGS.map((value) => <option key={value} value={value}>{value}</option>)}
                            </Select>
                            {ratingError && <p id={`rating-${criterion.id}`} className={styles.error}>{t("invalidRating")}</p>}
                          </td>
                          <td>
                            <span className={styles.mobileLabel}>{t("notes")}</span>
                            <Textarea aria-label={t("notesFor", { name })} rows={2} maxLength={1000}
                              value={entry.note ?? ""} onChange={(event) => change(criterion.id, "note", event.target.value)}
                              required={requiresNote} aria-invalid={noteError} aria-describedby={requiresNote ? `note-${criterion.id}` : undefined} />
                            {requiresNote && <p id={`note-${criterion.id}`} className={noteError ? styles.error : styles.help}>{t("requiredNotes")}</p>}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              <Card className={styles.footer}>
                {score}
                <p className={styles.help}>{t("provisional", { answered: summary.answered, count: criteria.length })}</p>
                <div className={styles.hiring}>
                  <Field label={t("hiring")}>
                    <Select value={hiring} onChange={(event) => setHiring(event.target.value)} required
                      aria-invalid={validation && !hiring} aria-describedby={validation && !hiring ? "hiring-error" : undefined}>
                      <option value="" disabled>{t("selectAnswer")}</option>
                      <option value="yes">{t("yes")}</option>
                      <option value="no">{t("no")}</option>
                    </Select>
                  </Field>
                  {validation && !hiring && <p id="hiring-error" className={styles.error}>{t("requiredHiring")}</p>}
                </div>
                <Field label={t("optionalGeneralNotes")}>
                  <Textarea rows={2} maxLength={1000} value={generalNotes} onChange={(event) => setGeneralNotes(event.target.value)} />
                </Field>
                <div className={styles.actions}>
                  <Button variant="secondary" onClick={cancel} disabled={busy}>{t("common:action.cancel")}</Button>
                  <Button type="submit" disabled={conflict} loading={busy}>{t("submit")}</Button>
                </div>
              </Card>
            </form>
          )}
        </>
      )}

      {confirming && (
        <Modal title={t("confirmationTitle")} onClose={() => !busy && setConfirming(false)}>
          <div className={styles.page}>
            <p>{t("completed", { count: summary.answered })}</p>
            {score}
            <p><strong>{t("hiring")}</strong> {t(hiring)}</p>
            <p>{t("submissionWarning")}</p>
            <div className={styles.actions}>
              <Button variant="secondary" disabled={busy} onClick={() => setConfirming(false)}>{t("common:action.cancel")}</Button>
              <Button onClick={submit} loading={busy}>{t("confirm")}</Button>
            </div>
          </div>
        </Modal>
      )}
    </section>
  );
}
