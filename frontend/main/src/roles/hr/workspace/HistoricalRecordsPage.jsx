import { useEffect, useState } from "react";
import { Archive, Award, ClipboardList, Eye } from "lucide-react";
import { useLocation, useParams, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import api from "../../../Api/axios";
import layout from "../../../components/layout/PageLayout.module.css";
import BackLink from "../../../components/ui/BackLink";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Input, Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import Pagination from "../../../components/ui/Pagination";
import SearchFilterBar from "../../../components/ui/SearchFilterBar";
import TabBar from "../../../components/ui/TabBar";
import Table from "../../../components/ui/Table";
import TableActionButton from "../../../components/ui/TableActionButton";
import { CertificateFileProvider } from "../../../features/certificates/CertificateFileActions";
import useDebouncedValue from "../../../hooks/useDebouncedValue";
import { ACADEMIC_YEAR_KEYS, CITY_KEYS, MAJOR_KEYS } from "../../../constants";
import { employabilityColumn, employabilityOptions } from "../components/Employability";
import AdmissionFilters, { admissionFilterGroups } from "../components/AdmissionFilters";
import { ApplicationQuestionsPreview } from "../components/ApplicationFormEditor";
import StatusBadge from "../components/StatusBadge";
import { EnglishScoreImportHistory } from "../pages/EnglishScoreImportsPage";
import HistoricalRecordDetails, { HistoryLink, RecordFields } from "./HistoricalRecordDetails";
import { formatProgramDate } from "./programPresentation";
import styles from "./HistoricalRecords.module.css";

const tabs = ["overview", "applicants", "trainees", "interviews", "attendance", "evaluations", "announcements", "surveys", "certificates"];
const statuses = {
  applicants: ["pending", "assigned", "qualified", "for interview", "interviewed", "accepted", "rejected", "active", "completed", "fired"],
  trainees: ["active", "inactive", "completed", "fired"],
  interviews: ["scheduled", "conducted", "cancelled"],
  absences: ["excused", "unexcused"],
  surveys: ["draft", "scheduled", "open", "closed", "archived"],
  certificates: ["queued", "generating", "issued", "failed"],
};
const views = {
  attendance: ["attendance", "absences", "leave"],
  certificates: ["certificates", "certificate-events"],
};
const validId = (id) => /^[1-9]\d*$/.test(id ?? "");

function useRead(url) {
  const [result, setResult] = useState(null);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (!url) return;
    const controller = new AbortController();
    api.get(url, { signal: controller.signal }).then(({ data }) => {
      if (!controller.signal.aborted) setResult({ url, data });
    }).catch((error) => {
      if (!controller.signal.aborted) setResult({ url, error: error.response?.status ?? true });
    });
    return () => controller.abort();
  }, [url, attempt]);

  return {
    ...(result?.url === url ? result : null),
    retry: () => { setResult(null); setAttempt(value => value + 1); },
  };
}

function ReadFailure({ result, record = false }) {
  const { t } = useTranslation("hr");
  const unavailable = [403, 404].includes(result.error);
  return <div className={styles.detail} role="alert">
    <p>{t(unavailable ? (record ? "historicalRecords.recordUnavailable" : "historicalRecords.unavailable") : "workspace.loadError")}</p>
    {!unavailable && <Button variant="secondary" onClick={result.retry}>{t("dashboard.retry")}</Button>}
  </div>;
}

