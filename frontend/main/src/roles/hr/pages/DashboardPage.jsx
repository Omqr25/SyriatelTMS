import { useEffect, useRef, useState } from "react";
import { Link, Navigate, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import api from "../../../Api/axios";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import Pagination from "../../../components/ui/Pagination";
import Table from "../../../components/ui/Table";
import HrTabBar, { useHrTabs } from "../components/HrTabs";
import ProgramHistory from "../workspace/ProgramHistory";
import ProgramSelector from "../workspace/ProgramSelector";
import { formatProgramDate, programPhase } from "../workspace/programPresentation";
import PortfolioTimeline from "../analytics/PortfolioTimeline";
import PortfolioYearPicker, { MIN_PORTFOLIO_YEAR } from "../analytics/PortfolioYearPicker";
import styles from "../analytics/AnalyticsDashboard.module.css";

const phases = ["upcoming", "registration_open", "registration_closed", "in_progress", "completed"];
const views = { general: "hr:workspace.general", analytics: "administrative" };
const sections = ["overview", "recruitment", "training", "departments", "feedback"];
const portfolioLabels = ["programs", "applicants", "enrolled", "completion"];
const palette = ["#527366", "#c52c36", "#708199", "#a9b6c8", "#637b9e", "#906725", "#9e613d", "#78808e"];
const analyticsPath = "dashboard/hr/analytics";
const allDepartmentScope = "all";

function useAnalyticsReport(path, filters = {}, live = false) {
  const key = JSON.stringify([path, filters]);
  const [result, setResult] = useState(null);
  const [revision, retry] = useState(0);
  useEffect(() => {
    const [url, params] = JSON.parse(key);
    if (!url) return;
    const controller = new AbortController();
    let pending = false;
    async function load() {
      if (pending || (live && document.hidden)) return;
      pending = true;
      try {
        const { data } = await api.get(url, { params, signal: controller.signal });
        if (!controller.signal.aborted) setResult({ key, data: data.data });
      } catch {
        if (!controller.signal.aborted) setResult({ key, error: true });
      } finally {
        pending = false;
      }
    }
    load();
    if (!live) return () => controller.abort();
    const interval = window.setInterval(load, 60_000);
    window.addEventListener("focus", load);
    document.addEventListener("visibilitychange", load);
    return () => {
      controller.abort();
      window.clearInterval(interval);
      window.removeEventListener("focus", load);
      document.removeEventListener("visibilitychange", load);
    };
  }, [key, revision, live]);
  return { ...(result?.key === key ? result : {}), retry: () => { setResult(null); retry((value) => value + 1); } };
}

function useLabels() {
  const { t, i18n } = useTranslation("analytics");
  const number = new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 2 });
  const percent = new Intl.NumberFormat(i18n.language, { style: "percent", maximumFractionDigits: 1 });
  return {
    t,
    label: (key) => t(key === "submitted" ? "submitted" : `hr:workspace.metric.${key}`),
    value: (value) => typeof value === "object" && value !== null
      ? (value.percent == null ? "—" : percent.format(value.percent / 100))
      : value == null ? "—" : number.format(value),
    phase: (phase) => t(`hr:registration.phases.${phase}`),
  };
}

function Failure({ retry, message = "hr:workspace.loadError" }) {
  const { t } = useTranslation("analytics");
  return <Card role="alert">{t(message)} <Button onClick={retry}>{t("hr:dashboard.retry")}</Button></Card>;
}

function Metrics({ keys, data, hints = {} }) {
  const { label, value } = useLabels();
  return <div className={styles.kpis}>{keys.map((key) => <Card key={key} className={styles.kpi}>
    <span>{label(key)}</span><strong>{value(data[key])}</strong>{hints[key] && <small>{hints[key]}</small>}
  </Card>)}</div>;
}

