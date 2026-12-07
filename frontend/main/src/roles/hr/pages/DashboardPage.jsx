import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import api from "../../../Api/axios";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Pagination from "../../../components/ui/Pagination";
import Table from "../../../components/ui/Table";
import HrTabBar, { useHrTabs } from "../components/HrTabs";
import ProgramHistory from "../workspace/ProgramHistory";
import { ProgramWorkspace, useProgramWorkspace } from "../workspace/ProgramWorkspace";
import PortfolioTimeline from "../analytics/PortfolioTimeline";
import styles from "../analytics/AnalyticsDashboard.module.css";

const phases = ["upcoming", "registration_open", "registration_closed", "in_progress", "completed"];
const sections = ["overview", "recruitment", "training", "departments", "feedback"];
const portfolioLabels = ["programs", "applicants", "enrolled", "completion"];
const profileLabels = ["applicants", "enrolled", "active", "completed_trainees"];
const palette = ["#527366", "#c52c36", "#708199", "#a9b6c8", "#637b9e", "#906725", "#9e613d", "#78808e"];

export function useAnalyticsReport(path, filters = {}) {
  const key = JSON.stringify([path, filters]);
  const [result, setResult] = useState(null);
  const [revision, retry] = useState(0);
  useEffect(() => {
    const [url, params] = JSON.parse(key);
    if (!url) return;
    const controller = new AbortController();
    api.get(url, { params, signal: controller.signal }).then(({ data }) => {
      if (!controller.signal.aborted) setResult({ key, data: data.data });
    }).catch(() => {
      if (!controller.signal.aborted) setResult({ key, error: true });
    });
    return () => controller.abort();
  }, [key, revision]);
  return { ...(result?.key === key ? result : {}), retry: () => { setResult(null); retry((value) => value + 1); } };
}

function useLabels() {
  const { t, i18n } = useTranslation("analytics");
  const number = new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 2 });
  const percent = new Intl.NumberFormat(i18n.language, { style: "percent", maximumFractionDigits: 1 });
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "UTC" });
  return {
    t,
    label: (key) => t(key === "submitted" ? "submitted" : `hr:workspace.metric.${key}`),
    value: (value) => typeof value === "object" && value !== null
      ? (value.percent == null ? "—" : percent.format(value.percent / 100))
      : value == null ? "—" : number.format(value),
    date: (day) => day ? date.format(new Date(`${day}T00:00:00Z`)) : "—",
    phase: (phase) => t(`hr:registration.phases.${phase}`),
  };
}

function Failure({ retry }) {
  const { t } = useTranslation("analytics");
  return <Card role="alert">{t("hr:workspace.loadError")} <Button onClick={retry}>{t("hr:dashboard.retry")}</Button></Card>;
}

function ViewTitle({ type, subtitle, children }) {
  const { t } = useTranslation("analytics");
  return <div className={styles.heading}>
    <div><h1 className={styles.title}>{t(type)}</h1>{subtitle && <p>{t(subtitle)}</p>}</div>
    {children}
  </div>;
}

function Metrics({ keys, data, hints = {} }) {
  const { label, value } = useLabels();
  return <div className={styles.kpis}>{keys.map((key) => <Card key={key} className={styles.kpi}>
    <span>{label(key)}</span><strong>{value(data[key])}</strong>{hints[key] && <small>{hints[key]}</small>}
  </Card>)}</div>;
}

function Panel({ title, subtitle, children }) {
  const { t } = useTranslation("analytics");
  return <Card className={styles.panel}><div><h2>{t(title)}</h2>{subtitle && <p>{t(subtitle)}</p>}</div>{children}</Card>;
}

function MetricRows({ items }) {
  const { value } = useLabels();
  return <dl className={styles.metricRows}>{items.map(([name, amount]) => (
    <div key={name}><dt>{name}</dt><dd>{value(amount)}</dd></div>
  ))}</dl>;
}

function Bar({ percent, muted = false }) {
  return <div className={styles.bar} data-tone={muted ? "muted" : undefined} aria-hidden="true">
    <span style={{ inlineSize: `${Math.min(100, Math.max(0, percent || 0))}%` }} />
  </div>;
}