function RecordList({ path, kind, open, statusLabel, formatDate, selectAbsenceView }) {
  const { t } = useTranslation("hr");
  const [search, setSearch] = useState("");
  const [filters, setFilters] = useState({});
  const [direction, setDirection] = useState("desc");
  const [sort, setSort] = useState("date");
  const [page, setPage] = useState(1);
  const query = useDebouncedValue(search.trim());
  const params = new URLSearchParams({ page, direction, sort, ...(query && { search: query }),
    ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value)) });
  const result = useRead(`${path}/${kind}?${params}`);
  const loading = search.trim() !== query || (!result.data && !result.error);
  const label = (name) => t(`historicalRecords.${name}`);
  const common = (name) => t(`common:label.${name}`);
  const column = (key, header, render) => ({ key, header, render: render ?? (row => row[key] ?? "—") });
  const name = column("name", common("name"));
  const email = column("email", common("email"));
  const state = column("status", common("status"), row => kind === "applicants"
    ? <StatusBadge status={row.status} /> : <Badge tone="neutral">{statusLabel(kind, row.status)}</Badge>);
  const score = column("evaluation", t("interviews.rating"));
  const date = column("date", label("date"), row => formatDate(row.date, kind === "interviews"));
  const byKind = {
    applicants: [name, email, state, column("gpa", common("gpa"), row => row.gpa == null ? "—" : `${row.gpa}%`),
      column("english_test_score", t("englishScores:score"))],
    trainees: [name, email, state, column("department", common("department")), column("supervisor", label("supervisor"))],
    interviews: [name, state, score, column("location", t("interviews.location"))],
    attendance: [name, state, column("total_absences", label("totalAbsences")), column("excused_absences", t("attendance:status.excused")),
      column("unexcused_absences", t("attendance:status.unexcused")), column("approved_leaves", label("approvedLeaves"))],
    absences: [column("trainee_name", common("name")), column("classification", label("classification"), row => statusLabel(kind, row.classification)), column("reason", common("reason"))],
    leave: [column("trainee", common("name"), row => row.trainee.name), state,
      column("end_date", label("endDate"), row => formatDate(row.end_date)), column("reason", common("reason"))],
    evaluations: [name, column("overall_rating", t("evaluation:overall"), row => row.overall_rating == null ? "—" : `${row.overall_rating} / 5`),
      column("score", t("evaluation:percentage"), row => row.score == null ? "—" : `${row.score}%`), employabilityColumn(t)],
    announcements: [name, column("publisher", label("publisher")), column("audience_count", label("audience"))],
    surveys: [name, state],
    certificates: [name, column("number", label("number")), state],
    "certificate-events": [column("trainee_id", label("traineeId")), column("certificate_id", label("certificateId")), state, column("reason", common("reason"))],
  };
  const columns = [...byKind[kind], date];
  if (kind !== "certificate-events") columns.push(column("details", t("workspace.details"), row =>
    <TableActionButton icon={Eye} label={label("viewDetails")} onClick={() => open(row.id)} />));

  const statusField = kind === "absences" ? label("classification") : common("status");
  const selects = statuses[kind] ? [["status", statusField, statuses[kind].map(value => [value, statusLabel(kind, value)])]] : [];
  if (kind === "evaluations") selects.push(["employability", t("evaluation:employability"), employabilityOptions(t)]);
  const admission = kind === "applicants" ? admissionFilterGroups(t, { gpa: 70, english: 45 }) : [];
  const filterDate = ["absences", "leave"].includes(kind);
  if (kind === "applicants") {
    selects.push(...[
      ["city", common("city"), CITY_KEYS, "city"],
      ["field_of_study", common("major"), MAJOR_KEYS, "major"],
      ["year_of_study", common("academicYear"), ACADEMIC_YEAR_KEYS, "academicYear"],
    ].map(([key, title, values, group]) => [key, title, values.map(value => [value, t(`common:${group}.${value}`)])]));
  }

  function updateFilter(key, value) {
    setFilters(current => ({ ...current, [key]: value }));
    setPage(1);
  }

  const chips = [...selects, ...admission.map(({ key, title, options }) => [key, title, options]),
    ...(filterDate ? [["date", label("date"), [[filters.date, formatDate(filters.date)]]]] : []),
  ].flatMap(([key, title, options]) => {
    const option = filters[key] && options.find(([value]) => value === filters[key]);
    return option ? [{ key, label: `${title} · ${option[1]}`, onRemove: () => updateFilter(key, "") }] : [];
  });

  if (selectAbsenceView && kind !== "attendance") chips.unshift({
    key: "view",
    label: `${t("attendance:filter.record_type")} · ${label(kind)}`,
    onRemove: () => selectAbsenceView("attendance"),
  });

  return <div className={layout.stack}>
    <SearchFilterBar search={{
      label: t("workspace.search"), value: search, onChange: value => { setSearch(value); setPage(1); },
    }} activeFilters={chips} onReset={() => { setSearch(""); setFilters({}); setDirection("desc"); setSort("date"); setPage(1);
      if (selectAbsenceView && kind !== "attendance") selectAbsenceView("attendance");
    }}>
      <div className={styles.controls}>
        {selectAbsenceView && <Field label={t("attendance:filter.record_type")}>
          <Select value={kind} onChange={(event) => selectAbsenceView(event.target.value)}>
            {views.attendance.map(value => (
              <option key={value} value={value}>{label(value === "attendance" ? "traineeAttendance" : value)}</option>
            ))}
          </Select>
        </Field>}
        <Field label={t("workspace.sort")}>
          <Select value={direction} onChange={(event) => { setDirection(event.target.value); setPage(1); }}>
            <option value="desc">{sort === "date" ? t("workspace.newest") : label("descending")}</option>
            <option value="asc">{sort === "date" ? t("workspace.oldest") : label("ascending")}</option>
          </Select>
        </Field>
        {selects.map(([key, title, options]) => <Field label={title} key={key}>
          <Select value={filters[key] ?? ""} onChange={(event) => updateFilter(key, event.target.value)}>
            <option value="">{t("common:label.all")}</option>
            {options.map(([value, name]) => <option key={value} value={value}>{name}</option>)}
          </Select>
        </Field>)}
        {filterDate && <Field label={label("date")}>
          <Input type="date" value={filters.date ?? ""} onChange={event => updateFilter("date", event.target.value)} />
        </Field>}
        {kind === "applicants" && <Field label={label("sortField")}>
          <Select value={sort} onChange={event => { setSort(event.target.value); setPage(1); }}>
            <option value="date">{label("date")}</option>
            <option value="name">{common("name")}</option>
            <option value="email">{common("email")}</option>
            <option value="gpa">{common("gpa")}</option>
            <option value="english_test_score">{t("englishScores:score")}</option>
            <option value="status">{common("status")}</option>
          </Select>
        </Field>}
      </div>
      {admission.length > 0 && <div className={styles.controls}>
        <AdmissionFilters groups={admission} filters={filters} updateFilter={updateFilter} />
      </div>}
    </SearchFilterBar>
    {loading ? <Loading /> : result.error ? <ReadFailure result={result} /> : <>
      <Table columns={columns} rows={result.data.data} page={page} pageSize={result.data.per_page ?? 20}
        sort={{ key: sort, direction }} onSort={(key, order) => { setSort(key); setDirection(order); setPage(1); }} emptyText={t("workspace.noRecords")} />
      <Pagination currentPage={result.data.current_page} totalPages={result.data.last_page} onPageChange={setPage} />
    </>}
  </div>;
}

