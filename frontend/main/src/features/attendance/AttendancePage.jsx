import { usePageSort } from "../../components/ui/useTableSort";
import { useCallback, useEffect, useState } from "react";
import BackLink from "../../components/ui/BackLink";
import { Plus } from "lucide-react";
import { useTranslation } from "react-i18next";
import { useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import Button from "../../components/ui/Button";
import Card from "../../components/ui/Card";
import PrimaryTabs from "../../components/layout/PrimaryTabs";
import FloatingActionButton from "../../components/ui/FloatingActionButton";
import SearchFilterBar from "../../components/ui/SearchFilterBar";
import { Field, Input, Select } from "../../components/ui/Field";
import Modal from "../../components/ui/Modal";
import Loading from "../../components/ui/Loading";
import PageHeader from "../../components/ui/PageHeader";
import AttendanceDialog from "./AttendanceDialog";
import AttendanceTable, { AbsenceCounts, AttendanceError } from "./AttendanceTables";
import { attendanceActions, attendanceLists } from "./attendanceApi";
import useAttendanceData from "./useAttendanceData";
import styles from "./AttendancePage.module.css";
import layout from "../../components/layout/PageLayout.module.css";

export const staffTabs = ["absence", "leave", "records"].map(id => ({ id, label: `attendance:tabs.${id}` }));
export const traineeTabs = [
  { id: "absence", label: "attendance:tabs.myAbsences" },
  { id: "leave", label: "attendance:tabs.myLeave" },
];
const queries = ["search", "sort", "direction", "page", "program_id", "supervisor_id", "date", "classification", "status", "recorded"];
const summaryQueries = [...queries, "record_type", "trainee_id"];
const summarySorts = ["name", "total_absences", "excused_absences", "unexcused_absences", "approved_leaves"];
const confirmActions = ["recordAbsence", "editAbsence", "deleteAbsence", "requestLeave", "editLeave", "cancelLeave", "cancelApproved"];

function Filters({ role, kind, query, configure, options, rowStart }) {
  const { t } = useTranslation(["attendance", "common"]);
  const [search, setSearch] = useState(query.get("search") ?? "");
  const appliedSearch = query.get("search") ?? "";
  const setFilter = (key, value) => configure({
    [key]: value,
    page: "",
    ...(key === "record_type" && value === "leave" ? { classification: "" } : {}),
  });

  useEffect(() => setSearch(appliedSearch), [appliedSearch]);
  useEffect(() => {
    const value = search.trim();
    if (value === appliedSearch) return;
    const timer = setTimeout(() => configure({ search: value, page: "" }, true), 300);
    return () => clearTimeout(timer);
  }, [appliedSearch, configure, search]);

  const roleIsStaff = role !== "TRAINEE";
  const fields = [];
  const category = (key, choices = []) => fields.push({ key, label: t(`filter.${key}`), choices });
  const choice = (key, values, labels) => category(key, values.map((id) => ({ id, name: t(`${labels}.${id}`) })));

  if (role === "SUPERVISOR") category("program_id", options?.programs);
  if (role === "HR") category("supervisor_id", options?.supervisors);
  if (kind !== "records") fields.push({ key: "date", label: t("filter.date") });
  if (kind === "summary") category("record_type", [
    { id: "absence", name: t("tabs.absence") }, { id: "leave", name: t("tabs.approved") },
  ]);
  if (kind === "absence" || (kind === "summary" && query.get("record_type") !== "leave")) {
    choice("classification", ["excused", "unexcused"], "status");
  }
  if (kind === "leave" && role !== "HR") {
    choice("status", ["pending", "accepted", "rejected", "cancelled", "expired"], "status");
  }
  if (kind === "records" || kind === "summary") {
    choice("recorded", ["with", "without", "unexcused"], "filter.recordedOption");
  }

  const activeFilters = fields.flatMap(({ key, label, choices }) => {
    const value = query.get(key);
    if (!value) return [];
    const name = choices?.find(({ id }) => String(id) === value)?.name ?? value;
    return [{ key, label: `${label} · ${name}`, onRemove: () => setFilter(key, "") }];
  });

  function reset() {
    setSearch("");
    configure(Object.fromEntries((kind === "summary" ? summaryQueries : queries).map((key) => [key, ""])));
  }

  return (
    <SearchFilterBar search={roleIsStaff ? { label: t("search"), value: search, onChange: setSearch } : undefined}
      activeFilters={activeFilters} onReset={reset} rowStart={rowStart} resetKey={kind}>
      <div className={styles.filters}>
        {fields.map(({ key, label, choices }) => (
          <Field key={key} label={label}>
            {choices ? (
              <Select value={query.get(key) ?? ""} onChange={(event) => setFilter(key, event.target.value)}>
                <option value="">{t(`filter.defaults.${key}`)}</option>
                {choices.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
              </Select>
            ) : (
              <Input type="date" value={query.get(key) ?? ""} onChange={(event) => setFilter(key, event.target.value)} />
            )}
          </Field>
        ))}
      </div>
    </SearchFilterBar>
  );
}

function AttendanceList({ kind, role, query, configure, options, data, params, openRecord, act, busy }) {
  const counts = data.result?.extraData?.counts;
  const bounds = data.result?.extraData;

  useEffect(() => {
    const { current_page: current, total_pages, last_page } = data.result?.meta ?? {};
    const last = total_pages ?? last_page;
    if (!data.pending && !data.error && current > last && current === Number(query.get("page"))) {
      configure({ page: last }, true);
    }
  }, [data.pending, data.error, data.result, configure, query]);

  return (
    <>
      {role === "TRAINEE" && kind === "absence" && counts && <Card><AbsenceCounts counts={counts} /></Card>}
      {role !== "TRAINEE" && <Filters role={role} kind={kind} query={query} configure={configure} options={options} />}
      <AttendanceTable kind={kind} role={role} data={data} openRecord={openRecord} busy={busy}
        act={(name, row) => act(name, row, bounds)}
        sort={{ key: params.get("sort"), direction: params.get("direction") }}
        onSort={(sort, direction) => configure({ sort, direction, page: "" })}
        onPage={(page) => configure({ page })} />
    </>
  );
}

export function TraineeRecord({ id, role, back, act, busy, revision, programId, current = false, entry, entryType }) {
  const { t, i18n } = useTranslation(["attendance", "common"]);
  const context = programId ? `training_program_id=${programId}` : "";
  const prefix = current ? "hr/current/" : "";
  const info = useAttendanceData(`${prefix}attendance/trainees/${id}`, context, revision);
  const [absencePage, setAbsencePage] = useState(1);
  const [leavePage, setLeavePage] = useState(1);
  const absenceSort = usePageSort(setAbsencePage, "date");
  const leaveSort = usePageSort(setLeavePage, "created_at");
  const person = info.result?.data;
  const traineeQuery = `trainee_id=${id}${context ? `&${context}` : ""}`;
  const absence = useAttendanceData(person ? prefix + attendanceLists.absence : null, `${traineeQuery}&${new URLSearchParams({ page: absencePage, ...absenceSort.params })}${entryType === "absence" && entry ? `&entry=${entry}` : ""}`, revision);
  const leave = useAttendanceData(person ? prefix + attendanceLists[role] : null, `${traineeQuery}&${new URLSearchParams({ page: leavePage, ...leaveSort.params })}${entryType === "leave" && entry ? `&entry=${entry}` : ""}`, revision);

  useEffect(() => {
    const meta = absence.result?.meta;
    const last = meta?.total_pages ?? meta?.last_page;
    if (meta?.current_page > last && meta.current_page === absencePage) {
      setAbsencePage(last);
    }
  }, [absence.result, absencePage]);

  return (
    <>
      {!programId && <PageHeader title={t("recordTitle")} action={
        <BackLink onClick={back}>{t("back")}</BackLink>
      } />}
      {info.error && <AttendanceError reload={info.reload} />}
      {!person && info.pending && <Loading />}
      {person && (
        <>
          <Card>
            <h3>{person.name}</h3>
            <dl className={styles.identification}>
              {[["id", person.id], ["email", person.email], ["program_id", person.training_program],
                ["department", person.department], ["supervisor_id", person.supervisor]]
                .map(([key, value]) => <div key={key}><dt>{t(`field.${key}`)}</dt><dd><bdi>{value ?? "—"}</bdi></dd></div>)}
            </dl>
            <AbsenceCounts counts={person} />
          </Card>
          <h3 className={styles.heading}>{t("tabs.absence")}</h3>
          <AttendanceTable kind="absence" role={role} data={absence} sort={absenceSort.sort} onSort={absenceSort.onSort} act={act} busy={busy} onPage={setAbsencePage} inRecord />
          <h3 className={styles.heading}>{t(role === "HR" ? "tabs.approved" : "tabs.leave")}</h3>
          <AttendanceTable kind="leave" role={role} data={leave} sort={leaveSort.sort} onSort={leaveSort.onSort} act={act} busy={busy} onPage={setLeavePage} inRecord />
        </>
      )}
    </>
  );
}

export function AttendancePage({ role }) {
  const { t } = useTranslation("attendance");
  const [query, setQuery] = useSearchParams();
  const requestId = query.get("request");
  const request = useAttendanceData(role !== "HR" && /^[1-9]\d*$/.test(requestId ?? "")
    ? `vacation_request/find/${requestId}` : null);
  const [revision, setRevision] = useState(0);
  const [dialog, setDialog] = useState(null);
  const [busy, setBusy] = useState(false);
  const destinations = role === "TRAINEE" ? traineeTabs : staffTabs;
  const prefix = role === "HR" ? "hr/current/" : "";
  const tab = role === "HR" ? "summary" : destinations.some(({ id }) => id === query.get("tab")) ? query.get("tab") : "absence";
  const recordId = role !== "TRAINEE" && /^\d+$/.test(query.get("trainee") ?? "") ? query.get("trainee") : null;
  const options = useAttendanceData(role === "TRAINEE" || recordId ? null : prefix + "attendance/options");
  const params = new URLSearchParams();
  const sortKey = query.get("sort");
  (tab === "summary" ? summaryQueries : queries).forEach((key) => {
    if (!query.has(key)) return;
    if (role === "HR" && key === "program_id") return;
    if (tab === "summary" && ["sort", "direction"].includes(key) && !summarySorts.includes(sortKey)) return;
    params.set(key, query.get(key));
  });
  const listPath = attendanceLists[tab === "leave" ? role : tab];
  const data = useAttendanceData(recordId ? null : prefix + listPath, params.toString(), revision);
  const configure = useCallback((values, replace = false) => {
    const next = new URLSearchParams(query);
    Object.entries(values).forEach(([key, value]) => {
      if (value === "") next.delete(key);
      else next.set(key, value);
    });
    if (next.toString() !== query.toString()) setQuery(next, { replace });
  }, [query, setQuery]);

  const submit = async (action, id, payload) => {
    setBusy(true);
    try {
      await attendanceActions[action](id, payload);
      toast.success(t("saved"));
      setDialog(null);
      setRevision((value) => value + 1);
    } catch (error) {
      toast.error(error.response?.data?.message || t("saveError"));
      setRevision((value) => value + 1);
    } finally {
      setBusy(false);
    }
  };
  const act = (action, row, bounds) => {
    if (confirmActions.includes(action)) setDialog({ action, row, bounds });
    else submit(action, row.id);
  };

  const tabs = role !== "HR" && (
    <PrimaryTabs embedded label={t("title")} prefix="attendance" panelId="attendance-panel" selected={tab}
      tabs={destinations.map(({ id, label }) => ({ id, text: t(label) }))}
      select={(next) => {
        if (next !== tab) setQuery({ tab: next });
        else if (recordId) configure({ trainee: "" });
        else return false;
        return true;
      }} />
  );
  const bounds = data.result?.extraData;

  return (
    <div className={layout.stack} data-page-scroll="">
      {role === "SUPERVISOR" && <div className={styles.tabRow}>{tabs}</div>}
      {role === "TRAINEE" && <Filters role={role} kind={tab} query={query} configure={configure} rowStart={tabs} />}
      {role === "SUPERVISOR" && tab === "absence" && !recordId && (
        <FloatingActionButton icon={Plus} onClick={() => act("recordAbsence")}>{t("action.recordAbsence")}</FloatingActionButton>
      )}
      {role === "TRAINEE" && tab === "leave" && (
        <FloatingActionButton icon={Plus} disabled={!bounds?.can_request} onClick={() => act("requestLeave", null, bounds)}>
          {t("action.requestLeave")}
        </FloatingActionButton>
      )}
      <div id="attendance-panel" role={role === "HR" ? undefined : "tabpanel"}
        aria-labelledby={role === "HR" ? undefined : `attendance-tab-${tab}`} className={recordId ? `${layout.stack} ${layout.sections}` : layout.stack}>
        {recordId ? (
          <TraineeRecord key={recordId} id={recordId} role={role} revision={revision} act={act} busy={busy} current={role === "HR"}
            entry={/^\d+$/.test(query.get("entry") ?? "") ? query.get("entry") : null}
            entryType={query.get("record_type")}
            back={() => configure({ trainee: "", entry: "" })} />
        ) : (
          <>
            {options.error && <AttendanceError reload={options.reload} />}
            <AttendanceList key={tab} kind={tab} role={role} query={query} configure={configure} data={data} params={params}
              options={options.result?.data} busy={busy} act={act}
              openRecord={role !== "TRAINEE" ? (id) => configure({ trainee: id }) : undefined} />
          </>
        )}
      </div>
      {role !== "HR" && /^[1-9]\d*$/.test(requestId ?? "") && (
        <Modal size="small" title={t("tabs.leave")} onClose={() => configure({ request: "" }, true)}>
          {request.error ? <AttendanceError reload={request.reload} /> : !request.result ? <Loading /> : (
            <AttendanceTable kind="leave" role="HR" data={{ result: { data: [request.result.data], meta: { current_page: 1, last_page: 1 } } }} inRecord />
          )}
        </Modal>
      )}
      {dialog && <AttendanceDialog dialog={dialog} close={() => setDialog(null)} submit={submit} busy={busy} bounds={dialog.bounds} />}
    </div>
  );
}

export const HrAttendancePage = () => <AttendancePage role="HR" />;
export const SupervisorAttendancePage = () => <AttendancePage role="SUPERVISOR" />;
export const TraineeAttendancePage = () => <AttendancePage role="TRAINEE" />;
