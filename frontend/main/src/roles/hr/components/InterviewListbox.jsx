import { useEffect, useRef, useState } from "react";
import { Check, ChevronDown, Search } from "lucide-react";
import styles from "./ScheduleInterviewModal.module.css";

export default function InterviewListbox({
  id, label, options, value, onChange, onBlur, placeholder, icon: Icon,
  disabled, errorId, searchLabel, emptyLabel,
}) {
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [activeIndex, setActiveIndex] = useState(0);
  const root = useRef(null);
  const trigger = useRef(null);
  const search = useRef(null);
  const list = useRef(null);
  const listId = `${id}-options`;
  const selected = options.find((option) => option.value === value);
  const term = query.trim().toLocaleLowerCase();
  const visible = term ? options.filter(({ label, detail }) =>
    `${label} ${detail ?? ""}`.toLocaleLowerCase().includes(term)) : options;
  const active = visible[activeIndex];
  const activeId = active ? `${listId}-${activeIndex}` : undefined;

  useEffect(() => {
    if (!open) return;
    (search.current ?? list.current)?.focus({ preventScroll: true });

    function onOutsidePointer(event) {
      if (!root.current?.contains(event.target)) {
        if (root.current?.contains(document.activeElement)) {
          trigger.current?.focus({ preventScroll: true });
        }
        setOpen(false);
      }
    }
    document.addEventListener("pointerdown", onOutsidePointer);
    return () => document.removeEventListener("pointerdown", onOutsidePointer);
  }, [open]);

  useEffect(() => {
    if (open && activeId) {
      document.getElementById(activeId)?.scrollIntoView?.({ block: "nearest" });
    }
  }, [open, activeId]);

  function openList(preferLast = false) {
    const index = options.findIndex((option) => option.value === value);
    setQuery("");
    setActiveIndex(index < 0 ? (preferLast ? Math.max(0, options.length - 1) : 0) : index);
    setOpen(true);
  }

  function closeList() {
    trigger.current?.focus({ preventScroll: true });
    setOpen(false);
  }

  function choose(option) {
    onChange(option.value);
    closeList();
  }

  function handleListKey(event) {
    switch (event.key) {
      case "Escape":
        event.preventDefault();
        event.stopPropagation();
        closeList();
        return;
      case "Tab":
        closeList();
        return;
      case "ArrowDown":
        event.preventDefault();
        setActiveIndex(Math.min(activeIndex + 1, Math.max(visible.length - 1, 0)));
        return;
      case "ArrowUp":
        event.preventDefault();
        setActiveIndex(Math.max(activeIndex - 1, 0));
        return;
      case "Home":
      case "End":
        if (event.target === search.current) return;
        event.preventDefault();
        setActiveIndex(event.key === "Home" ? 0 : Math.max(visible.length - 1, 0));
        return;
      case " ":
        if (event.target === search.current) return;
        break;
      case "Enter":
        break;
      default:
        return;
    }
    event.preventDefault();
    if (active) choose(active);
  }

  return (
    <div ref={root} className={styles.field} onBlur={(event) => {
      if (!event.currentTarget.contains(event.relatedTarget)) {
        setOpen(false);
        onBlur();
      }
    }}>
      <label id={`${id}-label`} htmlFor={id}>{label}</label>
      <button
        ref={trigger}
        type="button"
        id={id}
        className={`${styles.control} ${styles.trigger}`}
        aria-labelledby={`${id}-label ${id}-value`}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={open ? listId : undefined}
        aria-invalid={Boolean(errorId)}
        aria-describedby={errorId}
        disabled={disabled}
        onClick={() => open ? closeList() : openList()}
        onKeyDown={(event) => {
          if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            openList(event.key === "ArrowUp");
          }
        }}
      >
        {Icon && <Icon size={18} className={styles.fieldIcon} aria-hidden="true" />}
        <span id={`${id}-value`} className={selected ? styles.triggerValue : styles.placeholder}>
          {selected?.label ?? placeholder}
        </span>
        <ChevronDown size={16} className={styles.chevron} aria-hidden="true" />
      </button>
      {open && <div className={styles.popup} onKeyDown={handleListKey}>
        {searchLabel && <div className={styles.search}>
          <Search size={16} aria-hidden="true" className={styles.fieldIcon} />
          <input
            ref={search}
            role="combobox"
            tabIndex={-1}
            autoComplete="off"
            aria-label={searchLabel}
            aria-autocomplete="list"
            aria-expanded="true"
            aria-controls={listId}
            aria-activedescendant={activeId}
            placeholder={searchLabel}
            value={query}
            onChange={(event) => {
              setQuery(event.target.value);
              setActiveIndex(0);
            }}
          />
        </div>}
        <ul
          ref={list}
          id={listId}
          className={styles.listbox}
          role="listbox"
          tabIndex={-1}
          aria-labelledby={`${id}-label`}
          aria-activedescendant={searchLabel ? undefined : activeId}
          aria-required="true"
        >
          {visible.map((option, index) => (
            <li
              key={option.value}
              id={`${listId}-${index}`}
              role="option"
              aria-selected={value === option.value}
              data-active={index === activeIndex ? "true" : undefined}
              className={styles.option}
              onMouseDown={(event) => event.preventDefault()}
              onClick={() => choose(option)}
            >
              {option.initials && <span className={styles.avatar} aria-hidden="true">{option.initials}</span>}
              <span className={styles.optionText}>
                <span>{option.label}</span>
                {option.detail && <small>{option.detail}</small>}
              </span>
              {value === option.value && <Check size={17} className={styles.check} aria-hidden="true" />}
            </li>
          ))}
          {!visible.length && <li className={styles.empty} role="option" aria-disabled="true">{emptyLabel}</li>}
        </ul>
      </div>}
    </div>
  );
}
