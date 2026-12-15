import { useEffect, useId, useRef, useState } from "react";
import { ArrowDown, ArrowUp, CalendarDays } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import fieldStyles from "../../../components/ui/Field.module.css";
import styles from "./AnalyticsDashboard.module.css";

export const MIN_PORTFOLIO_YEAR = 2000;
const MAX_YEAR = 9998;
const isValidYear = (year) => Number.isInteger(year) && year >= MIN_PORTFOLIO_YEAR && year <= MAX_YEAR;
const decadeOf = (year) => Math.floor(year / 10) * 10;

export default function PortfolioYearPicker({ years, value, onChange, availableYears, yearLabel }) {
  const { t, i18n } = useTranslation("analytics");
  const [open, setOpen] = useState(false);
  const [lastYears, setLastYears] = useState([]);
  const [shownDecade, setShownDecade] = useState(null);
  const picker = useRef(null);
  const trigger = useRef(null);
  const id = useId();
  const number = new Intl.NumberFormat(i18n.language, { useGrouping: false });
  const selected = Number(value);
  const title = yearLabel ?? t("trainingYear");
  const latest = Math.max(0, ...[...(availableYears ?? years ?? lastYears)].map(Number).filter(isValidYear));
  const start = shownDecade ?? decadeOf(isValidYear(selected) ? selected : latest || new Date().getFullYear());
  const end = Math.min(start + 9, MAX_YEAR);
  const label = isValidYear(selected) ? number.format(selected) : t("allYears");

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
      if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget)) setOpen(false);
    }}
    onKeyDown={(event) => {
      if (open && event.key === "Escape") {
        event.preventDefault();
        event.stopPropagation();
        close();
      }
    }}>
    <button ref={trigger} type="button" className={`${fieldStyles.control} ${styles.yearTrigger}`}
      aria-label={`${title} – ${label}`} aria-expanded={open} aria-controls={open ? id : undefined}
      onClick={() => { setShownDecade(null); setOpen(!open); }}>
      <bdi>{label}</bdi><CalendarDays size={16} aria-hidden="true" />
    </button>
    {open && <div id={id} role="group" aria-label={title} className={styles.yearPopover}>
      <div className={styles.yearHeading}>
        <strong aria-live="polite"><bdi>{number.format(start)}–{number.format(end)}</bdi></strong>
        <div className={styles.yearNavigation}>
          <Button size="sm" variant="ghost" icon={ArrowUp} disabled={start === MIN_PORTFOLIO_YEAR}
            aria-label={t("earlierYears")} onClick={() => setShownDecade(start - 10)} />
          <Button size="sm" variant="ghost" icon={ArrowDown} disabled={end === MAX_YEAR}
            aria-label={t("laterYears")} onClick={() => setShownDecade(start + 10)} />
        </div>
      </div>
      <div className={styles.yearSlots}>
        {Array.from({ length: end - start + 1 }, (_, offset) => start + offset).map((year) => <Button key={year}
          size="sm" variant="ghost" disabled={availableYears && !availableYears.has(year)} aria-pressed={year === selected}
          onClick={() => select(String(year))}>{number.format(year)}</Button>)}
      </div>
      <Button size="sm" variant="ghost" className={styles.yearReset}
        aria-pressed={!value} onClick={() => select("")}>{t("allYears")}</Button>
    </div>}
  </div>;
}
