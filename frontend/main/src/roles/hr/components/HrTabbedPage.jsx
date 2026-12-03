import { useTranslation } from "react-i18next";
import { Navigate, useLocation } from "react-router-dom";
import HrTabBar, { useHrTabs } from "./HrTabs";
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

export default function HrTabbedPage({ title, tabs, compactTab }) {
  const { t } = useTranslation("hr");
  const { selected, select } = useHrTabs(tabs.map(({ id }) => id));
  const { Component } = tabs.find(({ id }) => id === selected);

  return (
    <div className={selected === compactTab ? `${styles.page} ${styles.flushStart}` : styles.page}
      data-page-scroll={selected === compactTab ? "" : undefined}>
      <HrTabBar label={t(title)} tabs={tabs.map(({ id, label }) => ({ id, text: t(label) }))}
        prefix="hr" panelId="hr-tab-panel" selected={selected} select={select} />
      <div id="hr-tab-panel" className={styles.panel} role="tabpanel" aria-labelledby={`hr-tab-${selected}`}>
        <Component key={selected} />
      </div>
    </div>
  );
}