function Panel({ title, subtitle, action, children }) {
  const { t } = useTranslation("analytics");
  return <Card className={styles.panel}>
    <div className={action ? styles.heading : undefined}><h2>{t(title)}</h2>{subtitle && <p>{t(subtitle)}</p>}{action}</div>
    {children}
  </Card>;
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

function Donut({ items, totalLabel }) {
  const { value } = useLabels();
  const total = items.reduce((sum, [, count]) => sum + count, 0);
  let offset = 0;
  const gradient = items.map(([, count], i) => {
    const from = offset;
    offset += total ? count * 100 / total : 0;
    return `${palette[i % palette.length]} ${from}% ${offset}%`;
  }).join(", ");
  return <div className={styles.donutLayout}>
    <div className={styles.donut} style={{ background: total ? `conic-gradient(${gradient})` : "var(--ink-100)" }}>
      <div><strong>{value(total)}</strong>{totalLabel && <small className={styles.donutLabel}>{totalLabel}</small>}</div>
    </div>
    <dl className={styles.metricRows}>{items.map(([name, count], i) => <div key={name}>
      <dt><span className={styles.dot} style={{ "--stage-fill": palette[i % palette.length] }} />{name}</dt>
      <dd>{value(count)}</dd>
    </div>)}</dl>
  </div>;
}

const rawCount = (stats, key) => Number(stats[key] ?? 0);
const programHref = (id, section = "overview") => `?tab=analytics&training_program_id=${id}&section=${section}`;

function Decisions({ stats, label, t }) {
  const accepted = rawCount(stats, "accepted");
  const rejected = rawCount(stats, "rejected");
  return <Donut totalLabel={label("applicants")} items={[[label("accepted"), accepted], [t("rejectedApplications"), rejected],
    [t("otherStatuses"), Math.max(0, rawCount(stats, "applicants") - accepted - rejected)]]} />;
}

function EnrollmentOutcomes({ stats, t, label }) {
  const items = ["completed_trainees", "active", "dismissed"].map((key) => [label(key), rawCount(stats, key)]);
  if (stats.inactive) items.push([t("inactive"), stats.inactive]);
  return <Donut items={items} />;
}

function GeneralOverview() {
  const { t, value, label, phase } = useLabels();
  const [params, setParams] = useSearchParams();
  const year = params.get("year") || "";
  const lifecycle = params.get("phase") || "";
  const { data, error, retry } = useAnalyticsReport("dashboard/hr/overview", {
    year: year || undefined, phase: lifecycle || undefined,
    timeline_page: params.get("timeline_page") || 1,
    register_page: params.get("register_page") || 1,
  });
  function change(updates) {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(updates)) {
      if (value) next.set(key, value);
      else next.delete(key);
    }
    setParams(next);
  }
  function setFilter(updates) {
    change({ ...updates, page: null, timeline_page: null, register_page: null });
  }
  const range = data?.timeline ?? data?.programs;
  const register = data?.training_register;
  const stats = data?.statistics ?? {};
  const max = Math.max(1, ...(range?.data ?? []).flatMap((row) => [row.enrollments, row.applicants]));
  return <div className={styles.stack}>
    <h1 className={styles.title}>{t("hr:workspace.general")}</h1>
    <div className={styles.controls}>
      <PortfolioYearPicker years={data?.years} value={year}
        onChange={(nextYear) => setFilter({ year: nextYear })} />
      <Select aria-label={t("common:label.status")} value={lifecycle} onChange={(e) => setFilter({ phase: e.target.value })}>
        <option value="">{t("hr:workspace.allPhases")}</option>
        {phases.map((item) => <option key={item} value={item}>{phase(item)}</option>)}
      </Select>
    </div>
    {error ? <Failure retry={retry} /> : !data ? <Loading /> : <>
      <Metrics keys={portfolioLabels} data={stats} hints={{
        programs: t("inProgressHint", { count: stats.in_progress }),
        applicants: t("applicationRecords"), enrolled: t("activeHint", { count: stats.active }),
        completion: t("completedCohorts"),
      }} />
      <div className={styles.stack} role="group" aria-label={t("timeline.portfolio")}>
        <PortfolioTimeline programs={register.programs.data} scopeYear={register.year} today={data.today} programLink={programHref} linkNames />
        <Pagination currentPage={register.programs.current_page} totalPages={register.programs.last_page}
          onPageChange={(page) => change({ register_page: page })} />
      </div>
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
          <Pagination currentPage={range.current_page} totalPages={range.last_page} onPageChange={(page) => change({ timeline_page: page })} />
        </Panel>
        <Panel title="portfolioOutcomes" subtitle="portfolioOutcomeSubtitle">
          <EnrollmentOutcomes stats={stats} label={label} t={t} />
        </Panel>
      </div>
    </>}
  </div>;
}

