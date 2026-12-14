import { useEffect, useId, useState } from "react";
import { Link } from "react-router-dom";
import { ChevronDown, ChevronRight } from "lucide-react";
import { useTranslation } from "react-i18next";
import Card from "../../../components/ui/Card";
import { Select } from "../../../components/ui/Field";
import styles from "./AnalyticsDashboard.module.css";

const DAY = 86_400_000;
const SCALES = ["week", "month", "twoMonths", "halfYear", "year"];
const MONTHS_PER_TICK = { month: 1, twoMonths: 2, halfYear: 6, year: 12 };
const ordinal = (date) => Date.parse(`${date}T00:00:00Z`) / DAY;

export function calendarAxis(start, end, scale) {
  const first = new Date(start * DAY);
  const last = new Date(end * DAY);
  const step = MONTHS_PER_TICK[scale] ?? 1;
  const monthBoundary = (date, offset = 0) => Date.UTC(
    date.getUTCFullYear(), Math.floor(date.getUTCMonth() / step) * step + offset, 1,
  ) / DAY;
  const from = scale === "week" ? start - ((first.getUTCDay() + 6) % 7) : monthBoundary(first);
  const until = scale === "week" ? end + 1 : monthBoundary(last, step);
  const ticks = [];
  for (let day = from; day < until;) {
    const next = scale === "week" ? Math.min(until, day + 7) : monthBoundary(new Date(day * DAY), step);
    ticks.push({ day, next });
    day = next;
  }
  return { from, until, ticks };
}

function stages(program) {
  const registration = ordinal(program.registration_start);
  const registrationEnd = ordinal(program.registration_end) + 1;
  const training = ordinal(program.start_date);
  return [
    { id: "registration", from: registration, until: registrationEnd },
    { id: "admission", from: registrationEnd, until: training },
    { id: "training", from: training, until: ordinal(program.end_date) + 1,
      tone: program.phase === "completed" ? "completed" : program.phase === "in_progress" ? "training" : "planned" },
  ].filter(({ from, until }) => from < until);
}

