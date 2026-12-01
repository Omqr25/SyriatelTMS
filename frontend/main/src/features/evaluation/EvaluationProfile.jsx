import { useTranslation } from "react-i18next";
import styles from "./Evaluation.module.css";

function formatDate(value, locale) {
  if (!value) return "—";

  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeZone: "UTC" })
      .format(new Date(value + "T00:00:00Z"));
  }

  return value.replace(/^(\d{2})-(\d{2})-(\d{4})/, "$1/$2/$3");
}

export default function EvaluationProfile({ profile = {}, date, reevaluationDate }) {
  const { t, i18n } = useTranslation("evaluation");
  const locale = i18n?.resolvedLanguage ?? "en";
  const fields = [
    ["internName", profile.trainee_name],
    ["supervisor", profile.supervisor_name],
    ["department", profile.department],
    [reevaluationDate ? "originalDate" : "date", formatDate(date, locale)],
  ];
  if (reevaluationDate) fields.push(["reevaluationDate", formatDate(reevaluationDate, locale)]);

  return (
    <dl className={styles.profile}>
      {fields.map(([label, value]) => (
        <div key={label}>
          <dt>{t(label)}</dt>
          <dd><bdi>{value || "—"}</bdi></dd>
        </div>
      ))}
    </dl>
  );
}
