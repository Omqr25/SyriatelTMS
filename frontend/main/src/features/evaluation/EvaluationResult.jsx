import { useTranslation } from "react-i18next";
import Card from "../../components/ui/Card";
import EvaluationProfile from "./EvaluationProfile";
import { TableHead } from "../../components/ui/Table";
import { useTableSort } from "../../components/ui/useTableSort";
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
  const criterionName = indicator => {
    const legacyKey = !isV1 && legacyNames[indicator.name];
    return isArabic && indicator.name_ar ? indicator.name_ar
      : legacyKey ? t(`hr:evaluation.indicators.${legacyKey}`) : indicator.name;
  };
  const columns = [
    { key: "criterion", header: t("criterion"), sortValue: criterionName },
    { key: isV1 ? "rating" : "score", header: t("rating") },
    { key: "notice", header: t("notes") },
  ];
  const { rows, sort, onSort } = useTableSort(evaluation.indicators ?? [], columns);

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
            <TableHead columns={columns} sort={sort} onSort={onSort} />
            <tbody>
              {rows.map((indicator, index) => (
                <tr key={indicator.id}>
                  <td className={tableStyles.number}>{index + 1}</td>
                  <th scope="row">{criterionName(indicator)}</th>
                  <td><bdi>{isV1 ? `${indicator.rating} / 5` : `${indicator.score} / 100`}</bdi></td>
                  <td className={styles.savedNote}>{indicator.notice || "—"}</td>
                </tr>
              ))}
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
