import TableActionButton from "../../../components/ui/TableActionButton";
import { useSearchParams } from "react-router-dom";
import { Eye } from "lucide-react";
import { useTranslation } from "react-i18next";
import PaginatedTable from "../../../components/ui/PaginatedTable";

import styles from "./Pages.module.css";
import { useEffect, useState } from "react";
import Loading from "../../../components/ui/Loading";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
import { toast } from "react-toastify";
import EvaluationDetailsModal from "../components/EvaluationDetailsModal";

export default function EvaluationsPage() {
  const { t } = useTranslation("hr");

  const [loading, setLoading] = useState(false);
  const [trainees, setTrainees] = useState([]);
  const [query, setQuery] = useSearchParams();
  const recordId = query.get("record");
  const evaluation = trainees.find(({ id }) => String(id) === recordId);

  function selectRecord(id) {
    const next = new URLSearchParams(query);
    if (id == null) next.delete("record");
    else next.set("record", id);
    setQuery(next, { replace: id == null });
  }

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
          onClick={() => selectRecord(tr.id)} />
      ),
    },
  ];

  return loading ? (
    <Loading />
  ) : (
    <>
        <PaginatedTable targetId={recordId} columns={columns} rows={trainees} emptyText={t("trainees.empty")} />
    {
      evaluation && <EvaluationDetailsModal onClose={() => selectRecord(null)} evaluation={evaluation} />
    }
    </>
    
  );
}
