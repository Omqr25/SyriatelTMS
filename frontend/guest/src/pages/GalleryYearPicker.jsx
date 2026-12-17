import { useEffect, useId, useRef, useState } from "react";
import { ArrowDown, ArrowUp, CalendarDays } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./Gallery.module.css";

const FIRST_YEAR = 2000;
const decadeOf = year => Math.floor(year / 10) * 10;

export default function GalleryYearPicker({ value, onChange }) {
  const { t, i18n } = useTranslation();
  const currentYear = Number(new Intl.DateTimeFormat("en", {
    timeZone: "Asia/Damascus", year: "numeric",
  }).format(new Date()));
  const [decade, setDecade] = useState(null);
  const picker = useRef(null);
  const trigger = useRef(null);
  const grid = useRef(null);
  const id = useId();
  const open = decade !== null;
  const number = new Intl.NumberFormat(i18n.language, { useGrouping: false });
  const label = value ? number.format(value) : t("gallery.allYears");

  useEffect(() => {
    if (!open) return;
    (grid.current.querySelector('[aria-pressed="true"]') ?? grid.current.querySelector("button"))?.focus();
    function dismiss(event) {
      if (!picker.current?.contains(event.target)) setDecade(null);
    }
    document.addEventListener("pointerdown", dismiss);
    return () => document.removeEventListener("pointerdown", dismiss);
  }, [open]);

  function close() {
    setDecade(null);
    trigger.current?.focus();
  }

  function select(year) {
    close();
    onChange(year);
  }

  function moveFocus(event) {
    const horizontal = i18n.dir() === "rtl" ? -1 : 1;
    const steps = { ArrowLeft: -horizontal, ArrowRight: horizontal, ArrowUp: -4, ArrowDown: 4 };
    if (!Object.hasOwn(steps, event.key)) return;
    const buttons = Array.from(grid.current.querySelectorAll("button:not(:disabled)"));
    const index = buttons.indexOf(event.target);
    if (index < 0) return;
    event.preventDefault();
    buttons[Math.max(0, Math.min(buttons.length - 1, index + steps[event.key]))]?.focus();
  }

  return (
    <div ref={picker} className={styles.yearPicker}
      onBlur={event => {
        if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget)) setDecade(null);
      }}
      onKeyDown={event => {
        if (open && event.key === "Escape") {
          event.preventDefault();
          close();
        }
      }}>
      <button ref={trigger} type="button" className={styles.secondary}
        aria-expanded={open} aria-controls={open ? id : undefined}
        aria-label={`${t("gallery.uploadYear")} – ${label}`}
        onClick={() => open ? close() : setDecade(decadeOf(Number(value) || currentYear))}>
        <bdi>{label}</bdi><CalendarDays size={16} aria-hidden="true" />
      </button>
      {open && (
        <div id={id} role="group" aria-label={t("gallery.uploadYear")} className={styles.yearPopover}>
          <div className={styles.yearHeader}>
            <strong aria-live="polite"><bdi>{number.format(decade)}–{number.format(decade + 9)}</bdi></strong>
            <div>
              <button type="button" disabled={decade === FIRST_YEAR} aria-label={t("gallery.earlierYears")}
                onClick={() => setDecade(decade - 10)}><ArrowUp size={16} aria-hidden="true" /></button>
              <button type="button" disabled={decade === decadeOf(currentYear)} aria-label={t("gallery.laterYears")}
                onClick={() => setDecade(decade + 10)}><ArrowDown size={16} aria-hidden="true" /></button>
            </div>
          </div>
          <div ref={grid} className={styles.yearSlots} onKeyDown={moveFocus}>
            {Array.from({ length: 10 }, (_, offset) => decade + offset).map(year => (
              <button key={year} type="button" disabled={year > currentYear} aria-pressed={year === Number(value)}
                onClick={() => select(String(year))}>{number.format(year)}</button>
            ))}
          </div>
          <button type="button" className={styles.yearReset} aria-pressed={!value}
            onClick={() => select("")}>{t("gallery.allYears")}</button>
        </div>
      )}
    </div>
  );
}
