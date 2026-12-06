import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import api from "../../../Api/axios";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Input, Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Pagination from "../../../components/ui/Pagination";
import Table from "../../../components/ui/Table";
import HrTabBar, { useHrTabs } from "../components/HrTabs";
import ProgramHistory from "../workspace/ProgramHistory";
import { ProgramWorkspace, useProgramWorkspace } from "../workspace/ProgramWorkspace";
import styles from "../workspace/Workspace.module.css";

const phases = ["upcoming", "registration_open", "registration_closed", "in_progress", "completed"];
const generalMetrics = ["programs", "upcoming", "in_progress", "completed_programs", "applicants", "unique_applicants",
  "accepted", "conducted", "active", "completed_trainees", "dismissed", "issued", "departments", "supervisors",
  "survey_participation", "average_evaluation", "completion"];
const programMetrics = ["applicants", "assigned", "qualified", "scheduled", "conducted", "accepted", "rejected",
  "enrolled", "active", "completed_trainees", "dismissed", "evaluated", "average_evaluation", "absence_days",
  "approved_leave", "tasks", "announcements", "surveys", "survey_participation", "issued", "completion"];

function useReport(path, filters = {}) {
  const key = JSON.stringify([path, filters]);
  const [result, setResult] = useState(null);
  const [revision, retry] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    api.get(path, { params: filters, signal: controller.signal }).then(({ data }) => {
      if (!controller.signal.aborted) setResult({ key, data: data.data });
    }).catch(() => {
      if (!controller.signal.aborted) setResult({ key, error: true });
    });
    return () => controller.abort();
  }, [key, revision]);
  return { ...(result?.key === key ? result : {}), retry: () => { setResult(null); retry((value) => value + 1); } };
}

function MetricGrid({ values, keys, t, locale }) {
  const number = new Intl.NumberFormat(locale, { maximumFractionDigits: 2 });
  const percent = new Intl.NumberFormat(locale, { style: "percent", maximumFractionDigits: 1 });
  return <div className={styles.metricGrid}>{keys.map((key) => {
    const value = values[key];
    return <Card key={key} className={styles.metric}>
      <span>{t(`workspace.metric.${key}`)}</span>
      <strong>{typeof value === "object" && value !== null
        ? (value.percent == null ? "—" : percent.format(value.percent / 100))
        : value == null ? "—" : number.format(value)}</strong>
      {value?.denominator > 0 && <span><bdi>{number.format(value.numerator)} / {number.format(value.denominator)}</bdi></span>}
    </Card>;
  })}</div>;
}

function Chart({ title, rows, series, label, t, locale }) {
  const number = new Intl.NumberFormat(locale);
  const max = Math.max(1, ...rows.flatMap((row) => series.map((key) => Number(row[key]))));
  return <Card className={styles.chart}>
    <h2>{title}</h2>
    {!rows.length ? <p>{t("workspace.noRecords")}</p> : <ul className={styles.chartRows}>
      {rows.map((row) => <li key={row.id ?? label(row)}>
        <strong>{label(row)}</strong>
        <div className={styles.chartLabel}>{series.map((key) => <span key={key}>
          {t(`workspace.metric.${key}`)} {number.format(row[key])}
        </span>)}</div>
        {series.map((key) => <div key={key} className={styles.track} aria-hidden="true">
          <span style={{ inlineSize: `${100 * Number(row[key]) / max}%` }} />
        </div>)}
      </li>)}
    </ul>}
  </Card>;
}

function Failure({ retry, t }) {
  return <Card role="alert">{t("workspace.loadError")} <Button onClick={retry}>{t("dashboard.retry")}</Button></Card>;
}

