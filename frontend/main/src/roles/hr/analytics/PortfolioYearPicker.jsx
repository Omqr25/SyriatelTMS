import { useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import { Field, Input } from "../../../components/ui/Field";
import styles from "./AnalyticsDashboard.module.css";

const dateForYear = (year) => /^\d{4}$/.test(year) ? `${year}-01-01` : "";

export default function PortfolioYearPicker({ value, onChange }) {
  const { t } = useTranslation("analytics");
  const [selection, setSelection] = useState(null);
  const input = useRef(null);
  const date = selection?.year === value ? selection.date : dateForYear(value);

  function select(nextDate, valid) {
    const year = valid ? nextDate.slice(0, 4) : value;
    setSelection({ year, date: nextDate });
    if (year !== value) onChange(year);
  }

  return <div className={styles.yearPicker}>
    <Field label={t("trainingYear")}>
      <Input ref={input} type="date" min="1900-01-01" max="9998-12-31" value={date}
        onChange={(event) => select(event.target.value, event.target.validity.valid)} />
    </Field>
    {value && <Button variant="ghost" onClick={() => {
      select("", true);
      input.current?.focus();
    }}>{t("allYears")}</Button>}
  </div>;
}