function DepartmentTable({ rows, supervisor = false, onSelect }) {
  const { t, label, value } = useLabels();
  return <Table rows={rows} emptyText={t("hr:workspace.noRecords")}
    scrollLabel={t(supervisor ? "supervisorDistribution" : "sections.departments")} columns={[
    { key: "name", header: t(supervisor ? "supervisor" : "department"), headerClassName: styles.allocationName, render: (row) => {
      const name = row.name ?? t("unattributed");
      return onSelect && row.id != null
        ? <button type="button" className={styles.linkButton} aria-haspopup="dialog"
            onClick={() => onSelect(row.id)}><bdi>{name}</bdi></button>
        : <bdi>{name}</bdi>;
    } },
    ...["enrolled", "active", "completed", "inactive", "dismissed", "completion"].map((key) => ({
      key, align: "center",
      header: key === "inactive" ? t("inactive") : key === "completion" ? t("completedCohortRate") : label(key),
      render: (row) => value(row[key]),
    })),
  ]} />;
}

function TraineeDistribution({ departments, selected, onSelect, program }) {
  const { t } = useLabels();
  const department = departments.find(({ id }) => id != null && String(id) === selected);
  const open = Boolean(department) || selected === allDepartmentScope;
  const { data, error, retry } = useAnalyticsReport(open ? `${analyticsPath}/supervisors` : null, {
    program_id: program || undefined, department: department?.id,
  }, true);
  return <>
    <Panel title="sections.departments" action={<Button variant="secondary" size="sm" aria-haspopup="dialog"
      onClick={() => onSelect(allDepartmentScope)}>{t("supervisorDistribution")}</Button>}>
      <DepartmentTable rows={departments} onSelect={onSelect} />
    </Panel>
    {open && <Modal title={t("supervisorDistribution")} dialogClassName={styles.supervisorDialog}
      onClose={() => onSelect(null)}>
      <div className={styles.stack}>
        <div className={styles.heading}>
          <strong><bdi>{department ? (department.name ?? t("unattributed")) : t("allDepartments")}</bdi></strong>
          {department && <Button variant="secondary" size="sm"
            onClick={() => onSelect(allDepartmentScope)}>{t("allDepartments")}</Button>}
        </div>
        {error ? <Failure retry={retry} message="loadError" /> : data ? <DepartmentTable rows={data} supervisor /> : <Loading />}
      </div>
    </Modal>}
  </>;
}

function ScheduleProgress({ timeline, today }) {
  const { t, value } = useLabels();
  const days = (day) => Date.parse(`${day}T00:00:00Z`) / 86_400_000;
  const duration = days(timeline.end_date) - days(timeline.start_date) + 1;
  const elapsed = timeline.phase === "completed" ? duration : Math.max(0, Math.min(duration, days(today) - days(timeline.start_date)));
  const percent = 100 * elapsed / duration;
  if (!Number.isFinite(percent) || duration <= 0) return null;
  return <Panel title="trainingProgress">
    <strong>{value({ percent })}</strong><Bar percent={percent} />
    <div className={styles.heading}><span>{t("totalDays", { count: duration })}</span>
      <span>{t("elapsedDays", { count: elapsed })}</span><span>{t("remainingDays", { count: duration - elapsed })}</span></div>
  </Panel>;
}

function ProgramStatus({ data, onPageChange }) {
  const { phase } = useLabels();
  const { program, timeline, today } = data;
  return <>
    {!program && <Panel title="sections.overview">
      <Donut items={phases.map((key) => [phase(key), rawCount(data.program_status, key)])} />
    </Panel>}
    {program && !program.is_draft && timeline.data[0] && <ScheduleProgress timeline={timeline.data[0]} today={today} />}
    <PortfolioTimeline programs={timeline.data} today={today} detail={Boolean(program)} programLink={programHref} title="programTimeline" />
    {!program && <Pagination currentPage={timeline.current_page} totalPages={timeline.last_page} onPageChange={onPageChange} />}
  </>;
}

function RecruitmentSection({ stats }) {
  const { t, label } = useLabels();
  return <>
    <Metrics keys={["applicants", "accepted", "conducted", "enrolled"]} data={stats} />
    <div className={styles.split}>
      <Panel title="decisions"><Decisions stats={stats} t={t} label={label} /></Panel>
      <Panel title="admissions"><MetricRows items={[
        [label("assigned"), stats.assigned], [label("qualified"), stats.qualified],
        [label("scheduled"), stats.scheduled],
      ]} /></Panel>
    </div>
  </>;
}

