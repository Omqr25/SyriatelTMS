import TableActionButton from "../../../components/ui/TableActionButton";
import { Eye, Star } from "lucide-react";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useNavigate, useSearchParams } from "react-router-dom";
import TabBar from "../../../components/ui/TabBar";
import Loading from "../../../components/ui/Loading";
import PaginatedTable from "../../../components/ui/PaginatedTable";
import evaluationStyles from "../../../features/evaluation/Evaluation.module.css";
import layout from "../../../components/layout/PageLayout.module.css";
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
      align: "center",
      compact: true,
      header: t("common:label.status"),
      render: (trainee) => t(trainee.evaluation ? "evaluated" : "notEvaluated"),
    },
    {
      key: "rating",
      align: "center",
      compact: true,
      header: t("overall"),
      render: ({ evaluation }) => <bdi>{evaluation?.overall_rating == null ? "—" : `${evaluation.overall_rating} / 5`}</bdi>,
    },
    {
      key: "action",
      align: "center",
      compact: true,
      header: t("common:label.actions"),
      render: (trainee) => trainee.evaluation ? (
        <TableActionButton icon={Eye} label={`${t("common:action.viewDetails")}: ${trainee.name}`}
          onClick={() => setSelected({
            ...trainee.evaluation,
            profile: {
              ...trainee.evaluation.profile,
              trainee_name: trainee.evaluation.profile?.trainee_name ?? trainee.name,
              supervisor_name: trainee.evaluation.profile?.supervisor_name ?? trainee.supervisor,
            },
          })}/>
      ) : trainee.evaluation_eligibility?.allowed && !trainee.historical ? (
        <TableActionButton icon={Star} variant="info" className={evaluationStyles.evaluateAction} label={t("evaluate")}
          onClick={() => navigate(`/supervisor/evaluations/${trainee.id}/evaluate`)} />
      ) : trainee.evaluation_eligibility?.reason ?? "—",
    },
  ];

  if (failed) return <p role="alert">{t("loadError")}</p>;
  if (!roster) return <Loading />;
  return (
    <>
      <PaginatedTable columns={columns} rows={roster.filter((trainee) => !trainee.historical)} emptyText={t("hr:trainees.empty")} />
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
    if (tab === active) return false;
    setQuery(tab === "reevaluation" ? { tab } : {});
    return true;
  }

  return (
    <div className={layout.tabbed} data-page-scroll="">
      <TabBar label={t("hr:nav.evaluations")} prefix="evaluations" panelId="evaluations-panel"
        selected={active} select={select} tabs={tabs.map((id) => ({
          id, text: t(`tabs.${id}`), count: id === "reevaluation" && pending > 0 ? pending : undefined,
        }))} />
      <div id="evaluations-panel" role="tabpanel" aria-labelledby={`evaluations-tab-${active}`} className={`${layout.stack} ${evaluationStyles.historyPanel}`}>
        {active === "evaluation" ? <EvaluationList /> : loading ? <Loading /> : error && requests.length === 0 ? <p role="alert">{t("loadError")}</p>
          : <Revaluation requests={requests} refresh={() => getReevaluationRequests(locale)} />}
      </div>
    </div>
  );
}
