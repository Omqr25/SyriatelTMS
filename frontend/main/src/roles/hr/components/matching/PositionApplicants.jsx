import { useCallback } from "react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { getPositionApplicants } from "../../../../Api/HrApi/matchingApi";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import Modal from "../../../../components/ui/Modal";
import { MatchingLoadError } from "./MatchingFeedback";
import { ScoreBreakdown } from "./MatchingResults";
import { EvidenceValue } from "./MatchingReviewDialog";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function PositionApplicants({ program, position, onClose }) {
  const { t, i18n } = useTranslation("matching");
  const load = useCallback((signal) => getPositionApplicants(program, position.id, signal), [program, position.id]);
  const { data, loading, error, refreshing, refresh } = useMatchingQuery(load);
  const number = new Intl.NumberFormat(i18n.language);
  const percent = new Intl.NumberFormat(i18n.language, { style: "percent", maximumFractionDigits: 1 });
  return (
    <Modal title={t("ranking.open", { title: position.title })} onClose={onClose}
      footer={<Button variant="secondary" loading={refreshing} onClick={refresh}>{t("refresh")}</Button>}>
      <div className={styles.detail}>
        {loading && <p role="status">{t("loading")}</p>}
        {error && <MatchingLoadError retry={refresh} />}
        {!error && data && <>
          <p className={styles.muted}>{t("ranking.hint", { threshold: percent.format(data.threshold ?? 0.45) })}</p>
          {data.warning && <p className={styles.banner}>{t([`errors.${data.warning}`, "recommendations.failed"])}</p>}
          {data.incomplete > 0 && <p className={styles.banner}>{t("ranking.incomplete", { total: number.format(data.incomplete) })}</p>}
          {["failed", "stale", "pending"].map((status) => data.issues?.[status] > 0 && (
            <p key={status} role="status">{t(`recommendations.${status}`)} ({number.format(data.issues[status])})</p>
          ))}
          {data.needs_review > 0 && <p className={styles.banner}>{t("ranking.review", { total: number.format(data.needs_review) })}</p>}
          {!data.applicants.length && !data.warning && !data.incomplete && !data.needs_review && <p>{t("ranking.none")}</p>}
          {data.applicants.map(({ application_id, name, eligibility, score, score_breakdown, explanation }, index) => {
            const strongest = explanation.strongest_similarity;
            const coverage = score_breakdown.required_skills_lexical;
            const missing = explanation.missing_required;
            return (
              <article className={styles.rankedApplicant} key={application_id}>
                <div className={styles.sectionHeader}>
                  <strong>{number.format(index + 1)}. <Link to={`/hr/applicants?tab=list&record=${application_id}`}><bdi>{name}</bdi></Link></strong>
                  <Badge tone="blue">{t("recommendations.score")} <bdi>{percent.format(score)}</bdi></Badge>
                </div>
                <div className={styles.controls}>
                  {t("recommendations.requirements")} <Badge tone="green">{t(`gate.${eligibility}`)}</Badge>
                </div>
                {strongest && <p>{t("recommendations.strongest")} · {t(`scores.${strongest}`)} <bdi>{percent.format(score_breakdown[strongest])}</bdi></p>}
                {explanation.required_skills?.length > 0 && <>
                  <p>{t("scores.required_skills_lexical")} <bdi>{percent.format(coverage)}</bdi></p>
                  {missing?.length > 0 && <p>{t("ranking.gaps")} · <EvidenceValue value={missing} /></p>}
                  {!missing && coverage < 1 && <p>{t("ranking.verify")} · <EvidenceValue value={explanation.required_skills} /></p>}
                </>}
                <details>
                  <summary>{t("recommendations.breakdown")}</summary>
                  <ScoreBreakdown values={score_breakdown} />
                </details>
              </article>
            );
          })}
        </>}
      </div>
    </Modal>
  );
}