function GeneralOverview() {
  const { t, i18n } = useTranslation("hr");
  const [filter, setFilter] = useState({});
  const [mode, setMode] = useState("all");
  const [page, setPage] = useState(1);
  const { data, error, retry } = useReport("dashboard/hr/overview", { ...filter, page });
  const set = (key, value) => { setPage(1); setFilter((previous) => ({ ...previous, [key]: value || undefined })); };
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "Asia/Damascus" });
  const format = (value) => date.format(new Date(`${value}T12:00:00+03:00`));
  return <div className={styles.stack}>
    <Card className={styles.controls}>
      <label>{t("workspace.period")}
        <Select value={mode} onChange={(event) => {
          setMode(event.target.value); setPage(1); setFilter(({ phase }) => ({ phase }));
        }}>
          {["all", "year", "range"].map((item) => <option key={item} value={item}>{t(`workspace.${item}`)}</option>)}
        </Select>
      </label>
      {mode === "year" && <label>{t("workspace.year")}<Input type="number" min="1900" max="9998" defaultValue=""
        onBlur={(event) => set("year", event.target.value.length === 4 ? event.target.value : undefined)} /></label>}
      {mode === "range" && ["from", "to"].map((key) => <label key={key}>{t(`workspace.${key}`)}
        <Input type="date" onChange={(event) => set(key, event.target.value)} />
      </label>)}
      <label>{t("common:label.status")}<Select value={filter.phase ?? ""} onChange={(event) => set("phase", event.target.value)}>
        <option value="">{t("workspace.allPhases")}</option>
        {phases.map((phase) => <option key={phase} value={phase}>{t(`registration.phases.${phase}`)}</option>)}
      </Select></label>
    </Card>
    {error ? <Failure t={t} retry={retry} /> : !data ? <Loading /> : <>
      <MetricGrid values={data.statistics} keys={generalMetrics} t={t} locale={i18n.language} />
      <div className={styles.charts}>
        <Chart title={t("workspace.compare")} rows={data.programs.data} series={["applicants", "enrollments"]} label={(row) => row.name} t={t} locale={i18n.language} />
        <Chart title={t("workspace.outcomes")} rows={data.programs.data.filter((row) => row.phase === "completed")}
          series={["enrollments", "completed"]} label={(row) => row.name} t={t} locale={i18n.language} />
        <Chart title={t("workspace.recruitment")} rows={data.recruitment} series={["applicants", "accepted"]} label={(row) => row.period} t={t} locale={i18n.language} />
        <Chart title={t("workspace.activity")} rows={data.activity} series={["programs"]} label={(row) => row.year} t={t} locale={i18n.language} />
      </div>
      <Table rows={data.programs.data} emptyText={t("workspace.noPrograms")} columns={[
        { key: "name", header: t("workspace.program") },
        { key: "phase", header: t("common:label.status"), render: (row) => <Badge>{t(`registration.phases.${row.phase}`)}</Badge> },
        { key: "dates", header: t("workspace.trainingDates"), render: (row) => <bdi>{format(row.start_date)} – {format(row.end_date)}</bdi> },
        { key: "applicants", header: t("workspace.metric.applicants") },
        { key: "enrollments", header: t("workspace.metric.enrolled") },
        { key: "action", header: t("workspace.details"), render: (row) => <Link to={`?tab=program&training_program_id=${row.id}`}>{t("workspace.open")}</Link> },
      ]} />
      <Pagination currentPage={data.programs.current_page} totalPages={data.programs.last_page} onPageChange={setPage} />
    </>}
  </div>;
}

function ProgramOverview() {
  const { t, i18n } = useTranslation("hr");
  const program = useProgramWorkspace();
  const [params] = useSearchParams();
  const { data, error, retry } = useReport(`dashboard/hr/programs/${program.id}`);
  const phase = data?.program?.lifecycle_phase;
  const historical = phase === "completed" || data?.program?.administratively_archived_at;
  const scoped = `training_program_id=${program.id}`;
  if (error) return <Failure t={t} retry={retry} />;
  if (!data) return <Loading />;
  return <div className={styles.stack}>
    <Card className={styles.stack}>
      <h2 className={styles.sectionTitle}>{t(`registration.phases.${phase}`)}</h2>
      <p>{t(`workspace.phaseInfo.${phase}`)}</p>
      {phase === "upcoming" && <p>{t("workspace.readiness", {
        form: t(data.readiness.application_form_published ? "workspace.ready" : "workspace.pending"),
        positions: data.readiness.positions,
      })}</p>}
      {!historical && <div className={styles.links}>
        <Link to={`/hr/applicants?${scoped}`}>{t("navigation.applicants")}</Link>
        <Link to={`/hr/admissions?${scoped}`}>{t("navigation.admissions")}</Link>
        <Link to={`/hr/trainees?${scoped}`}>{t("navigation.trainees")}</Link>
        {phase === "in_progress" && <Link to={`/hr/content?${scoped}`}>{t("navigation.content")}</Link>}
      </div>}
    </Card>
    <MetricGrid values={data.statistics} keys={programMetrics} t={t} locale={i18n.language} />
    {historical && <ProgramHistory program={program} initial={params.get("records") ?? "applicants"} />}
  </div>;
}

export default function DashboardPage() {
  const { t } = useTranslation("hr");
  const { selected, select } = useHrTabs(["general", "program"]);
  return <div className={styles.stack} data-page-scroll="">
    <HrTabBar label={t("nav.dashboard")} prefix="dashboard" panelId="dashboard-panel" selected={selected} select={select}
      tabs={["general", "program"].map((id) => ({ id, text: t(id === "program" ? "workspace.programOverview" : "workspace.general") }))} />
    <div id="dashboard-panel" role="tabpanel" aria-labelledby={`dashboard-tab-${selected}`} className={styles.stack}>
      {selected === "general" ? <GeneralOverview /> : <ProgramWorkspace><ProgramOverview /></ProgramWorkspace>}
    </div>
  </div>;
}
