import TableActionButton from "../../../components/ui/TableActionButton";
import { Eye, Star } from "lucide-react";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useNavigate, useSearchParams } from "react-router-dom";
import PrimaryTabs from "../../../components/layout/PrimaryTabs";
import Badge from "../../../components/ui/Badge";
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

export const evaluationTabs = [
  { id: "evaluation", label: "evaluation:tabs.evaluation" },
  { id: "reevaluation", label: "evaluation:tabs.reevaluation", Count: PendingCount },
];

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
      compact: true,
      header: t("common:label.status"),
      render: (trainee) => t(trainee.evaluation ? "evaluated" : "notEvaluated"),
    },
    {
      key: "rating",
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

function useRequests() {
  const { i18n } = useTranslation("evaluation");
  const { ReevaluationRequests: requests, getReevaluationRequests, loading, error } = useAssigned();

  const locale = i18n.resolvedLanguage;
  useEffect(() => {
    getReevaluationRequests(locale);
  }, [getReevaluationRequests, locale]);

  const pending = requests.filter((request) => request.status === "pending" && request.actionable === true && !request.historical).length;
  return { requests, pending, loading, error, refresh: () => getReevaluationRequests(locale) };
}

function PendingCount() {
  const { pending } = useRequests();
  return pending > 0 ? <Badge tone="red">{pending}</Badge> : null;
}

export default function EvaluationsPage() {
  const { t } = useTranslation("evaluation");
  const [query, setQuery] = useSearchParams();
  const active = query.get("tab") === "reevaluation" ? "reevaluation" : "evaluation";
  const { requests, pending, loading, error, refresh } = useRequests();
  function select(tab) {
    if (tab === active) return false;
    setQuery(tab === "reevaluation" ? { tab } : {});
    return true;
  }

  return (
    <div className={layout.tabbed} data-page-scroll="">
      <PrimaryTabs label={t("hr:nav.evaluations")} prefix="evaluations" panelId="evaluations-panel"
        selected={active} select={select} tabs={evaluationTabs.map(({ id, label }) => ({
          id, text: t(label), count: id === "reevaluation" && pending > 0 ? pending : undefined,
        }))} />
      <div id="evaluations-panel" role="tabpanel" aria-labelledby={`evaluations-tab-${active}`} className={`${layout.stack} ${evaluationStyles.historyPanel}`}>
        {active === "evaluation" ? <EvaluationList /> : loading ? <Loading /> : error && requests.length === 0 ? <p role="alert">{t("loadError")}</p>
          : <Revaluation requests={requests} refresh={refresh} />}
      </div>
    </div>
  );
}
