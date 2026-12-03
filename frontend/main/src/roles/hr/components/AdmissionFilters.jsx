import { useId } from "react";
import styles from "./AdmissionFilters.module.css";

export function admissionFilterGroups(t, minimums) {
  return [
    { key: "gpa_eligibility", title: t("common:label.gpa"), minimum: `${minimums.gpa}%` },
    { key: "english_eligibility", title: t("englishScores:score"), minimum: minimums.english, pending: true },
  ].map(({ key, title, minimum, pending }) => ({
    key,
    title,
    options: [
      ["", t("common:label.all")],
      ["eligible", t("applicants.admission.eligible", { minimum })],
      ["not_eligible", t("applicants.admission.notEligible", { minimum })],
      ...(pending ? [["pending", t("applicants.admission.pending")]] : []),
    ],
  }));
}

export default function AdmissionFilters({ groups, filters, updateFilter }) {
  const id = useId();

  return groups.map(({ key, title, options }) => (
    <fieldset key={key} className={styles.group}>
      <legend>{title}</legend>
      {options.map(([value, label]) => (
        <label key={value} className={styles.option}>
          <input type="radio" name={`${id}-${key}`} value={value}
            checked={(filters[key] ?? "") === value} onChange={() => updateFilter(key, value)} />
          {label}
        </label>
      ))}
    </fieldset>
  ));
}
