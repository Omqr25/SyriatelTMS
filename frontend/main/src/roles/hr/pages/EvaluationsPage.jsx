import TableActionButton from "../../../components/ui/TableActionButton";
import { useSearchParams } from "react-router-dom";
import { Eye } from "lucide-react";
import { useTranslation } from "react-i18next";
import { Field, Select } from "../../../components/ui/Field";
import { employabilityColumn, employabilityOptions } from "../components/Employability";
import layout from "../../../components/layout/PageLayout.module.css";
import PaginatedTable from "../../../components/ui/PaginatedTable";

import styles from "./Pages.module.css";
import { useEffect, useState } from "react";
import Loading from "../../../components/ui/Loading";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
import { toast } from "react-toastify";
import EvaluationDetailsModal from "../components/EvaluationDetailsModal";

export default function EvaluationsPage() {
  const { t } = useTranslation("hr");

  const [employability, setEmployability] = useState("");
  const [loading, setLoading] = useState(true);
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

  useEffect(() => {
    const controller = new AbortController();
    const { signal } = controller;
    setLoading(true);
    getAllEvaluationApi(employability ? { employability } : {}, signal)
      .then(({ data }) => {
        if (!signal.aborted) setTrainees(data);
      })
      .catch(error => {
        if (signal.aborted) return;
        setTrainees([]);
        toast.error(error.response?.data?.message || error.message || t("common:toast.error"));
      })
      .finally(() => {
        if (!signal.aborted) setLoading(false);
      });
    return () => controller.abort();
  }, [employability, t]);

  const columns = [
    {
      key: "name", sortValue: tr => tr.profile?.trainee_name ?? tr.trainee?.name,
      header: t("label.name", { ns: "common" }),
      render: (tr) => (
        <strong className={styles.strong}>{tr.profile?.trainee_name ?? tr.trainee?.name ?? "—"}</strong>
      ),
    },
    {
      key: "supervisor", sortValue: tr => tr.profile?.supervisor_name ?? tr.trainer?.name,
      header: t("assigned.supervisor", { ns: "hr" }),
      render: (tr) => tr.profile?.supervisor_name ?? tr.trainer?.name ?? "—",
    },
    {
      key: "department", sortValue: tr => tr.profile?.department ?? tr.trainer?.department?.name,
      header: t("label.department", { ns: "common" }),
      render: (tr) => tr.profile?.department ?? tr.trainer?.department?.name ?? "—",
    },
    {
      key: "overall_rating",
      compact: true,
      header: t("evaluation:overall"),
      render: ({ overall_rating }) => <bdi>{overall_rating == null ? "—" : `${overall_rating} / 5`}</bdi>,
    },
    employabilityColumn(t),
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

  return (
    <div className={layout.stack}>
      <Field label={t("evaluation:employability")}>
        <Select value={employability} onChange={event => setEmployability(event.target.value)}>
          <option value="">{t("common:label.all")}</option>
          {employabilityOptions(t).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </Select>
      </Field>
      {loading ? <Loading /> : (
        <PaginatedTable targetId={recordId} columns={columns} rows={trainees} emptyText={t("trainees.empty")} />
      )}
      {!loading && evaluation && <EvaluationDetailsModal onClose={() => selectRecord(null)} evaluation={evaluation} />}
    </div>
  );
}
