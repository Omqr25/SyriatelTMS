import { createContext, useContext, useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { Archive, CalendarDays } from "lucide-react";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import Loading from "../../../components/ui/Loading";
import ProgramSelector from "./ProgramSelector";
import { formatProgramDate, isHistoricalProgram, programPhase } from "./programPresentation";
import styles from "./Workspace.module.css";

const Context = createContext(null);
const preference = "syriatel-tms:hr-program";
export const useProgramWorkspace = () => useContext(Context);

function storedId() {
  try { return sessionStorage.getItem(preference); }
  catch { return null; }
}

export function ProgramWorkspace({ children, history, title, allowsCompleted = false }) {
  const { t, i18n } = useTranslation("hr");
  const [params, setParams] = useSearchParams();
  const [result, setResult] = useState(null);
  const [error, setError] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const explicit = params.get("training_program_id");
  const programs = result ?? [];
  const eligible = programs.filter((item) => !item.archived_at && (item.lifecycle_phase ?? item.phase) !== "completed");
  const legacyProgram = params.get("tab") === "matching" ? params.get("program") : null;
  const automatic = explicit ? null : legacyProgram ?? storedId() ?? (eligible.length === 1 ? String(eligible[0].id) : null);
  const selected = programs.find((item) => String(item.id) === (explicit ?? automatic));

  useEffect(() => {
    const controller = new AbortController();
    getProgramsApi(controller.signal).then(({ programs: rows }) => {
      if (!controller.signal.aborted) setResult(rows);
    }).catch(() => {
      if (!controller.signal.aborted) setError(true);
    });
    return () => controller.abort();
  }, [attempt]);

  function select(id, replace = false) {
    if (!replace && document.querySelector('[aria-modal="true"]') && !window.confirm(t("workspace.discard"))) return;
    try {
      if (id) sessionStorage.setItem(preference, id);
      else sessionStorage.removeItem(preference);
    } catch { /* The URL still carries the selected program. */ }

    setParams((current) => {
      const next = new URLSearchParams(current);
      if (!replace) {
        for (const key of ["page", "survey", "schedule", "feedback", "trainee", "program", "history_id", "run", "department", "records"]) next.delete(key);
      }
      if (id) next.set("training_program_id", id);
      else next.delete("training_program_id");
      return next;
    }, { replace });
  }

  useEffect(() => {
    if (!explicit && automatic && selected) select(String(selected.id), true);
  }, [explicit, automatic, selected]);

  if (error) return <Card role="alert">{t("workspace.loadError")} <Button onClick={() => {
    setError(false);
    setAttempt((value) => value + 1);
  }}>{t("dashboard.retry")}</Button></Card>;
  if (!result) return <Loading />;

  const phase = selected && programPhase(selected);
  const historical = Boolean(selected && isHistoricalProgram(selected, phase));
  const registration = ["upcoming", "registration_open", "registration_closed"].includes(phase);
  const interval = selected && (registration
    ? [selected.application_start_date, selected.application_end_date]
    : [selected.start_date, selected.end_date]);
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "Asia/Damascus" });

  return <Context.Provider value={selected}>
    <div className={styles.stack}>
      {title && <h1 className={styles.title}>{title}</h1>}
      <ProgramSelector programs={programs} selected={selected} onSelect={select} date={date} />
      <Card className={styles.context}>
        <div className={styles.heading}>
          <CalendarDays size={20} aria-hidden="true" />
          <strong><bdi>{selected?.name ?? t("workspace.choose")}</bdi></strong>
          {phase && <Badge>{t(`registration.phases.${phase}`)}</Badge>}
          {historical && (!allowsCompleted || selected.archived_at || selected.administratively_archived_at) && <Badge icon={Archive}>{t("workspace.readOnly")}</Badge>}
        </div>
        {selected && <p className={styles.subtext}>
          {t(registration ? "workspace.registrationDates" : "workspace.trainingDates")}{" "}
          <bdi dir="ltr"><bdi>{formatProgramDate(date, interval[0])}</bdi> – <bdi>{formatProgramDate(date, interval[1])}</bdi></bdi>
        </p>}
      </Card>
      {!selected && <Card role={explicit || automatic ? "alert" : "status"}>
        {explicit || automatic ? t("workspace.unavailable") : t(programs.length ? "workspace.chooseHint" : "workspace.noPrograms")}
      </Card>}
      {selected && explicit && <div key={selected.id} className={styles.stack}>
        {historical && history ? history(selected) : children}
      </div>}
    </div>
  </Context.Provider>;
}