function Donut({ items }) {
  const { t, value } = useLabels();
  const total = items.reduce((sum, [, count]) => sum + count, 0);
  let offset = 0;
  const gradient = items.map(([, count], i) => {
    const from = offset;
    offset += total ? count * 100 / total : 0;
    return `${palette[i % palette.length]} ${from}% ${offset}%`;
  }).join(", ");
  return <div className={styles.donutLayout}>
    <div className={styles.donut} style={{ background: total ? `conic-gradient(${gradient})` : "var(--ink-100)" }}>
      <div><strong>{value(total)}</strong><small>{t("totalRecords")}</small></div>
    </div>
    <dl className={styles.metricRows}>{items.map(([name, count], i) => <div key={name}>
      <dt><span className={styles.dot} style={{ "--stage-fill": palette[i % palette.length] }} />{name}</dt>
      <dd>{value(count)}</dd>
    </div>)}</dl>
  </div>;
}

const rawCount = (stats, key) => Number(stats[key] ?? 0);
const programHref = (id, section = "overview") => `?tab=program&training_program_id=${id}&section=${section}`;

function Decisions({ stats, label, t }) {
  const accepted = rawCount(stats, "accepted");
  const rejected = rawCount(stats, "rejected");
  return <Donut items={[[label("accepted"), accepted], [label("rejected"), rejected],
    [t("otherStatuses"), Math.max(0, rawCount(stats, "applicants") - accepted - rejected)]]} />;
}

function EnrollmentOutcomes({ stats, t, label }) {
  const items = ["completed_trainees", "active", "dismissed"].map((key) => [label(key), rawCount(stats, key)]);
  if (stats.inactive) items.push([t("inactive"), stats.inactive]);
  return <Donut items={items} />;
}

function GeneralOverview() {
  const { t, value, label, date, phase } = useLabels();
  const [params, setParams] = useSearchParams();
  const year = params.get("year") || "";
  const lifecycle = params.get("phase") || "";
  const { data, error, retry } = useAnalyticsReport("dashboard/hr/overview", {
    year: year || undefined, phase: lifecycle || undefined, page: params.get("page") || 1,
    timeline_page: params.get("timeline_page") || 1,
  });
  function change(updates) {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(updates)) {
      if (value) next.set(key, value);
      else next.delete(key);
    }
    setParams(next);
  }
  const range = data?.timeline ?? data?.programs;
  const stats = data?.statistics ?? {};
  const max = Math.max(1, ...(range?.data ?? []).flatMap((row) => [row.enrollments, row.applicants]));
  return <div className={styles.stack}>
    <ViewTitle type="hr:workspace.general" subtitle="portfolioSubtitle"><Badge>{t("hrAnalytics")}</Badge></ViewTitle>
    <div className={styles.controls}>
      <Select aria-label={t("trainingYear")} value={year} onChange={(e) => change({ year: e.target.value, page: null, timeline_page: null })}>
        <option value="">{t("allYears")}</option>
        {Array.from(new Set([...(data?.years ?? []), year].filter(Boolean))).map((item) => <option key={item}>{item}</option>)}
      </Select>
      <Select aria-label={t("common:label.status")} value={lifecycle} onChange={(e) => change({ phase: e.target.value, page: null, timeline_page: null })}>
        <option value="">{t("hr:workspace.allPhases")}</option>
        {phases.map((item) => <option key={item} value={item}>{phase(item)}</option>)}
      </Select>
      <span className={styles.hint}>{t("trainingYearHint")}</span>
    </div>
    {error ? <Failure retry={retry} /> : !data ? <Loading /> : <>
      <Metrics keys={portfolioLabels} data={stats} hints={{
        programs: t("inProgressHint", { count: stats.in_progress }),
        applicants: t("applicationRecords"), enrolled: t("activeHint", { count: stats.active }),
        completion: t("completedCohorts"),
      }} />
      <PortfolioTimeline programs={range.data} today={data.today} programLink={programHref} />
      <Pagination currentPage={range.current_page} totalPages={range.last_page} onPageChange={(page) => change({ timeline_page: page })} />
      <div className={styles.split}>
        <Panel title="comparison" subtitle="comparisonSubtitle">
          {!range.data.length && <p>{t("hr:workspace.noRecords")}</p>}
          {range.data.map((row) => <div key={row.id} className={styles.series}>
            <div className={styles.heading}><Link className={styles.link} to={programHref(row.id)}>{row.name}</Link>
              <strong>{value(row.applicants)} / {value(row.enrollments)}</strong></div>
            <Bar muted percent={row.applicants / max * 100} /><Bar percent={row.enrollments / max * 100} />
          </div>)}
          <ul className={styles.legend}>
            <li><span className={styles.dot} style={{ "--stage-fill": "#8094b0" }} />{label("applicants")}</li>
            <li><span className={styles.dot} data-tone="training" />{label("enrolled")}</li>
          </ul>
        </Panel>
        <Panel title="portfolioOutcomes" subtitle="portfolioOutcomeSubtitle">
          <EnrollmentOutcomes stats={stats} label={label} t={t} />
        </Panel>
      </div>
      <Panel title="register" subtitle="registerSubtitle">
        <Table rows={data.programs.data} emptyText={t("hr:workspace.noPrograms")} columns={[
          { key: "name", header: t("hr:workspace.program"), render: (row) => <Link className={styles.link} to={programHref(row.id)}>{row.name}</Link> },
          { key: "phase", header: t("common:label.status"), render: (row) => <Badge>{phase(row.phase)}</Badge> },
          { key: "start_date", header: t("startDate"), render: (row) => date(row.start_date) },
          { key: "end_date", header: t("endDate"), render: (row) => date(row.end_date) },
          { key: "applicants", header: label("applicants"), render: (row) => value(row.applicants) },
          { key: "enrollments", header: label("enrolled"), render: (row) => value(row.enrollments) },
          { key: "action", header: t("hr:workspace.details"), render: (row) => <Link className={styles.link} to={programHref(row.id)}>{t("hr:workspace.open")}</Link> },
        ]} />
        <Pagination currentPage={data.programs.current_page} totalPages={data.programs.last_page} onPageChange={(page) => change({ page })} />
      </Panel>
    </>}
  </div>;
}

