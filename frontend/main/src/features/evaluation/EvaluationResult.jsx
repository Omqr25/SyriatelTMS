import { useTranslation } from "react-i18next";
import Card from "../../components/ui/Card";
import EvaluationProfile from "./EvaluationProfile";
import tableStyles from "../../components/ui/Table.module.css";
import styles from "./Evaluation.module.css";

const legacyNames = {
  "Task performance": "taskPerformance",
  Attendance: "attendance",
  Progress: "progress",
};

export default function EvaluationResult({ evaluation, showHiring = false }) {
  const { t, i18n } = useTranslation("evaluation");
  const isArabic = i18n?.resolvedLanguage === "ar";
  const isV1 = evaluation.overall_rating != null;

  return (
    <div className={styles.page}>
      <Card className={styles.metadata}>
        <EvaluationProfile profile={evaluation.profile} date={evaluation.evaluation_date} reevaluationDate={evaluation.reevaluation_date} />
      </Card>
      <dl className={styles.results}>
        {isV1 && <div><dt>{t("overall")}</dt><dd><bdi>{evaluation.overall_rating} / 5</bdi></dd></div>}
        <div><dt>{t(isV1 ? "percentage" : "legacyOverall")}</dt><dd><bdi>{evaluation.score ?? "—"}{evaluation.score != null && "%"}</bdi></dd></div>
        {showHiring && (
          <div>
            <dt>{t("hiring")}</dt>
            <dd>{typeof evaluation.potential_for_hiring === "boolean" ? t(evaluation.potential_for_hiring ? "yes" : "no") : "—"}</dd>
          </div>
        )}
      </dl>
      {evaluation.indicators?.length > 0 && (
        <div className={tableStyles.wrap}>
          <table className={`${tableStyles.table} ${styles.readTable}`}>
            <thead><tr>{["criterion", "rating", "notes"].map((key) => <th key={key} scope="col">{t(key)}</th>)}</tr></thead>
            <tbody>
              {evaluation.indicators.map((indicator) => {
                const legacyKey = !isV1 && legacyNames[indicator.name];
                const name = isArabic && indicator.name_ar ? indicator.name_ar
                  : legacyKey ? t(`hr:evaluation.indicators.${legacyKey}`) : indicator.name;
                return (
                  <tr key={indicator.id}>
                    <th scope="row">{name}</th>
                    <td><bdi>{isV1 ? `${indicator.rating} / 5` : `${indicator.score} / 100`}</bdi></td>
                    <td className={styles.savedNote}>{indicator.notice || "—"}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      <div>
        <strong>{t("generalNotes")}</strong>
        <p className={styles.savedNote}>{evaluation.description || "—"}</p>
      </div>
    </div>
  );
}
