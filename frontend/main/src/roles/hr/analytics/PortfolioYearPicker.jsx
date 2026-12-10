import { useEffect, useId, useRef, useState } from "react";
import { ArrowDown, ArrowUp, CalendarDays } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import fieldStyles from "../../../components/ui/Field.module.css";
import styles from "./AnalyticsDashboard.module.css";

const decadeOf = (year) => Math.floor(year / 10) * 10;

export default function PortfolioYearPicker({ years, value, onChange }) {
  const { t, i18n } = useTranslation("analytics");
  const [open, setOpen] = useState(false);
  const [lastYears, setLastYears] = useState([]);
  const [shownDecade, setShownDecade] = useState(null);
  const picker = useRef(null);
  const trigger = useRef(null);
  const id = useId();
  const number = new Intl.NumberFormat(i18n.language, { useGrouping: false });
  const selected = Number(value);
  const available = new Set([...(years ?? lastYears).map(Number), selected]
    .filter((year) => Number.isInteger(year) && year >= 1900 && year <= 9998));
  const decades = [...new Set([...available].map(decadeOf))].sort((a, b) => b - a);
  const index = Math.max(0, decades.indexOf(shownDecade ?? decadeOf(selected)));
  const start = decades[index];
  const label = available.has(selected) ? number.format(selected) : t("allYears");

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
      aria-label={`${t("trainingYear")} – ${label}`} aria-expanded={open} aria-controls={open ? id : undefined}
      onClick={() => { setShownDecade(null); setOpen(!open); }}>
      <bdi>{label}</bdi><CalendarDays size={16} aria-hidden="true" />
    </button>
    {open && <div id={id} role="group" aria-label={t("trainingYear")} className={styles.yearPopover}>
      {start == null ? <p>{t("hr:workspace.noRecords")}</p> : <>
        <div className={styles.yearHeading}>
          <strong aria-live="polite"><bdi>{number.format(start)}–{number.format(start + 9)}</bdi></strong>
          <div className={styles.yearNavigation}>
            <Button size="sm" variant="ghost" icon={ArrowUp} disabled={index === decades.length - 1}
              aria-label={t("earlierYears")} onClick={() => setShownDecade(decades[index + 1])} />
            <Button size="sm" variant="ghost" icon={ArrowDown} disabled={index === 0}
              aria-label={t("laterYears")} onClick={() => setShownDecade(decades[index - 1])} />
          </div>
        </div>
        <div className={styles.yearSlots}>
          {Array.from({ length: 10 }, (_, offset) => start + offset).map((year) => <Button key={year}
            size="sm" variant="ghost" disabled={!available.has(year)} aria-pressed={year === selected}
            onClick={() => select(String(year))}>{number.format(year)}</Button>)}
        </div>
      </>}
      <Button size="sm" variant="ghost" className={styles.yearReset}
        aria-pressed={!value} onClick={() => select("")}>{t("allYears")}</Button>
    </div>}
  </div>;
}