function DepartmentTable({ rows, supervisor = false, onSelect }) {
  const { t, label, value } = useLabels();
  return <Table rows={rows} emptyText={t("hr:workspace.noRecords")} columns={[
    { key: "name", header: t(supervisor ? "supervisor" : "department"), render: (row) => (
      onSelect && row.id != null ? <button type="button" className={styles.linkButton} onClick={() => onSelect(row.id)}>{row.name}</button> : (row.name || t("unattributed"))
    ) },
    ...["enrolled", "active", "completed", "dismissed", ...(!supervisor ? ["completion"] : [])].map((key) => ({
      key, header: label(key), render: (row) => value(row[key]),
    })),
  ]} />;
}

function DepartmentBreakdown({ departments, selected, onSelect, program, executive = false }) {
  const { t } = useLabels();
  const department = departments.find(({ id }) => String(id) === selected);
  const url = department && (executive ? `dashboard/executive/departments/${department.id}`
    : `dashboard/hr/programs/${program}/departments/${department.id}`);
  const { data, error, retry } = useAnalyticsReport(url, executive ? { program_id: program || undefined } : {});
  if (!department) return <DepartmentTable rows={departments} onSelect={onSelect} />;
  return <>
    <div className={styles.heading}><strong>{department.name}</strong>
      <Button variant="secondary" size="sm" onClick={() => onSelect(null)}>{t("allDepartments")}</Button></div>
    {error ? <Failure retry={retry} /> : data ? <DepartmentTable rows={data} supervisor /> : <Loading />}
  </>;
}

function OverviewSection({ data }) {
  const { t, label, value } = useLabels();
  const { statistics: stats, timeline } = data;
  const days = (day) => Date.parse(`${day}T00:00:00Z`) / 86_400_000;
  const duration = Math.max(0, days(timeline.end_date) - days(timeline.start_date) + 1);
  const elapsed = timeline.phase === "completed" ? duration : Math.max(0, Math.min(duration, days(data.today) - days(timeline.start_date)));
  const percent = duration ? 100 * elapsed / duration : null;
  return <>
    <Panel title="trainingProgress" subtitle="trainingProgressSubtitle">
      <strong>{value({ percent })}</strong><Bar percent={percent} />
      <div className={styles.heading}><span>{t("totalDays", { count: duration })}</span>
        <span>{t("elapsedDays", { count: elapsed })}</span><span>{t("remainingDays", { count: duration - elapsed })}</span></div>
    </Panel>
    <Metrics keys={profileLabels} data={stats} />
    <PortfolioTimeline programs={[timeline]} today={data.today} detail programLink={programHref} />
    <div className={styles.split}>
      <Panel title="recruitmentOutcomes" subtitle="decisionsSubtitle"><Decisions stats={stats} t={t} label={label} /></Panel>
      <Panel title="operationalSummary" subtitle="programIndicators">
        <MetricRows items={["conducted", "evaluated", "absence_days", "tasks", "survey_participation", "issued"].map((key) => [label(key), stats[key]])} />
      </Panel>
    </div>
  </>;
}

