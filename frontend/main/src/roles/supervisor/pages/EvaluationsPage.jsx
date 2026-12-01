import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useNavigate, useSearchParams } from "react-router-dom";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Loading from "../../../components/ui/Loading";
import Table from "../../../components/ui/Table";
import evaluationStyles from "../../../features/evaluation/Evaluation.module.css";
import tabStyles from "../../../features/attendance/AttendancePage.module.css";
import useAssigned from "../../../hooks/SupervisorHooks/useassigned";
import EvaluationHistory from "../../../features/evaluation/EvaluationHistory";
import { getSupervisorEvaluationRosterApi } from "../../../Api/SupervisorApi/supervisorApi";
import EvaluationDetailsModal from "../../hr/components/EvaluationDetailsModal";
import Revaluation from "./Revaluation";
import styles from "./Pages.module.css";

const tabs = ["evaluation", "reevaluation"];

function EvaluationList() {
  const { t, i18n } = useTranslation("evaluation");
  const navigate = useNavigate();
  const [roster, setRoster] = useState(null);
  const [failed, setFailed] = useState(false);
  const [selected, setSelected] = useState(null);

  const locale = i18n.resolvedLanguage;
  useEffect(() => {
    const controller = new AbortController();
    getSupervisorEvaluationRosterApi(locale, controller.signal).then(({ data }) => {
      if (!controller.signal.aborted) {
        setRoster(data);
        setFailed(false);
      }
    }).catch(() => {
      if (!controller.signal.aborted) setFailed(true);
    });
    return () => controller.abort();
  }, [locale]);

  const columns = [
    {
      key: "name",
      header: t("common:label.name"),
      render: (trainee) => <strong className={styles.strong}>{trainee.name}</strong>,
    },
    { key: "email", header: t("common:label.email") },
    {
      key: "status",
      header: t("common:label.status"),
      render: (trainee) => t(trainee.evaluation ? "evaluated" : "notEvaluated"),
    },
    {
      key: "rating",
      header: t("overall"),
      render: ({ evaluation }) => <bdi>{evaluation?.overall_rating == null ? "—" : `${evaluation.overall_rating} / 5`}</bdi>,
    },
    {
      key: "action",
      header: t("common:label.actions"),
      render: (trainee) => trainee.evaluation ? (
        <Button size="sm" variant="secondary" aria-label={`${t("common:action.viewDetails")}: ${trainee.name}`}
          onClick={() => setSelected({
            ...trainee.evaluation,
            profile: {
              ...trainee.evaluation.profile,
              trainee_name: trainee.evaluation.profile?.trainee_name ?? trainee.name,
              supervisor_name: trainee.evaluation.profile?.supervisor_name ?? trainee.supervisor,
            },
          })}>
          {t("common:action.viewDetails")}
        </Button>
      ) : trainee.evaluation_eligibility?.allowed && !trainee.historical ? (
        <Button size="sm" onClick={() => navigate(`/supervisor/evaluations/${trainee.id}/evaluate`)}>
          {t("evaluate")}
        </Button>
      ) : trainee.evaluation_eligibility?.reason ?? "—",
    },
  ];

  if (failed) return <p role="alert">{t("loadError")}</p>;
  if (!roster) return <Loading />;
  return (
    <>
      <Table columns={columns} rows={roster.filter((trainee) => !trainee.historical)} emptyText={t("hr:trainees.empty")} />
      <EvaluationHistory columns={columns} rows={roster.filter((trainee) => trainee.historical && trainee.evaluation)}
        emptyText={t("hr:trainees.empty")} />
      {selected && <EvaluationDetailsModal evaluation={selected} onClose={() => setSelected(null)} />}
    </>
  );
}

export default function EvaluationsPage() {
  const { t, i18n } = useTranslation("evaluation");
  const [query, setQuery] = useSearchParams();
  const active = query.get("tab") === "reevaluation" ? "reevaluation" : "evaluation";
  const { ReevaluationRequests: requests, getReevaluationRequests, loading, error } = useAssigned();

  const locale = i18n.resolvedLanguage;
  useEffect(() => {
    getReevaluationRequests(locale);
  }, [getReevaluationRequests, locale]);

  const pending = requests.filter((request) => request.status === "pending" && request.actionable === true && !request.historical).length;
  function select(tab) {
    if (tab !== active) setQuery(tab === "reevaluation" ? { tab } : {});
  }

  function onKeyDown(event) {
    let index;
    if (event.key === "Home") index = 0;
    if (event.key === "End") index = tabs.length - 1;
    if (event.key === "ArrowLeft" || event.key === "ArrowRight") {
      const backward = (event.key === "ArrowLeft") === (i18n.dir() === "ltr");
      index = (tabs.indexOf(active) + tabs.length + (backward ? -1 : 1)) % tabs.length;
    }
    if (index === undefined) return;
    event.preventDefault();
    event.currentTarget.querySelectorAll('[role="tab"]')[index].focus();
    select(tabs[index]);
  }

  return (
    <div className={tabStyles.page}>
      <div role="tablist" aria-label={t("hr:nav.evaluations")} className={tabStyles.tabs} onKeyDown={onKeyDown}>
        {tabs.map((tab) => (
          <Button key={tab} id={`evaluations-tab-${tab}`} type="button" role="tab"
            aria-selected={active === tab} aria-controls={active === tab ? "evaluations-panel" : undefined}
            tabIndex={active === tab ? 0 : -1} variant={active === tab ? "soft" : "secondary"}
            onClick={() => select(tab)}>
            {t(`tabs.${tab}`)}
            {tab === "reevaluation" && pending > 0 && <Badge tone="red">{pending}</Badge>}
          </Button>
        ))}
      </div>
      <div id="evaluations-panel" role="tabpanel" aria-labelledby={`evaluations-tab-${active}`} className={`${tabStyles.panel} ${evaluationStyles.historyPanel}`}>
        {active === "evaluation" ? <EvaluationList /> : loading ? <Loading /> : error && requests.length === 0 ? <p role="alert">{t("loadError")}</p>
          : <Revaluation requests={requests} refresh={() => getReevaluationRequests(locale)} />}
      </div>
    </div>
  );
}
