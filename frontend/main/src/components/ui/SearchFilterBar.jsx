import { useEffect, useId, useRef, useState } from "react";
import { RotateCcw, Search, SlidersHorizontal, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import Badge from "./Badge";
import Button from "./Button";
import Card from "./Card";
import { Input } from "./Field";
import styles from "./SearchFilterBar.module.css";

export default function SearchFilterBar({ search, activeFilters = [], onReset, rowStart, rowEnd, resetKey, children }) {
  const { t } = useTranslation("common");
  const panelId = useId();
  const searchField = useRef(null);
  const toggle = useRef(null);
  const [open, setOpen] = useState(false);
  const count = activeFilters.length;
  const reset = onReset && (
    <Button variant="secondary" size="sm" onClick={onReset}>
      <RotateCcw size={16} aria-hidden="true" /> {t("action.reset")}
    </Button>
  );

  useEffect(() => setOpen(false), [resetKey]);

  function closePanel(event) {
    if (!children || !open || event.key !== "Escape") return;
    event.preventDefault();
    setOpen(false);
    toggle.current?.querySelector("button")?.focus();
  }

  return (
    <Card as="div" padded={!rowStart} className={rowStart ? styles.embedded : styles.bar} onKeyDown={closePanel}>
      <div className={rowStart ? styles.embeddedRow : styles.row}>
        {rowStart}
        {search && (
          <div className={styles.search} ref={searchField}>
            <Search size={18} className={styles.searchIcon} aria-hidden="true" />
            <Input type="search" aria-label={search.label} placeholder={search.placeholder ?? search.label}
              value={search.value} maxLength={search.maxLength} onChange={(event) => search.onChange(event.target.value)} />
            {search.value && (
              <Button variant="secondary" className={styles.clear} aria-label={t("searchFilter.clearSearch")}
                onClick={() => {
                  searchField.current?.querySelector("input")?.focus();
                  if (search.onClear) search.onClear();
                  else search.onChange("");
                }}>
                <X size={16} aria-hidden="true" />
              </Button>
            )}
          </div>
        )}
        {children && (
          <div className={styles.toggle} ref={toggle}>
            <Button variant={open ? "soft" : "secondary"} className={styles.toggleButton}
              aria-label={count ? t("searchFilter.activeFilters", { count }) : t("searchFilter.filters")}
              aria-expanded={open} aria-controls={panelId} onClick={() => setOpen(!open)}>
              <SlidersHorizontal size={24} aria-hidden="true" />
            </Button>
            {count > 0 && <span className={styles.count} aria-hidden="true"><Badge tone="red">{count}</Badge></span>}
          </div>
        )}
        {rowEnd && <div className={styles.rowEnd}>{rowEnd}</div>}
      </div>
      {count > 0 && (
        <div className={styles.chips}>
          {activeFilters.map(({ key, label, onRemove }) => (
            <Button key={key} variant="soft" size="sm" className={styles.chip}
              aria-label={t("searchFilter.removeFilter", { label })}
              onClick={() => {
                toggle.current?.querySelector("button")?.focus();
                onRemove();
              }}>
              {label} <X size={14} aria-hidden="true" />
            </Button>
          ))}
        </div>
      )}
      {children && (
        <div id={panelId} className={rowStart ? undefined : styles.panel} hidden={!open}>
          {children}
          {reset && <div className={styles.actions}>{reset}</div>}
        </div>
      )}
    </Card>
  );
}