function RecruitmentSection({ stats }) {
  const { t, label, value } = useLabels();
  return <>
    <Metrics keys={["applicants", "accepted", "conducted", "enrolled"]} data={stats} />
    <div className={styles.split}>
      <Panel title="decisions" subtitle="decisionsSubtitle"><Decisions stats={stats} t={t} label={label} /></Panel>
      <Panel title="recruitmentIndicators" subtitle="recruitmentIndicatorsSubtitle">
        {["applicants", "conducted", "accepted", "enrolled"].map((key) => <div className={styles.series} key={key}>
          <div className={styles.heading}><span>{label(key)}</span><strong>{value(stats[key])}</strong></div>
          <Bar percent={stats.applicants ? 100 * stats[key] / Math.max(stats.applicants, stats.conducted) : 0} />
        </div>)}
      </Panel>
    </div>
    <Panel title="admissions" subtitle="programIndicators"><MetricRows items={[
      [label("scheduled"), stats.scheduled], [t("acceptedWithoutEnrollment"), stats.accepted_without_enrollment], [label("rejected"), stats.rejected],
    ]} /></Panel>
  </>;
}

function TrainingSection({ data, onDepartment }) {
  const { t, label } = useLabels();
  const stats = data.statistics;
  const statuses = ["completed", "in progress", "pending", "for review", "need fix", "overdue", "cancelled", "draft"];
  return <>
    <Metrics keys={["active", "evaluated", "absence_days", "approved_leave"]} data={stats} />
    <div className={styles.split}>
      <Panel title="taskDelivery" subtitle="taskDeliverySubtitle">
        <Donut items={statuses.map((key) => [t(`taskStatus.${key}`), Number(stats.task_status?.[key] ?? 0)])} />
      </Panel>
      <Panel title="evaluationAttendance" subtitle="programIndicators">
        <MetricRows items={[
          [label("evaluated"), stats.evaluated], [t("evaluationCoverage"), stats.evaluation_coverage],
          [label("absence_days"), stats.absence_days], [label("approved_leave"), stats.approved_leave],
          [t("taskCompletion"), stats.task_completion],
        ]} />
      </Panel>
    </div>
    <Panel title="departmentProgress" subtitle="departmentProgressSubtitle"><DepartmentTable rows={data.departments} onSelect={onDepartment} /></Panel>
  </>;
}

function FeedbackSection({ data }) {
  const { t, label } = useLabels();
  const stats = data.statistics;
  const counts = data.certificates;
  const issued = rawCount(counts, "issued");
  const remaining = ["ready", "queued", "generating", "failed"].reduce((sum, key) => sum + rawCount(counts, key), 0);
  const participation = stats.survey_participation;
  return <>
    <Metrics keys={["surveys", "submitted", "survey_participation", "announcements"]} data={{ ...stats, submitted: participation?.numerator }} />
    <div className={styles.split}>
      <Panel title="hr:workspace.metric.survey_participation" subtitle="eligibleRecipients">
        <Donut items={[[t("submitted"), participation?.numerator ?? 0],
          [t("notSubmitted"), (participation?.denominator ?? 0) - (participation?.numerator ?? 0)]]} />
      </Panel>
      <Panel title="certificates:title" subtitle="certificateSubtitle">
        <MetricRows items={[[label("completed_trainees"), stats.completed_trainees], [label("issued"), issued],
          [t("remainingToIssue"), remaining]]} />
        <Bar percent={remaining + issued ? issued * 100 / (remaining + issued) : 0} />
      </Panel>
    </div>
  </>;
}