function TrainingSection({ stats }) {
  const { t, label } = useLabels();
  const statuses = ["completed", "in progress", "pending", "for review", "need fix", "overdue", "cancelled", "draft"];
  return <>
    <Metrics keys={["active", "completed_trainees", "completion", "tasks"]} data={stats} hints={{ completion: t("completedCohorts") }} />
    <div className={styles.split}>
      <Panel title="taskDelivery">
        <Donut items={statuses.map((key) => [t(`taskStatus.${key}`), rawCount(stats.task_status ?? {}, key)])} />
        <MetricRows items={[[t("taskCompletion"), stats.task_completion]]} />
      </Panel>
      <Panel title="evaluationAttendance">
        <MetricRows items={[
          [t("scoredEvaluations"), stats.evaluated], [label("average_evaluation"), stats.average_evaluation],
          [t("evaluationCoverage"), stats.evaluation_coverage], [label("absence_days"), stats.absence_days],
          [label("approved_leave"), stats.approved_leave],
        ]} />
      </Panel>
    </div>
  </>;
}

function FeedbackSection({ stats, certificates }) {
  const { t, label } = useLabels();
  const participation = stats.survey_participation;
  const issued = certificates ? rawCount(certificates, "issued") : stats.issued;
  const remaining = certificates
    ? ["ready", "queued", "generating", "failed"].reduce((sum, key) => sum + rawCount(certificates, key), 0)
    : null;
  return <>
    <Metrics keys={["surveys", "survey_participation", "announcements"]} data={stats} />
    <div className={styles.split}>
      <Panel title="surveyResponses">
        <Donut totalLabel={t("eligibleSurveyRecipients")} items={[[t("submitted"), participation.numerator],
          [t("notSubmitted"), participation.denominator - participation.numerator]]} />
      </Panel>
      <Panel title="certificateIssuance">
        <MetricRows items={[[label("issued"), issued], ...(remaining == null ? [] : [[t("remainingToIssue"), remaining]])]} />
        {remaining != null && issued + remaining > 0 && <Bar percent={issued * 100 / (issued + remaining)} />}
      </Panel>
    </div>
  </>;
}

function HistoricalActions({ program, records, onOpen }) {
  const { t } = useLabels();
  const scope = `training_program_id=${program.id}`;
  return <Card className={styles.panel}>
    <div className={styles.controls}>
      <Badge>{t("hr:workspace.readOnly")}</Badge>
      <button type="button" className={styles.linkButton} aria-expanded={Boolean(records)}
        aria-controls={records ? "analytics-historical-records" : undefined} onClick={onOpen}>{t("hr:workspace.archive")}</button>
      <Link className={styles.link} to={`/hr/reports?${scope}`}>{t("hr:nav.reports")}</Link>
      {program.lifecycle_phase === "completed" && <Link className={styles.link}
        to={`/hr/certificates?tab=issuance&program=${program.id}&${scope}`}>{t("hr:workspace.issueCertificates")}</Link>}
      <Link className={styles.link} to={`/hr/certificates?tab=archive&archiveProgram=${program.id}&${scope}`}>{t("certificates:archive.open")}</Link>
    </div>
  </Card>;
}

function revealHistory(section) {
  section.focus({ preventScroll: true });
  section.scrollIntoView?.({ block: "start" });
}

