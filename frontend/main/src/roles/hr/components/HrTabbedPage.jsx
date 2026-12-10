import { ProgramWorkspace } from "../workspace/ProgramWorkspace";
import ProgramHistory from "../workspace/ProgramHistory";
import { useTranslation } from "react-i18next";
import { Navigate, useLocation } from "react-router-dom";
import HrTabBar, { useHrTabs } from "./HrTabs";
import layout from "../../../components/layout/PageLayout.module.css";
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
  const { t } = useTranslation("hr");
  const { selected, select } = useHrTabs(tabs.map(({ id }) => id));
  const { Component, label, listLayout, current } = tabs.find(({ id }) => id === selected);
  const { pathname, search, hash } = useLocation();

  const params = new URLSearchParams(search);
  const legacyProgramFilter = selected === "attendance" && params.has("program_id");
  if (current && (params.has("training_program_id") || legacyProgramFilter)) {
    params.delete("training_program_id");
    if (legacyProgramFilter) params.delete("program_id");
    return <Navigate replace to={{ pathname, search: params.toString(), hash }} />;
  }

  const record = { matching: "applicants", "english-scores": "applicants", surveys: "surveys" }[selected];
  const renderHistory = (program) => selected === "surveys"
    ? <Component key={selected} />
    : <ProgramHistory key={record} program={program} initial={record} />;
  return (
    <div className={`${styles.page} ${layout.tabbed}`} data-page-scroll={listLayout ? "" : undefined}>
      <HrTabBar label={t(title)} tabs={tabs.map(({ id, label }) => ({ id, text: t(label) }))}
        prefix="hr" panelId="hr-tab-panel" selected={selected} select={select} />
      <div id="hr-tab-panel" className={listLayout ? layout.stack : styles.panel} role="tabpanel" aria-labelledby={`hr-tab-${selected}`}>
        {record ? <ProgramWorkspace title={t(label)} history={renderHistory} allowsCompleted={selected === "surveys"}><Component key={selected} /></ProgramWorkspace> : <Component key={selected} />}
      </div>
    </div>
  );
}
