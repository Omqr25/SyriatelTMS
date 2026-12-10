import { useEffect, useId, useRef, useState } from "react";
import { CalendarDays } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import styles from "./AnalyticsDashboard.module.css";

export default function PortfolioYearPicker({ years, value, onChange }) {
  const { t, i18n } = useTranslation("analytics");
  const [open, setOpen] = useState(false);
  const [lastYears, setLastYears] = useState([]);
  const picker = useRef(null);
  const trigger = useRef(null);
  const id = useId();
  const yearLabel = new Intl.NumberFormat(i18n.language, { useGrouping: false });
  const selectedYear = /^\d{4}$/.test(value) ? value : "";
  const options = [...new Set([...(years ?? lastYears).map(String), selectedYear].filter(Boolean))];
  const currentLabel = selectedYear ? yearLabel.format(Number(selectedYear)) : (value || t("allYears"));

  useEffect(() => {
    if (years) setLastYears(years);
  }, [years]);

  useEffect(() => {
    if (!open) return;
    function dismiss(event) {
      if (!picker.current?.contains(event.target)) setOpen(false);
    }
    document.addEventListener("pointerdown", dismiss);
    return () => document.removeEventListener("pointerdown", dismiss);
  }, [open]);

  function close() {
    setOpen(false);
    trigger.current?.focus();
  }

  function select(year) {
    close();
    if (year !== value) onChange(year);
  }

  return <div ref={picker} className={styles.yearPicker}
    onBlur={(event) => {
      if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false);
    }}
    onKeyDown={(event) => {
      if (open && event.key === "Escape") {
        event.preventDefault();
        event.stopPropagation();
        close();
      }
    }}>
    <Button ref={trigger} variant="secondary" icon={CalendarDays} className={styles.yearTrigger}
      aria-label={`${t("trainingYear")} – ${currentLabel}`} aria-expanded={open} aria-controls={open ? id : undefined}
      onClick={() => setOpen((current) => !current)}>{currentLabel}</Button>
    {open && <div id={id} role="group" aria-label={t("trainingYear")} className={styles.yearPopover}>
      <div className={styles.yearSlots}>
        {options.map((year) => <Button key={year} size="sm" variant={year === value ? "soft" : "secondary"}
          aria-pressed={year === value} onClick={() => select(year)}>{yearLabel.format(Number(year))}</Button>)}
      </div>
      <Button size="sm" variant={value ? "ghost" : "soft"} aria-pressed={!value}
        onClick={() => select("")}>{t("allYears")}</Button>
    </div>}
  </div>;
}