function AdministrativeAnalytics() {
  const { i18n } = useTranslation("analytics");
  const { t, phase } = useLabels();
  const historyRef = useRef(null);
  const [params, setParams] = useSearchParams();
  const scope = params.get("training_program_id") || "";
  const requestedSection = params.get("section");
  const section = sections.includes(requestedSection) ? requestedSection : "overview";
  const timelinePage = scope ? 1 : params.get("timeline_page") || 1;
  const { data: options, error: optionsError, retry: retryOptions } = useAnalyticsReport(`${analyticsPath}/options`, {}, true);
  const selected = options?.find(({ id }) => String(id) === scope);
  const unavailable = Boolean(options && scope && !selected);
  const { data, error, retry } = useAnalyticsReport(unavailable ? null : analyticsPath, {
    program_id: scope || undefined, timeline_page: timelinePage,
  }, true);
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "Asia/Damascus" });

  function change(updates, navigationOptions) {
    setParams((current) => {
      const next = new URLSearchParams(current);
      for (const [key, value] of Object.entries(updates)) {
        if (value) next.set(key, value);
        else next.delete(key);
      }
      return next;
    }, navigationOptions);
  }

  const program = data?.program;
  const currentProgram = program ?? selected;
  const lifecycle = currentProgram && programPhase(currentProgram);
  const historical = program && (program.lifecycle_phase === "completed" || program.administratively_archived_at);
  const records = params.get("records");
  const historyOpen = Boolean(historical && records);

  useEffect(() => {
    if (historyOpen && historyRef.current) revealHistory(historyRef.current);
  }, [historyOpen, program?.id]);

  return <div className={styles.stack}>
    <div className={styles.programContext} data-scoped={currentProgram ? "" : undefined}>
      <div className={styles.stack} aria-live="polite">
        <div className={styles.programIdentity}>
          <h1 className={styles.title}>{currentProgram ? <bdi>{currentProgram.name}</bdi> : t("administrative")}</h1>
          {currentProgram?.is_draft ? <Badge>{t("hr:workspace.selector.draft")}</Badge> : lifecycle && <Badge>{phase(lifecycle)}</Badge>}
          {currentProgram?.administratively_archived_at && <Badge>{t("hr:workspace.selector.archived")}</Badge>}
        </div>
        {currentProgram && <p className={styles.programDates}>
          {t("hr:workspace.trainingDates")}{" "}
          <bdi dir="ltr"><bdi>{formatProgramDate(date, currentProgram.start_date)}</bdi> – <bdi>{formatProgramDate(date, currentProgram.end_date)}</bdi></bdi>
        </p>}
      </div>
      {optionsError ? <Failure retry={retryOptions} message="loadProgramsError" /> : options && <ProgramSelector
        programs={options} selected={selected} date={date} emptyLabel={t("allPrograms")} wrapName showSelectedStatus={false}
        onSelect={(id) => change({ training_program_id: id, department: null, timeline_page: null, records: null })} />}
    </div>
    {historical && <HistoricalActions program={program} records={records} onOpen={() => {
      if (historyRef.current) revealHistory(historyRef.current);
      else change({ records: "applicants" });
    }} />}
    <div className={styles.sectionNav}>
      <HrTabBar label={t("analyticsSections")} prefix="analytics" panelId="analytics-panel" selected={section}
        select={(id) => {
          if (section === id) return false;
          change({ section: id });
          return true;
        }} tabs={sections.map((id) => ({ id, text: t(`sections.${id}`) }))} />
    </div>
    <div id="analytics-panel" className={styles.stack} role="tabpanel" aria-labelledby={`analytics-tab-${section}`}>
      {unavailable ? <Card role="alert">{t("hr:workspace.unavailable")}</Card> : error
        ? <Failure retry={retry} message="loadError" /> : !data ? <Loading /> : <>
          {section === "overview" && <ProgramStatus data={data} onPageChange={(page) => change({ timeline_page: page })} />}
          {section === "recruitment" && <RecruitmentSection stats={data.statistics} />}
          {section === "training" && <TrainingSection stats={data.statistics} />}
          {section === "departments" && <TraineeDistribution departments={data.departments} selected={params.get("department")}
            program={scope} onSelect={(id) => change({ department: id }, { replace: true })} />}
          {section === "feedback" && <FeedbackSection stats={data.statistics} certificates={data.certificates} />}
        </>}
    </div>
    {historyOpen && <div id="analytics-historical-records" role="region" aria-label={t("hr:workspace.archive")}
      className={styles.historicalRecords} tabIndex={-1} ref={historyRef}>
      <ProgramHistory key={program.id} program={program} initial={records} />
    </div>}
  </div>;
}

function DashboardViews() {
  const { t } = useTranslation("analytics");
  const ids = Object.keys(views);
  const { selected, select } = useHrTabs(ids);
  return <div className={styles.stack} data-page-scroll="">
    <HrTabBar label={t("hr:nav.dashboard")} prefix="dashboard" panelId="dashboard-panel" selected={selected} select={select}
      tabs={ids.map((id) => ({ id, text: t(views[id]) }))} />
    <div id="dashboard-panel" role="tabpanel" aria-labelledby={`dashboard-tab-${selected}`} className={styles.stack}>
      {selected === "general" && <GeneralOverview />}
      {selected === "analytics" && <AdministrativeAnalytics />}
    </div>
  </div>;
}

export default function DashboardPage() {
  const [params] = useSearchParams();
  const tab = params.get("tab");
  if (tab === "program" || tab === "executive") {
    const next = new URLSearchParams(params);
    next.set("tab", "analytics");
    if (tab === "executive") {
      const program = next.get("program_id");
      if (program) next.set("training_program_id", program);
      else next.delete("training_program_id");
      if (next.has("department")) next.set("section", "departments");
    }
    next.delete("program_id");
    return <Navigate replace to={{ search: next.toString() }} />;
  }
  const year = params.get("year");
  if (tab !== "analytics" && year && Number(year) < MIN_PORTFOLIO_YEAR) {
    const next = new URLSearchParams(params);
    next.delete("year");
    next.delete("page");
    next.delete("timeline_page");
    next.delete("register_page");
    return <Navigate replace to={{ search: next.toString() }} />;
  }
  return <DashboardViews />;
}
