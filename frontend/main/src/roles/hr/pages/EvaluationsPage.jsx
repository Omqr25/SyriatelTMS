import TableActionButton from "../../../components/ui/TableActionButton";
import { Eye } from "lucide-react";
import { useTranslation } from "react-i18next";
import Table from "../../../components/ui/Table";

import styles from "./Pages.module.css";
import { useEffect, useState } from "react";
import Loading from "../../../components/ui/Loading";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
import { toast } from "react-toastify";
import EvaluationHistory from "../../../features/evaluation/EvaluationHistory";
import EvaluationDetailsModal from "../components/EvaluationDetailsModal";

export default function EvaluationsPage() {
  const { t } = useTranslation("hr");

  const [loading, setLoading] = useState(false);
  const [trainees, setTrainees] = useState([]);
  const [viewDetails, setViewDetails] = useState(false);
  const [evaluation, setEvaluation] = useState(false);

  const handelViewDetails = (tr) => {
    setEvaluation(tr);
    setViewDetails(true)
  };

  const getAllEvaluations = async () => {
    setLoading(true);
    try {
      const data = await getAllEvaluationApi();
      setTrainees(data.data);
    } catch (error) {
      const message = error.response?.data?.message || error.message || "";
      toast.error(message);
    } finally {
      setLoading(false);
    }
  };
  useEffect(() => {
    getAllEvaluations();
  }, []);

  const columns = [
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (tr) => (
        <strong className={styles.strong}>{tr.profile?.trainee_name ?? tr.trainee?.name ?? "—"}</strong>
      ),
    },
    {
      key: "supervisor",
      header: t("assigned.supervisor", { ns: "hr" }),
      render: (tr) => tr.profile?.supervisor_name ?? tr.trainer?.name ?? "—",
    },
    {
      key: "department",
      header: t("label.department", { ns: "common" }),
      render: (tr) => tr.profile?.department ?? tr.trainer?.department?.name ?? "—",
    },
    {
      key: "rating",
      align: "center",
      compact: true,
      header: t("evaluation:overall"),
      render: ({ overall_rating }) => <bdi>{overall_rating == null ? "—" : `${overall_rating} / 5`}</bdi>,
    },
    {
      key: "action",
      align: "center",
      compact: true,
      header: t("label.actions", { ns: "common" }),
      render: (tr) => (
        <TableActionButton icon={Eye} label={t("action.viewDetails", { ns: "common" })}
          onClick={() => handelViewDetails(tr)} />
      ),
    },
  ];

  return loading ? (
    <Loading />
  ) : (
    <>
        <Table columns={columns} rows={trainees.filter((evaluation) => !evaluation.historical)} emptyText={t("trainees.empty")} />
        <EvaluationHistory columns={columns} rows={trainees.filter((evaluation) => evaluation.historical)}
          emptyText={t("trainees.empty")} />
    {
      viewDetails && (<EvaluationDetailsModal onClose={()=>setViewDetails(false)} evaluation={evaluation} />)
    }
    </>
    
  );
}
