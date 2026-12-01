import { useTranslation } from "react-i18next";
import Table from "../../../components/ui/Table";
import styles from "./Pages.module.css";

import Button from "../../../components/ui/Button";
import Loading from "../../../components/ui/Loading";
import { useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import useAssigned from "../../../hooks/SupervisorHooks/useassigned";
import EvaluationDetailsModal from "../../hr/components/EvaluationDetailsModal";
export default function TraineesPage() {
  const { t } = useTranslation("hr");

  const navigate = useNavigate();
  const { myTrainees, loading, getMyTrainees } = useAssigned();
  const [selectedEvaluation, setSelectedEvaluation] = useState(null);

  useEffect(() => {
    getMyTrainees();
  }, [getMyTrainees]);
  const columns = [
    {
      key: "id",
      header: t("trainees.traineeId"),
      render: (tr) => <span className={styles.id}>#{tr.id}</span>,
    },
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (tr) => <strong className={styles.strong}>{tr.name}</strong>,
    },
    { key: "email", header: t("label.email", { ns: "common" }) },
    {
      key: "department",
      header: t("label.department", { ns: "common" }),
      render: (tr) => tr.department ?? "—",
    },
    {
      key: "supervisor",
      header: t("interviews.supervisor"),
      render: (tr) => tr.supervisor,
    },
    {
      key: "score",
      header: t("evaluation.score"),
      render: (tr) => <bdi>{tr.evaluation?.score ?? "-"}</bdi>,
    },
    {
      key: "action",
      header: t("label.actions", { ns: "common" }),
      render: (tr) => tr.evaluation ? (
        <Button
          size="sm"
          variant="secondary"
          aria-label={`${t("action.viewDetails", { ns: "common" })}: ${tr.name}`}
          onClick={() => setSelectedEvaluation({
            ...tr.evaluation,
            profile: {
              ...tr.evaluation.profile,
              trainee_name: tr.evaluation.profile?.trainee_name ?? tr.name,
              supervisor_name: tr.evaluation.profile?.supervisor_name ?? tr.supervisor,
            },
          })}
        >
          {t("action.viewDetails", { ns: "common" })}
        </Button>
      ) : (
        <Button size="sm" onClick={() => navigate(`/supervisor/trainees/${tr.id}/evaluate`)}>
          {t("evaluation.evaluation")}
        </Button>
      ),
    },
 
  ];

  return loading ? (
    <Loading />
  ) : (
    <>

        <Table
      columns={columns}
      rows={myTrainees}
      emptyText={t("trainees.empty")}
    />

    {selectedEvaluation && (
      <EvaluationDetailsModal
        evaluation={selectedEvaluation}
        onClose={() => setSelectedEvaluation(null)}
      />
    )}

    </>

  
  );
}
