import { useCallback, useState } from "react";
import { createPortal } from "react-dom";
import { useTranslation } from "react-i18next";
import { assessMatching, getApplicantRecommendations } from "../../../../Api/HrApi/matchingApi";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import MatchingReviewDialog, { EvidenceValue } from "./MatchingReviewDialog";
import { MatchingLoadError, matchingError } from "./MatchingFeedback";
import useMatchingQuery from "./useMatchingQuery";
import styles from "../ApplicantDetailsModal.module.css";

const tones = { eligible: "green", needs_review: "amber", ineligible: "red" };
const pending = (data) => ["pending", "stale"].includes(data?.status) || data?.review === "pending";

function Position({ position, threshold, onReview }) {
  const { t, i18n } = useTranslation("matching");
  const percent = new Intl.NumberFormat(i18n.language, { style: "percent", maximumFractionDigits: 1 });
  const scores = Object.entries(position.score_breakdown);
  const explanation = position.explanation;
  const strongest = explanation?.strongest_similarity;
  const component = ([key, value]) => (
    <span key={key}>{t(`scores.${key}`)} <bdi>{percent.format(value)}</bdi></span>
  );

  return (
    <li className={styles.recommendation}>
      <div className={styles.missingRow}>
        <strong><bdi>{position.title}</bdi></strong>
        <span>{t("recommendations.score")} <bdi>{percent.format(position.score)}</bdi></span>
      </div>
      {position.score < threshold && <span>{t("recommendations.below", { threshold: percent.format(threshold) })}</span>}
      {strongest && (
        <span>{t("recommendations.strongest")} · {component([strongest, position.score_breakdown[strongest]])}</span>
      )}
      {["required_skills", "preferred_skills"].map((key) => explanation?.[key]?.length > 0 && (
        <span key={key}>
          {t(`scores.${key}_lexical`)} <bdi>{percent.format(position.score_breakdown[`${key}_lexical`])}</bdi>
          {" · "}<EvidenceValue value={explanation[key]} />
        </span>
      ))}
      <details>
        <summary>{t("recommendations.breakdown")}</summary>
        <div className={styles.components}>{scores.map(component)}</div>
      </details>
      <div className={styles.requirements}>
        <div className={styles.missingRow}>
          <strong>{t("recommendations.requirements")}</strong>
          <Badge tone={tones[position.eligibility]}>{t(`gate.${position.eligibility}`)}</Badge>
        </div>
        {!position.rules.length && <span>{t("gate.noRules")}</span>}
        {position.rules.map((rule) => (
          <div className={styles.missingRow} key={rule.rule + rule.keyword_index}>
            <span>
              {t(`positions.${rule.rule}`)} · <EvidenceValue value={rule.required} /> —{" "}
              {rule.resolution && rule.resolution !== "open"
                ? t(`queue.${rule.resolution}`)
                : t([`recommendations.${rule.reason}`, `queue.reasons.${rule.reason}`, "statusUnknown"])}
            </span>
            {rule.case_id && onReview && (
              <Button size="sm" variant="secondary" onClick={() => onReview(position, rule)}>
                {t("gate.review")}
              </Button>
            )}
          </div>
        ))}
      </div>
    </li>
  );
}

export default function ApplicantRecommendations({ applicant }) {
  const { t } = useTranslation("matching");
  const program = applicant.training_program_id;
  const load = useCallback(async (signal) => {
    const data = await getApplicantRecommendations(program, applicant.id, signal);
    if (!data?.status || (data.status === "completed" && (!Array.isArray(data.positions)
      || data.positions.some((p) => !Object.hasOwn(tones, p.eligibility) || !Array.isArray(p.rules)
        || !p.score_breakdown || !Number.isFinite(p.score))))) {
      throw new Error("Invalid recommendations");
    }
    return data;
  }, [program, applicant.id]);
  const { data, error, loading, refreshing, refresh } = useMatchingQuery(load, pending);
  const [expanded, setExpanded] = useState(false);
  const [selected, setSelected] = useState(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const top = data?.positions?.filter((p) => p.recommended).slice(0, 3) ?? [];
  const visible = expanded ? data?.positions : top;

  async function assess() {
    setBusy(true);
    setNotice("");
    try {
      await assessMatching(program);
      refresh();
    } catch (failure) {
      setNotice(matchingError(t, failure));
    } finally {
      setBusy(false);
    }
  }

  function review(position, rule) {
    setSelected({
      id: rule.case_id, version: rule.version, rule: rule.rule, position_id: position.position_id,
      applicant: applicant.full_name, application_id: applicant.id,
    });
  }

  return (
    <section className={styles.recommendations} aria-label={t("recommendations.title")}>
      <h4>{t("recommendations.title")}</h4>
      <p>{t("recommendations.hint")}</p>
      {notice && <p role="status">{notice}</p>}
      {error ? <MatchingLoadError retry={refresh} /> : loading || refreshing || data.status !== "completed" ? (
        <div className={styles.missingRow}>
          <span role="status">{t(`recommendations.${loading || refreshing ? "pending" : data.status}`)}</span>
          {data?.status === "failed" && <Button size="sm" variant="secondary" onClick={refresh}>{t("recommendations.refresh")}</Button>}
        </div>
      ) : (
        <>
          {!top.length && <p role="status">{t("recommendations.none")}</p>}
          {data.review === "disabled" && <p>{t("queue.disabled")}</p>}
          {data.review === "pending" && <p role="status">{t("queue.pending")}</p>}
          {data.review === "required" && (
            <div className={styles.missingRow}>
              <span>{t("recommendations.assess")}</span>
              <Button size="sm" variant="secondary" loading={busy} onClick={assess}>{t("queue.assess")}</Button>
            </div>
          )}
          {visible.length > 0 && (
            <ol>
              {visible.map((position) => (
                <Position key={position.position_id} position={position} threshold={data.threshold}
                  onReview={data.review === "current" ? review : null} />
              ))}
            </ol>
          )}
          {data.positions.length > top.length && (
            <Button size="sm" variant="secondary" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
              {expanded ? t("recommendations.less") : t("recommendations.all", { total: data.positions.length })}
            </Button>
          )}
        </>
      )}
      {selected && createPortal(
        <MatchingReviewDialog program={{ id: program, name: data.program_name }} row={selected} onClose={(key) => {
          setSelected(null);
          setNotice(key ? t(key === "queue.saved" ? "recommendations.saved" : key) : "");
          refresh();
        }} />,
        document.body,
      )}
    </section>
  );
}
