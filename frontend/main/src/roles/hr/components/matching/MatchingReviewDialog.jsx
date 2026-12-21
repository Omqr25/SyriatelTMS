import { useCallback, useState } from "react";
import { useTranslation } from "react-i18next";
import { decideMatchingReview, getMatchingReview, getMatchingSuggestions } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import { Field, Textarea } from "../../../../components/ui/Field";
import Modal from "../../../../components/ui/Modal";
import { MatchingLoadError } from "./MatchingFeedback";
import useMatchingQuery from "./useMatchingQuery";
import MatchingTerminology from "./MatchingTerminology";
import styles from "./MatchingPlacements.module.css";

export function EvidenceValue({ value }) {
  const { t, i18n } = useTranslation("matching");
  if (value == null || (typeof value === "string" && !value.trim()) || (Array.isArray(value) && !value.length)) {
    return <strong>{t("queue.missing")}</strong>;
  }
  if (typeof value === "boolean") return t(value ? "queue.yes" : "queue.no");
  if (typeof value === "number") return new Intl.NumberFormat(i18n.language).format(value);
  return <bdi>{Array.isArray(value) ? value.join(" · ") : value}</bdi>;
}

function SemanticSuggestions({ programId, review, registry }) {
  const { t, i18n } = useTranslation("matching");
  const [dismissed, setDismissed] = useState(false);
  const load = useCallback(async (signal) => {
    const result = await getMatchingSuggestions(programId, review.id, signal);
    if (result.version !== review.version || result.fingerprint !== review.fingerprint
      || result.registry_version !== registry || !Array.isArray(result.groups)) {
      throw new Error("Invalid suggestions");
    }
    return result;
  }, [programId, review, registry]);
  const { data, loading, error, refresh } = useMatchingQuery(load);

  return (
    <section className={styles.banner} aria-label={t("semantic.title")}>
      <strong>{t("semantic.title")}</strong>
      {loading && <span role="status">{t("semantic.loading")}</span>}
      {error && <>
        <span role="status">{t("semantic.failure")}</span>
        <Button variant="secondary" onClick={refresh}>{t("retry")}</Button>
      </>}
      {data && !data.groups.length && <span role="status">{t("semantic.empty")}</span>}
      {data && data.groups.length > 0 && <>
        <span>{t("semantic.hint")}</span>
        {!dismissed && <div className={styles.subsection}>
          {data.groups.map(({ index, term, concepts }) => (
            <div key={index}>
              <bdi>{term}</bdi>
              <ol className={styles.detailList}>
                {concepts.map((concept) => (
                  <li key={concept.id}>
                    <bdi>{i18n.dir() === "rtl" ? concept.ar : concept.en}</bdi>{" "}
                    <small><bdi>{concept.id} · v{concept.revision}</bdi></small>
                  </li>
                ))}
              </ol>
            </div>
          ))}
          <details>
            <summary>{t("semantic.source")}</summary>
            <bdi>{data.model} · {data.model_revision} · {data.preprocessing} · {registry}</bdi>
          </details>
        </div>}
        <Button variant="secondary" onClick={() => setDismissed(!dismissed)}>
          {t(dismissed ? "semantic.restore" : "semantic.none")}
        </Button>
      </>}
    </section>
  );
}

