import { useEffect, useId, useRef, useState } from "react";
import { ArrowDown, ArrowUp, CalendarDays } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import fieldStyles from "../../../components/ui/Field.module.css";
import styles from "./AnalyticsDashboard.module.css";

const MIN_YEAR = 1900;
const MAX_YEAR = 9998;
const isValidYear = (year) => Number.isInteger(year) && year >= MIN_YEAR && year <= MAX_YEAR;
const decadeOf = (year) => Math.floor(year / 10) * 10;
const damascusYear = new Intl.DateTimeFormat("en", { year: "numeric", timeZone: "Asia/Damascus" });

export default function PortfolioYearPicker({ years, today, value, onChange }) {
  const { t, i18n } = useTranslation("analytics");
  const [open, setOpen] = useState(false);
  const [lastYears, setLastYears] = useState([]);
  const [shownDecade, setShownDecade] = useState(null);
  const picker = useRef(null);
  const trigger = useRef(null);
  const id = useId();
  const number = new Intl.NumberFormat(i18n.language, { useGrouping: false });
  const currentYear = Number(today?.slice(0, 4) ?? damascusYear.format());
  const programYears = (years ?? lastYears).map(Number).filter(isValidYear);
  const firstYear = Math.min(currentYear, ...programYears);
  const lastYear = Math.max(currentYear, ...programYears);
  const year = Number(value);
  const selected = isValidYear(year) && year >= firstYear && year <= lastYear ? year : null;
  const preferredDecade = shownDecade ?? decadeOf(selected ?? lastYear);
  const decade = Math.max(decadeOf(firstYear), Math.min(preferredDecade, decadeOf(lastYear)));
  const start = Math.max(decade, firstYear);
  const end = Math.min(decade + 9, lastYear);
  const label = selected === null ? t("allYears") : number.format(selected);
  const heading = start === end ? number.format(start) : `${number.format(start)}–${number.format(end)}`;

  useEffect(() => {
    if (years) setLastYears(years);
  }, [years]);

  useEffect(() => {
    if (years && value && selected === null) onChange("", { replace: true });
  }, [years, value, selected, onChange]);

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
      aria-label={`${t("trainingYear")} – ${label}`} aria-expanded={open} aria-controls={open ? id : undefined}
      onClick={() => { setShownDecade(null); setOpen(!open); }}>
      <bdi>{label}</bdi><CalendarDays size={16} aria-hidden="true" />
    </button>
    {open && <div id={id} role="group" aria-label={t("trainingYear")} className={styles.yearPopover}>
      <div className={styles.yearHeading}>
        <strong aria-live="polite"><bdi>{heading}</bdi></strong>
        <div className={styles.yearNavigation}>
          <Button size="sm" variant="ghost" icon={ArrowUp} disabled={start === firstYear}
            aria-label={t("earlierYears")} onClick={() => setShownDecade(decade - 10)} />
          <Button size="sm" variant="ghost" icon={ArrowDown} disabled={end === lastYear}
            aria-label={t("laterYears")} onClick={() => setShownDecade(decade + 10)} />
        </div>
      </div>
      <div className={styles.yearSlots}>
        {Array.from({ length: end - start + 1 }, (_, offset) => start + offset).map((year) => <Button key={year}
          size="sm" variant="ghost" aria-pressed={year === selected}
          onClick={() => select(String(year))}>{number.format(year)}</Button>)}
      </div>
      <Button size="sm" variant="ghost" className={styles.yearReset}
        aria-pressed={selected === null} onClick={() => select("")}>{t("allYears")}</Button>
    </div>}
  </div>;
}
