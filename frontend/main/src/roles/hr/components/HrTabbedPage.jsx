import { useTranslation } from "react-i18next";
import { Navigate, useLocation, useSearchParams } from "react-router-dom";
import Button from "../../../components/ui/Button";
import styles from "./HrTabbedPage.module.css";

export function LegacyHrRoute({ path, tab, legacy }) {
  const { search, hash } = useLocation();
  const next = new URLSearchParams(search);
  if (legacy === "matching" && next.get("tab") === "positions" && !next.has("section")) {
    next.set("section", "positions");
  }
  if (legacy === "attendance" && ["absence", "leave"].includes(next.get("tab")) && !next.has("record_type")) {
    next.set("record_type", next.get("tab"));
  }
  if (tab) next.set("tab", tab);
  return <Navigate replace to={{ pathname: `/hr/${path}`, search: next.toString(), hash }} />;
}

export default function HrTabbedPage({ title, tabs }) {
  const { t, i18n } = useTranslation("hr");
  const [query, setQuery] = useSearchParams();
  const selected = tabs.find((tab) => tab.id === query.get("tab")) ?? tabs[0];
  const { Component } = selected;

  function select(id) {
    if (id !== selected.id) setQuery({ tab: id });
  }

  function onKeyDown(event) {
    let index = tabs.indexOf(selected);
    if (event.key === "Home") index = 0;
    else if (event.key === "End") index = tabs.length - 1;
    else if (event.key === "ArrowLeft" || event.key === "ArrowRight") {
      const backward = (event.key === "ArrowLeft") === (i18n.dir() === "ltr");
      index = (index + tabs.length + (backward ? -1 : 1)) % tabs.length;
    } else return;

    event.preventDefault();
    event.currentTarget.querySelectorAll('[role="tab"]')[index].focus();
    select(tabs[index].id);
  }

  return (
    <div className={styles.page}>
      <div role="tablist" aria-label={t(title)} className={styles.tabs}
        style={{ gridTemplateColumns: `repeat(${tabs.length}, minmax(0, 1fr))` }} onKeyDown={onKeyDown}>
        {tabs.map(({ id, label }) => (
          <Button key={id} id={`hr-tab-${id}`} role="tab" aria-selected={selected.id === id}
            aria-controls={selected.id === id ? "hr-tab-panel" : undefined} tabIndex={selected.id === id ? 0 : -1}
            className={styles.tab} variant={selected.id === id ? "primary" : "secondary"} onClick={() => select(id)}>
            {t(label)}
          </Button>
        ))}
      </div>
      <div id="hr-tab-panel" className={styles.panel} role="tabpanel" aria-labelledby={`hr-tab-${selected.id}`}>
        <Component key={selected.id} />
      </div>
    </div>
  );
}