export default function MatchingReviewDialog({ program, row, onClose }) {
  const { t } = useTranslation("matching");
  const load = useCallback(async (signal) => {
    const data = await getMatchingReview(program.id, row.id, signal);
    if (data.case.id !== row.id || data.case.application_id !== row.application_id
      || data.case.position_id !== row.position_id || !data.evidence || !data.case.review_reason
      || !Array.isArray(data.rules) || !Array.isArray(data.history) || data.case.rule !== row.rule) {
      throw new Error("Invalid case");
    }
    return data;
  }, [program.id, row]);
  const { data, loading, error, refresh } = useMatchingQuery(load);
  const [action, setAction] = useState("");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const review = data?.case;
  const concepts = data?.rules.filter((rule) => rule.concept_id) ?? [];

  async function confirm(event) {
    event.preventDefault();
    if (!action || !reason.trim() || busy) return;
    setBusy(true);
    try {
      const saved = await decideMatchingReview(program.id, review, action, reason.trim());
      onClose(saved?.case?.version === review.version + 1 ? "queue.saved" : "queue.unknown");
    } catch (failure) {
      onClose(failure.response?.status === 409 ? "queue.conflict" : "queue.unknown");
    }
  }

  return (
    <Modal title={t("queue.inspect")} onClose={() => !busy && onClose(error || (review && review.version !== row.version) ? "queue.refresh" : null)}>
      {loading && <p role="status">{t("queue.loading")}</p>}
      {error && <MatchingLoadError retry={refresh} />}
      {review && (
        <form className={styles.detail} onSubmit={confirm}>
          <div className={styles.banner}>
            <strong><bdi>{program.name}</bdi> · <bdi>{row.applicant}</bdi> · {t("applicationById", { id: review.application_id })}</strong>
            <span><bdi>{data.evidence.position_title}</bdi> · {t("positionById", { id: review.position_id })}</span>
            <span>{t(`positions.${review.rule}`)} · {t(`queue.${review.status}`)}</span>
          </div>
          {review.version !== row.version && <p role="alert">{t("queue.changed")}</p>}
          <dl className={styles.evidence}>
            <div><dt>{t("queue.declared")}</dt><dd><EvidenceValue value={data.evidence.declared} /></dd></div>
            <div><dt>{t("queue.required")}</dt><dd><EvidenceValue value={data.evidence.required} /></dd></div>
            <div><dt>{t("queue.source")}</dt><dd>{t([`queue.sourceLabels.${review.evidence_source}`, "statusUnknown"])}</dd></div>
            <div><dt>{t("queue.why")}</dt><dd>{t([`queue.reasons.${review.review_reason}`, "statusUnknown"])}</dd></div>
            <div><dt>{t("queue.concepts")}</dt><dd>{concepts.length ? concepts.map((rule) => (
              <div key={rule.rule + rule.keyword_index}>{t(`positions.${rule.rule}`)} · <bdi>{rule.concept_id}</bdi></div>
            )) : t("queue.none")}</dd></div>
            <div><dt>{t("queue.pair")}</dt><dd>{t(`queue.${data.pair_status}`)}</dd></div>
          </dl>
          {data.suggestions_enabled && (
            <SemanticSuggestions programId={program.id} review={review} registry={data.registry_version} />
          )}
          {data.history.length > 0 && (
            <details>
              <summary>{t("queue.history")}</summary>
              <ol className={styles.detailList}>
                {data.history.map((entry) => <li key={entry.version}>{t(`queue.${entry.action}`)} · <bdi>{entry.reason}</bdi></li>)}
              </ol>
            </details>
          )}
          {review.status === "open" && data.pair_status === "declined" && <p>{t("queue.inactive")}</p>}
          <p>{t("queue.scope")}</p>
          <Field label={t("queue.reason")} help={t("queue.privacy")} localizeValidation>
            <Textarea dir="auto" required maxLength={500} value={reason} disabled={busy}
              onChange={(event) => { setReason(event.target.value); setAction(""); }} />
          </Field>
          {action ? (
            <div className={styles.controls}>
              <Button variant="secondary" disabled={busy} onClick={() => setAction("")}>{t("common:action.cancel")}</Button>
              <Button autoFocus type="submit" variant={action === "decline" ? "danger" : "primary"} loading={busy}>
                {t(`queue.confirm.${action}`)}
              </Button>
            </div>
          ) : (
            <div className={styles.controls}>
              {(review.status === "open" ? ["approve", "decline"] : ["reopen"]).map((option) => (
                <Button key={option} variant={option === "decline" ? "danger" : "primary"}
                  disabled={!reason.trim()} onClick={() => setAction(option)}>{t(`queue.${option}`)}</Button>
              ))}
            </div>
          )}
        </form>
      )}
      {review && !busy && !action && <MatchingTerminology detail={data} onClose={onClose} />}
    </Modal>
  );
}