export default function PortfolioTimeline({ programs, today, detail = false, programLink, title, linkNames = false, scopeYear }) {
  const { t, i18n } = useTranslation("analytics");
  const [scale, setScale] = useState("month");
  const [expanded, setExpanded] = useState(() => new Set(programs.filter((p) => p.phase === "in_progress").slice(0, 1).map((p) => p.id)));
  const [tip, setTip] = useState(null);
  const tooltipId = useId();
  const format = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "UTC" });
  const month = new Intl.DateTimeFormat(i18n.language, { month: "short", year: "2-digit", timeZone: "UTC" });
  const year = new Intl.DateTimeFormat(i18n.language, { year: "numeric", timeZone: "UTC" });
  const week = new Intl.DateTimeFormat(i18n.language, { month: "short", day: "numeric", timeZone: "UTC" });
  const number = new Intl.NumberFormat(i18n.language);
  const dayLabel = (day) => format.format(day * DAY);
  const phaseLabel = (program) => t(program.draft ? "hr:workspace.selector.draft" : `hr:registration.phases.${program.phase}`);

  useEffect(() => {
    if (!tip) return;
    const dismiss = () => setTip(null);
    window.addEventListener("scroll", dismiss, true);
    window.addEventListener("resize", dismiss);
    return () => {
      window.removeEventListener("scroll", dismiss, true);
      window.removeEventListener("resize", dismiss);
    };
  }, [tip]);

  function toggle(id) {
    setTip(null);
    setExpanded((current) => {
      const next = new Set(current);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }

  function programTitle(program, open) {
    if (detail) return <strong>{program.name}</strong>;
    const disclosure = <button type="button" aria-expanded={open} onClick={() => toggle(program.id)}
      aria-label={linkNames ? t("timeline.stagesFor", { name: program.name }) : undefined}>
      {open ? <ChevronDown size={14} aria-hidden /> : <ChevronRight size={14} aria-hidden />}
      {!linkNames && ` ${program.name}`}
    </button>;
    return linkNames ? <div className={styles.programLabel}>
      {disclosure}
      <Link to={programLink(program.id, "overview")} className={styles.link}><bdi>{program.name}</bdi></Link>
    </div> : disclosure;
  }

  const usable = programs.filter((p) => p.registration_start && p.end_date);
  const ranges = usable.map((p) => stages(p));
  const heading = t(title ?? (detail ? "timeline.detail" : "timeline.portfolio"));
  const headingContent = <>
    <h2>{heading}</h2>
    {scopeYear != null && <p>{t("trainingYear")} · <bdi>{year.format(Date.UTC(scopeYear, 0, 1))}</bdi></p>}
  </>;
  if (!usable.length) return <Card className={styles.panel}>{headingContent}<p>{t("hr:workspace.noRecords")}</p></Card>;

  const start = Math.min(...ranges.flatMap((items) => items.map(({ from }) => from)));
  const end = Math.max(...ranges.flatMap((items) => items.map(({ until }) => until - 1)));
  const { from, until, ticks } = calendarAxis(start, end, scale);
  const position = (day) => 100 * (day - from) / (until - from);
  const date = ordinal(today);
  const isMonthRange = scale === "twoMonths" || scale === "halfYear";
  const labels = ticks.map(({ day, next }) => {
    if (scale === "week") return week.format(day * DAY);
    if (scale === "year") return year.format(day * DAY);
    if (isMonthRange) return month.formatRange(day * DAY, (next - 1) * DAY);
    return month.format(day * DAY);
  });
  const minTickWidth = isMonthRange ? 144 : scale === "week" ? 60 : 70;
  const background = `linear-gradient(${i18n.dir() === "rtl" ? "to left" : "to right"}, ${ticks.flatMap(({ day }) => {
    const at = position(day);
    return [`transparent ${at}%`, `var(--ink-200) ${at}% calc(${at}% + 1px)`, `transparent calc(${at}% + 1px)`];
  }).join(", ")}, transparent 100%)`;
  const rows = usable.flatMap((program, i) => {
    const open = detail || expanded.has(program.id);
    const parent = { key: String(program.id), program, open, items: ranges[i] };
    return open ? [parent, ...ranges[i].map((stage) => ({ key: `${program.id}-${stage.id}`, program, stage, items: [stage] }))] : [parent];
  });

  function showTip(element, id, program, stage) {
    const bounds = element.getBoundingClientRect();
    setTip({
      id, program, stage,
      x: Math.max(8, Math.min(bounds.left, window.innerWidth - Math.min(272, window.innerWidth - 16) - 8)),
      y: bounds.bottom + 150 > window.innerHeight ? Math.max(8, bounds.top - 154) : bounds.bottom + 6,
    });
  }

  return <Card className={styles.panel} onKeyDown={(event) => { if (event.key === "Escape") setTip(null); }}>
    <div className={styles.heading}>
      <div>{headingContent}</div>
      <Select aria-label={t("timeline.scale")} value={scale} onChange={(event) => { setScale(event.target.value); setTip(null); }}>
        {SCALES.map((value) => <option key={value} value={value}>{t(`timeline.${value}`)}</option>)}
      </Select>
    </div>
    <ul className={styles.legend}>
      {["registration", "admission", "training", "completed", "planned", "today"].map((item) => (
        <li key={item}><span className={styles.dot} data-tone={item} />{t(`timeline.${item}`)}</li>
      ))}
    </ul>
    <div className={styles.timeline} style={{ "--gantt-rows": rows.length + 1 }}>
      <div className={styles.timelineNames}>
        <div className={styles.axisHeading}>{t("timeline.programPhase")}</div>
        {rows.map(({ key, program, open, stage }) => <div key={key} className={stage ? styles.stageName : styles.programName}>
          {stage ? <>
            <span>{t(`timeline.${stage.id}`)}</span>
            <span>{dayLabel(stage.from)} – {dayLabel(stage.until - 1)}</span>
          </> : <>
            {programTitle(program, open)}
            <span>{phaseLabel(program)} · {t("timeline.days", { count: ordinal(program.end_date) - ordinal(program.start_date) + 1 })}</span>
          </>}
        </div>)}
      </div>
      <div className={styles.timelineScroll} role="region" tabIndex={0} aria-label={heading}
        style={{ "--gantt-min": `${Math.max(440, ticks.length * minTickWidth)}px` }}>
        <div className={styles.axis}>
          {ticks.map(({ day, next }, i) => <span key={day} style={{ insetInlineStart: `${position(day)}%`, inlineSize: `${position(next) - position(day)}%` }}>{labels[i]}</span>)}
          {from <= date && date < until && <i className={styles.today} style={{ insetInlineStart: `${position(date)}%` }} />}
        </div>
        {rows.map(({ key, program, stage, items }) => (
          <div key={key} className={`${styles.timelineTrack} ${!stage ? styles.groupTrack : ""}`} style={{ backgroundImage: background }}>
            {items.map((item) => {
              const id = `${key}-${item.id}`;
              const days = item.until - item.from;
              return <Link key={item.id} to={programLink(program.id, item.id === "training" ? "overview" : "recruitment")}
                className={styles.timelineBar} data-tone={item.tone ?? item.id}
                aria-label={t("timeline.barLabel", { name: program.name, stage: t(`timeline.${item.id}`), days: t("timeline.days", { count: days }) })}
                aria-describedby={tip?.id === id ? tooltipId : undefined}
                style={{ insetInlineStart: `${position(item.from)}%`, inlineSize: `${position(item.until) - position(item.from)}%` }}
                onMouseEnter={(event) => showTip(event.currentTarget, id, program, item)} onMouseLeave={() => setTip(null)}
                onFocus={(event) => showTip(event.currentTarget, id, program, item)} onBlur={() => setTip(null)} onClick={() => setTip(null)}>
                <span>{position(item.until) - position(item.from) > 8 && number.format(days)}</span>
              </Link>;
            })}
            {!stage && program.completion_date && ordinal(program.completion_date) >= from && ordinal(program.completion_date) <= until &&
              <i aria-hidden className={styles.completionMarker} style={{ insetInlineStart: `clamp(4px, ${position(ordinal(program.completion_date))}%, calc(100% - 4px))` }} />}
            {from <= date && date < until && <i className={styles.today} style={{ insetInlineStart: `${position(date)}%` }} />}
          </div>
        ))}
      </div>
    </div>
    {tip && <div id={tooltipId} role="tooltip" className={styles.tooltip} style={{ left: tip.x, top: tip.y }}>
      <strong>{tip.program.name}</strong>
      <span>{t(`timeline.${tip.stage.id}`)} · {phaseLabel(tip.program)}</span>
      <span>{dayLabel(tip.stage.from)} – {dayLabel(tip.stage.until - 1)}</span>
      <span>{t("timeline.days", { count: tip.stage.until - tip.stage.from })}</span>
      <span>{t("timeline.counts", { applicants: number.format(tip.program.applicants), enrolled: number.format(tip.program.enrollments) })}</span>
      <span>{t("timeline.outcomes", { active: number.format(tip.program.active), completed: number.format(tip.program.completed) })}</span>
    </div>}
  </Card>;
}
