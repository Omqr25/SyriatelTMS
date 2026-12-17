import { useEffect, useId, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { useTranslation } from "react-i18next";
import { CalendarDays, Check, ChevronDown, Search } from "lucide-react";
import Badge from "../../../components/ui/Badge";
import { Input } from "../../../components/ui/Field";
import fieldStyles from "../../../components/ui/Field.module.css";
import { formatProgramDate, isHistoricalProgram, programPhase } from "./programPresentation";
import styles from "./ProgramSelector.module.css";

const tones = { upcoming: "amber", registration_open: "green", in_progress: "blue" };

function popupPosition(trigger, viewport) {
  const rect = trigger.getBoundingClientRect();
  const viewportTop = viewport?.offsetTop ?? 0;
  const viewportLeft = viewport?.offsetLeft ?? 0;
  const viewportWidth = viewport?.width ?? window.innerWidth;
  const viewportHeight = viewport?.height ?? window.innerHeight;
  const width = Math.min(rect.width, viewportWidth - 16);
  const below = viewportTop + viewportHeight - rect.bottom - 14;
  const above = rect.top - viewportTop - 14;
  const opensAbove = below < 320 && above > below;
  return {
    left: Math.max(viewportLeft + 8, Math.min(rect.left, viewportLeft + viewportWidth - width - 8)),
    width,
    maxHeight: Math.max(0, Math.min(320, opensAbove ? above : below)),
    ...(opensAbove ? { bottom: window.innerHeight - rect.top + 6 } : { top: rect.bottom + 6 }),
  };
}

export default function ProgramSelector({ programs, selected, onSelect, date, emptyLabel, wrapName = false, showSelectedStatus = true, showOptionDates = true }) {
  const { t, i18n } = useTranslation("hr");
  const noSelection = emptyLabel ?? t("workspace.choose");
  const id = useId();
  const trigger = useRef(null);
  const popup = useRef(null);
  const input = useRef(null);
  const options = useRef(null);
  const [position, setPosition] = useState(null);
  const [query, setQuery] = useState("");
  const [activeIndex, setActiveIndex] = useState(0);
  const open = position !== null;
  const selectedId = selected ? String(selected.id) : "";
  const term = query.trim().toLocaleLowerCase(i18n.language);
  const groups = [
    { label: t("workspace.selector.current"), rows: [] },
    { label: t("workspace.selector.historical"), rows: [] },
  ];

  for (const program of programs) {
    const phase = programPhase(program);
    const archived = program.administratively_archived_at || program.archived_at || phase === "archived";
    const status = program.is_draft ? "draft" : archived ? "archived" : phase;
    const label = status === "draft" || status === "archived"
      ? t(`workspace.selector.${status}`)
      : status ? t(`registration.phases.${status}`) : "";
    const historical = !program.is_draft && (archived || isHistoricalProgram(program, phase));
    groups[historical ? 1 : 0].rows.push({ program, value: String(program.id), label, tone: tones[status] });
  }

  const clear = { value: "" };
  const allOptions = groups.flatMap(({ rows }) => rows);
  const closedStatus = showSelectedStatus ? allOptions.find(({ value }) => value === selectedId) : undefined;
  const filteredGroups = term ? groups.map(({ label, rows }) => ({
    label, rows: rows.filter(({ program }) => program.name.toLocaleLowerCase(i18n.language).includes(term)),
  })) : groups;
  const visible = [...(term ? [] : [clear]), ...filteredGroups.flatMap(({ rows }) => rows)];
  const active = visible[activeIndex];
  const optionId = (value) => `${id}-option-${value || "none"}`;

  useEffect(() => {
    if (!open) return;
    const viewport = window.visualViewport;
    const update = (event) => {
      if (!trigger.current || (event?.target instanceof Node && popup.current?.contains(event.target))) return;
      setPosition(popupPosition(trigger.current, viewport));
    };
    input.current?.focus({ preventScroll: true });
    const outsidePointer = (event) => {
      if (trigger.current?.contains(event.target) || popup.current?.contains(event.target)) return;
      if (popup.current?.contains(document.activeElement)) trigger.current?.focus({ preventScroll: true });
      setPosition(null);
    };
    const outsideFocus = (event) => {
      if (!trigger.current?.contains(event.target) && !popup.current?.contains(event.target)) setPosition(null);
    };
    const resize = typeof ResizeObserver !== "undefined" ? new ResizeObserver(update) : null;
    resize?.observe(trigger.current);
    window.addEventListener("resize", update);
    window.addEventListener("scroll", update, true);
    viewport?.addEventListener("resize", update);
    viewport?.addEventListener("scroll", update);
    document.addEventListener("pointerdown", outsidePointer);
    document.addEventListener("focusin", outsideFocus);
    return () => {
      resize?.disconnect();
      window.removeEventListener("resize", update);
      window.removeEventListener("scroll", update, true);
      viewport?.removeEventListener("resize", update);
      viewport?.removeEventListener("scroll", update);
      document.removeEventListener("pointerdown", outsidePointer);
      document.removeEventListener("focusin", outsideFocus);
    };
  }, [open]);

  const activeId = open && active ? optionId(active.value) : undefined;
  useEffect(() => {
    if (!activeId || !options.current) return;
    const list = options.current;
    const option = document.getElementById(activeId);
    if (!option) return;
    const outer = list.getBoundingClientRect();
    const inner = option.getBoundingClientRect();
    if (inner.top < outer.top) list.scrollTop -= outer.top - inner.top;
    else if (inner.bottom > outer.bottom) list.scrollTop += inner.bottom - outer.bottom;
  }, [activeId]);

  function show(last = false) {
    setQuery("");
    const current = allOptions.findIndex(({ value }) => value === selectedId);
    setActiveIndex(current >= 0 ? current + 1 : last ? allOptions.length : Math.min(1, allOptions.length));
    setPosition(popupPosition(trigger.current, window.visualViewport));
  }

  function close() {
    setQuery("");
    setPosition(null);
    trigger.current?.focus({ preventScroll: true });
  }

  function choose({ value }) {
    close();
    if (value !== selectedId) onSelect(value);
  }

  function handleKey(event) {
    if (event.nativeEvent.isComposing) return;
    if (event.key === "Escape") {
      event.preventDefault();
      event.stopPropagation();
      close();
    } else if (event.key === "Tab") {
      close();
    } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      const direction = event.key === "ArrowDown" ? 1 : -1;
      setActiveIndex((index) => Math.max(0, Math.min(index + direction, visible.length - 1)));
    } else if (event.key === "Enter") {
      event.preventDefault();
      if (active) choose(active);
    }
  }

  function renderOption(option) {
    const { program, value, label, tone } = option;
    return <div key={value} id={optionId(value)} role="option" aria-selected={value === selectedId}
      data-active={active?.value === value ? "" : undefined} className={styles.option}
      onMouseDown={(event) => event.preventDefault()} onClick={() => choose(option)}>
      <div className={styles.optionText}>
        <bdi>{program?.name ?? noSelection}</bdi>
        {program && showOptionDates && <span className={styles.dates}>
          <bdi dir="ltr"><bdi>{formatProgramDate(date, program.start_date)}</bdi> – <bdi>{formatProgramDate(date, program.end_date)}</bdi></bdi>
        </span>}
      </div>
      {label && <Badge tone={tone}>{label}</Badge>}
      <span className={styles.check}>{value === selectedId && <Check size={16} aria-hidden="true" />}</span>
    </div>;
  }

  return <div className={styles.selector} data-wrap-name={wrapName ? "" : undefined}>
    <label className={fieldStyles.label} id={`${id}-label`} htmlFor={`${id}-trigger`}>{t("workspace.program")}</label>
    <button ref={trigger} id={`${id}-trigger`} type="button" className={`${fieldStyles.control} ${styles.trigger}`}
      aria-haspopup="listbox" aria-expanded={open} aria-controls={open ? `${id}-list` : undefined}
      aria-labelledby={`${id}-label ${id}-value`} aria-describedby={closedStatus?.label ? `${id}-status` : undefined}
      onClick={() => open ? close() : show()}
      onKeyDown={(event) => {
        if (event.key !== "ArrowDown" && event.key !== "ArrowUp") return;
        event.preventDefault();
        if (!open) show(event.key === "ArrowUp");
      }}>
      <CalendarDays size={16} aria-hidden="true" />
      <bdi id={`${id}-value`} className={styles.value} title={selected?.name}>{selected?.name ?? noSelection}</bdi>
      {closedStatus?.label && <span id={`${id}-status`} className={styles.status}>
        <Badge tone={closedStatus.tone}>{closedStatus.label}</Badge>
      </span>}
      <ChevronDown size={16} className={styles.chevron} aria-hidden="true" />
    </button>
    {open && createPortal(<div ref={popup} className={styles.popup} style={position}>
      <div className={styles.search}>
        <Search size={16} aria-hidden="true" />
        <Input ref={input} role="combobox" aria-label={t("workspace.selector.search")} aria-expanded="true"
          aria-autocomplete="list" aria-controls={`${id}-list`} aria-activedescendant={activeId}
          placeholder={t("workspace.selector.search")} autoComplete="off" value={query} onKeyDown={handleKey}
          onChange={(event) => { setQuery(event.target.value); setActiveIndex(0); }} />
      </div>
      <div ref={options} id={`${id}-list`} role="listbox" aria-labelledby={`${id}-label`} className={styles.list}>
        {!term && renderOption(clear)}
        {filteredGroups.map(({ label, rows }) => rows.length > 0 && <div key={label} role="group" aria-label={label}>
          <div className={styles.groupLabel} aria-hidden="true">{label}</div>
          {rows.map(renderOption)}
        </div>)}
      </div>
      {!visible.length && <p className={styles.empty} role="status">{t("workspace.selector.empty")}</p>}
    </div>, document.body)}
  </div>;
}