function ProgramOverview({ selectedProgram, executiveOnly = false, executiveAccess = false }) {
  const context = useProgramWorkspace();
  const program = selectedProgram ?? context?.id;
  const { t, phase, date } = useLabels();
  const [params, setParams] = useSearchParams();
  const requestedSection = params.get("section");
  const section = sections.includes(requestedSection) ? requestedSection : "overview";
  const path = executiveOnly ? "dashboard/executive" : "dashboard/hr";
  const { data, error, retry } = useAnalyticsReport(program && `${path}/programs/${program}`);
  function change(nextSection, department = null) {
    if (section === nextSection && !department && !params.has("department")) return false;
    const next = new URLSearchParams(params);
    next.set("section", nextSection);
    if (department) next.set("department", department);
    else next.delete("department");
    setParams(next);
    return true;
  }
  function openDepartment(id) {
    if (id && (executiveOnly || executiveAccess)) {
      setParams({ tab: "executive", program_id: program, department: id });
    } else change("departments", id);
  }
  if (!program) return <Card>{t("hr:workspace.chooseHint")}</Card>;
  if (error) return <Failure retry={retry} />;
  if (!data) return <Loading />;
  const cohort = data.program;
  const historical = cohort.lifecycle_phase === "completed" || cohort.administratively_archived_at;
  const scope = `training_program_id=${program}`;
  const records = params.get("records");
  return <div className={styles.stack}>
    {executiveOnly && <Card className={styles.panel}>
      <div className={styles.heading}><h2>{cohort.name}</h2><Badge>{phase(cohort.lifecycle_phase)}</Badge></div>
      <p>{t("hr:workspace.registrationDates")} · {date(cohort.application_start_date)} – {date(cohort.application_end_date)}</p>
      <p>{t("hr:workspace.trainingDates")} · {date(cohort.start_date)} – {date(cohort.end_date)}</p>
    </Card>}
    {historical && <Card className={styles.panel}><p>{t("historicalNotice")}</p>
      {!executiveOnly && <div className={styles.controls}>
        <button type="button" className={styles.linkButton} onClick={() => setParams((current) => {
          const next = new URLSearchParams(current);
          if (records) next.delete("records");
          else next.set("records", "applicants");
          return next;
        })}>{t("hr:workspace.archive")}</button>
        <Link className={styles.link} to={`/hr/reports?${scope}`}>{t("hr:nav.reports")}</Link>
        {cohort.lifecycle_phase === "completed" && <Link className={styles.link} to={`/hr/certificates?tab=issuance&program=${program}&${scope}`}>{t("hr:workspace.issueCertificates")}</Link>}
        <Link className={styles.link} to={`/hr/certificates?tab=archive&archiveProgram=${program}&${scope}`}>{t("certificates:archive.open")}</Link>
      </div>}
    </Card>}
    {!historical && <p className={styles.hint}>{t(`hr:workspace.phaseInfo.${cohort.lifecycle_phase}`)}</p>}
    <HrTabBar label={t("hr:workspace.programOverview")} prefix="analytics-program" panelId="analytics-program-panel"
      selected={section} select={change} tabs={sections.map((id) => ({ id, text: t(`sections.${id}`) }))} />
    <div id="analytics-program-panel" className={styles.stack} role="tabpanel" aria-labelledby={`analytics-program-tab-${section}`}>
      {section === "overview" && <OverviewSection data={data} />}
      {section === "recruitment" && <RecruitmentSection stats={data.statistics} />}
      {section === "training" && <TrainingSection data={data} onDepartment={openDepartment} />}
      {section === "departments" && <Panel title="departmentPerformance" subtitle="departmentSubtitle">
        <DepartmentBreakdown departments={data.departments} program={program} executive={executiveOnly}
          selected={params.get("department")} onSelect={openDepartment} />
      </Panel>}
      {section === "feedback" && <FeedbackSection data={data} />}
    </div>
    {historical && !executiveOnly && records && <ProgramHistory program={cohort} initial={records} />}
  </div>;
}