export default function HistoricalRecordsPage() {
  const { programId } = useParams();
  const { state } = useLocation();
  const { t, i18n } = useTranslation("hr");
  const [params, setParams] = useSearchParams();
  const [showQuestions, setShowQuestions] = useState(false);
  const path = `hr/historical-records/${programId}`;
  const overview = useRead(validId(programId) ? path : null);
  const applicationForm = useRead(overview.data && showQuestions ? `${path}/application-form` : null);
  const requestedTab = params.get("tab");
  const tab = tabs.includes(requestedTab) ? requestedTab : "overview";
  const record = params.get("record");
  const kind = views[tab]?.includes(params.get("view")) ? params.get("view") : tab;
  const detailKind = tab === "attendance" ? kind : tab;
  const details = useRead(overview.data && tab !== "overview" && validId(record) ? `${path}/${detailKind}/${record}` : null);
  const label = (name) => t(`historicalRecords.${name}`);
  const locale = i18n.resolvedLanguage ?? i18n.language;
  const dateFormatter = new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeZone: "Asia/Damascus" });

  function formatDate(value, time = false) {
    if (!value) return "—";
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return formatProgramDate(dateFormatter, value);
    const date = new Date(value);
    if (Number.isNaN(date.valueOf())) return "—";
    return time
      ? new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Damascus" }).format(date)
      : dateFormatter.format(date);
  }

  function statusLabel(entity, value) {
    if (!value) return "—";
    if (entity === "surveys") return t(`hrSurvey:status.${value}`);
    if (entity === "absences" || entity === "leave") return t(`attendance:status.${value}`);
    if (entity === "trainees" || entity === "attendance") return t(`historicalRecords.status.${value}`);
    if (entity === "applicants") return t(`common:status.applicant.${value}`);
    return t(`historicalRecords.status.${value}`, { defaultValue: value });
  }

  function select(next) {
    if (next === tab && !record) return true;
    setParams({ tab: next }, { state });
    return true;
  }

  function selectRecordView(view) {
    setParams({ tab, view }, { state });
  }

  function openRecord(next, id) {
    setParams(next === tab ? { tab, ...(views[tab]?.includes(params.get("view")) && { view: kind }), record: id } : { tab: next, record: id }, { state });
  }

  function closeRecord() {
    setParams(current => {
      const next = new URLSearchParams(current);
      next.delete("record");
      return next;
    }, { replace: true, state });
  }

  const back = state?.analyticsSearch
    ? <BackLink to={{ pathname: "/hr/dashboard", search: state.analyticsSearch }} replace>{t("analytics:administrative")}</BackLink>
    : <BackLink to="/hr/training-programs" replace>{label("back")}</BackLink>;
  if (!validId(programId) || overview.error) return <div className={layout.stack}>{back}<Card>
    <ReadFailure result={overview.error ? overview : { error: 404 }} />
  </Card></div>;
  if (!overview.data) return <div className={layout.stack}>{back}<Loading /></div>;
  const { program, applicants, trainees, english_recorded, english_missing } = overview.data;
  const archived = Boolean(program.administratively_archived_at ?? program.archived_at);
  const context = `training_program_id=${program.id}`;

  return <CertificateFileProvider key={programId} filePath={`${path}/certificates`}>
    <div className={`${layout.stack} ${layout.sections}`} data-page-scroll="">
      {back}
      <Card className={layout.stack}>
        <div className={styles.heading}>
          <h1 dir="auto">{program.name}</h1>
          <Badge tone="neutral">{t(`registration.phases.${archived ? "archived" : "completed"}`)}</Badge>
          <Badge>{t("workspace.readOnly")}</Badge>
        </div>
      </Card>
      <div className={styles.tabStrip}>
        <TabBar label={label("title")} tabs={tabs.map(id => ({ id, text: label(id) }))} prefix="historical-records"
          panelId="historical-panel" selected={tab} select={select} />
      </div>
      <section id="historical-panel" role="tabpanel" aria-labelledby={`historical-records-tab-${tab}`} className={layout.stack}>
        {tab === "overview" ? <>
          <Card className={layout.stack}>
            <RecordFields className={styles.metrics} fields={[
              [label("applicants"), applicants], [label("trainees"), trainees],
              [label("englishRecorded"), english_recorded], [label("englishMissing"), english_missing],
            ]} />
            <RecordFields fields={[
              [t("registration.startDateRegistration"), formatDate(program.application_start_date)],
              [t("registration.endDateRegistration"), formatDate(program.application_end_date)],
              [t("registration.startDate"), formatDate(program.start_date)],
              [t("registration.endDate"), formatDate(program.end_date)],
            ]} />
            <RecordFields className={styles.about} fields={[
              [label("programId"), program.id], [label("description"), program.description],
            ]} />
          </Card>
          <Card className={styles.links}>
            <strong>{label("programSurveys")} ({overview.data.survey_count ?? "—"})</strong>
            <Button icon={ClipboardList} variant="secondary" onClick={() => select("surveys")}>
              {label("viewSurveys")}
            </Button>
          </Card>
          <Card className={styles.links}>
            <strong>{label("applicationQuestions")} ({overview.data.application_questions_count ?? "—"})</strong>
            <Button icon={ClipboardList} variant="secondary" onClick={() => setShowQuestions(true)}>
              {label("viewApplicationQuestions")}
            </Button>
          </Card>
          <EnglishScoreImportHistory key={programId} programId={programId} />
        </> : <>
          {tab === "certificates" && <div className={styles.links}>
            {overview.data.can_issue_certificates && !archived && program.lifecycle_phase === "completed" &&
              <HistoryLink icon={Award} to={`/hr/certificates?tab=issuance&program=${program.id}&${context}`}>{t("workspace.issueCertificates")}</HistoryLink>}
            <HistoryLink icon={Archive} to={`/hr/certificates?tab=archive&archiveProgram=${program.id}&${context}`}>{label("certificateArchive")}</HistoryLink>
          </div>}
          {tab === "certificates" && <div className={styles.controls}>
            <Field label={t("workspace.records")}>
              <Select value={kind} onChange={(event) => selectRecordView(event.target.value)}>
                {views[tab].map(value => <option key={value} value={value}>{label(value === "attendance" ? "traineeAttendance" : value)}</option>)}
              </Select>
            </Field>
          </div>}
          <RecordList key={`${programId}:${kind}`} path={path} kind={kind} open={id => openRecord(tab, id)}
            statusLabel={statusLabel} formatDate={formatDate}
            selectAbsenceView={tab === "attendance" ? selectRecordView : undefined} />
        </>}
      </section>
      {tab !== "overview" && record !== null && (details.data
        ? <HistoricalRecordDetails key={`${programId}:${detailKind}:${record}`} tab={detailKind} row={details.data.data} program={program} path={path}
            openRecord={openRecord} onClose={closeRecord} formatDate={formatDate} statusLabel={statusLabel} />
        : <Modal title={t("workspace.details")} onClose={closeRecord}>
            {details.error || !validId(record) ? <ReadFailure result={details.error ? details : { error: 404 }} record /> : <Loading />}
          </Modal>)}
      {showQuestions && (
        <Modal title={t("applicationForm.title", { name: program.name })} onClose={() => setShowQuestions(false)}
          footer={<Button variant="secondary" onClick={() => setShowQuestions(false)}>{t("common:action.close")}</Button>}>
          {!applicationForm.data && !applicationForm.error ? <Loading /> : applicationForm.error
            ? <ReadFailure result={applicationForm} />
            : <ApplicationQuestionsPreview questions={applicationForm.data.form?.questions ?? []} />}
        </Modal>
      )}
    </div>
  </CertificateFileProvider>;
}