function ExecutiveOverview() {
  const { t, label, value } = useLabels();
  const [params, setParams] = useSearchParams();
  const scope = params.get("program_id") || "";
  const { data: programs, error: optionsError, retry: retryOptions } = useAnalyticsReport("dashboard/executive/options");
  const { data, error, retry } = useAnalyticsReport("dashboard/executive/overview", {
    program_id: scope || undefined, timeline_page: params.get("timeline_page") || 1,
  });
  const change = (key, value) => setParams((current) => {
    const next = new URLSearchParams(current);
    if (value) next.set(key, value);
    else next.delete(key);
    if (key === "program_id") { next.delete("department"); next.delete("timeline_page"); }
    return next;
  });
  const selectDepartment = (id) => change("department", id);
  const stats = data?.statistics ?? {};
  return <div className={styles.stack}>
    <ViewTitle type="executive" subtitle="executiveSubtitle"><Badge>{t("executiveReadOnly")}</Badge></ViewTitle>
    <div className={styles.controls}><Select aria-label={t("hr:workspace.program")} disabled={!programs} value={scope} onChange={(e) => change("program_id", e.target.value)}>
      <option value="">{t("allPrograms")}</option>
      {programs?.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
    </Select></div>
    {optionsError && <Failure retry={retryOptions} />}
    {error ? <Failure retry={retry} /> : !data ? <Loading /> : <>
      <Metrics data={stats} keys={["enrolled", "active", "completion", "survey_participation"]} hints={{ completion: t("completedCohorts") }} />
      <PortfolioTimeline programs={data.timeline.data} today={data.today} programLink={programHref} />
      <Pagination currentPage={data.timeline.current_page} totalPages={data.timeline.last_page} onPageChange={(page) => change("timeline_page", page)} />
      <div className={styles.split}>
        <Panel title="departmentDistribution" subtitle="departmentDistributionSubtitle">
          {!data.departments.length && <p>{t("hr:workspace.noRecords")}</p>}
          {data.departments.map((department) => <div className={styles.series} key={department.id ?? "unattributed"}>
            <div className={styles.heading}>
              {department.id != null ? <button type="button" className={styles.linkButton} onClick={() => selectDepartment(department.id)}>{department.name}</button> : t("unattributed")}
              <strong>{value(department.enrolled)}</strong>
            </div>
            <Bar muted percent={stats.enrolled ? department.enrolled * 100 / stats.enrolled : 0} />
          </div>)}
        </Panel>
        <Panel title="managementIndicators" subtitle="managementIndicatorsSubtitle">
          <MetricRows items={[...["evaluated", "absence_days", "approved_leave", "issued", "tasks"].map((key) => [label(key), stats[key]]),
            [t("submitted"), stats.survey_participation?.numerator]]} />
        </Panel>
      </div>
      <Panel title="departmentBreakdown" subtitle="departmentSubtitle">
        <DepartmentBreakdown executive departments={data.departments} selected={params.get("department")}
          program={scope} onSelect={selectDepartment} />
      </Panel>
    </>}
  </div>;
}

export default function DashboardPage({ executiveOnly = false }) {
  const { t } = useLabels();
  const [params] = useSearchParams();
  const access = useAnalyticsReport(executiveOnly ? null : "dashboard/executive/access");
  const allowed = Boolean(access.data?.allowed);
  const showExecutive = executiveOnly || allowed;
  const ids = executiveOnly ? ["executive", "program"] : showExecutive ? ["general", "program", "executive"] : ["general", "program"];
  const { selected, select } = useHrTabs(ids);
  const executiveProgram = params.get("training_program_id");
  const standalonePrograms = useAnalyticsReport(executiveOnly && selected === "program" ? "dashboard/executive/options" : null);
  const [, setParams] = useSearchParams();
  const titles = { general: "hr:workspace.general", program: "hr:workspace.programOverview", executive: "executive" };
  return <div className={styles.stack} data-page-scroll="">
    <HrTabBar label={t("hr:nav.dashboard")} prefix="dashboard" panelId="dashboard-panel" selected={selected} select={select}
      tabs={ids.map((id) => ({ id, text: t(titles[id]) }))} />
    <div id="dashboard-panel" role="tabpanel" aria-labelledby={`dashboard-tab-${selected}`} className={styles.stack}>
      {selected === "general" && <GeneralOverview />}
      {selected === "program" && <><ViewTitle type="hr:workspace.programOverview" />
        {executiveOnly ? <>
          {standalonePrograms.error ? <Failure retry={standalonePrograms.retry} /> : <div className={styles.controls}>
            <Select aria-label={t("hr:workspace.program")} disabled={!standalonePrograms.data} value={executiveProgram ?? ""}
              onChange={(event) => setParams({ tab: "program", training_program_id: event.target.value, section: "overview" })}>
              <option value="">{t("hr:workspace.choose")}</option>
              {standalonePrograms.data?.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
            </Select>
          </div>}
          <ProgramOverview key={executiveProgram} selectedProgram={executiveProgram} executiveOnly />
        </>
          : <ProgramWorkspace><ProgramOverview executiveAccess={allowed} /></ProgramWorkspace>}
      </>}
      {selected === "executive" && <ExecutiveOverview />}
    </div>
  </div>;
}
