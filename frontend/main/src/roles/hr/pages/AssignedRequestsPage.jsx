import TableActionButton from "../../../components/ui/TableActionButton";
import { CalendarPlus } from "lucide-react";
import { useTranslation } from "react-i18next";
import { useSearchParams } from "react-router-dom";
import { useEffect, useRef, useState } from "react";
import PaginatedTable from "../../../components/ui/PaginatedTable";
import styles from "./Pages.module.css";
import useAssign from "../../../hooks/HrHooks/useAssigned";
import Loading from "../../../components/ui/Loading";
import { toast } from "react-toastify";
import ScheduleInterviewModal from "../components/ScheduleInterviewModal";

export default function AssignedRequestsPage() {
  const { t } = useTranslation("hr");
  const [searchParams, setSearchParams] = useSearchParams();
  const scheduleId = searchParams.get("schedule");
  const consumed = useRef(null);
  const [applicant, setApplicant] = useState(null);
  const { loading, assigned, error, getAssigned } = useAssign();

  useEffect(() => {
    getAssigned();
  }, [getAssigned]);

  useEffect(() => {
    if (error) {
      const message = error.response?.data?.message || error.message;
      toast.error(Array.isArray(message) ? message.join("، ") : message);
    }
  }, [error]);

  useEffect(() => {
    if (!scheduleId) {
      consumed.current = null;
      return;
    }
    if (loading || error || consumed.current === scheduleId) return;
    consumed.current = scheduleId;
    const selected = assigned.find((row) => String(row.id) === scheduleId);
    const next = new URLSearchParams(searchParams);
    next.delete("schedule");
    setSearchParams(next, { replace: true });
    if (selected?.status === "qualified") setApplicant(selected);
    else toast.error(t("assigned.scheduleUnavailable"));
  }, [scheduleId, loading, error, assigned, searchParams, setSearchParams, t]);

  const columns = [
    {
      key: "name",
      header: t("assigned.applicant"),
      render: (a) => <strong className={styles.strong}>{a.name}</strong>,
    },
    {
      key: "status",
      compact: true,
      header: t("label.status", { ns: "common" }),
      render: (a) => t(`status.applicant.${a.status}`, { ns: "common" }),
    },
    {
      key: "supervisor", sortValue: row => row.supervisors?.name,
      header: t("assigned.supervisor"),
      render: (a) => (
        <span className={styles.accent}>
          {a.supervisors?.name ?? t("assigned.unassigned")}
        </span>
      ),
    },
    {
      key: "actions",
      align: "center",
      compact: true,
      header: t("label.actions", { ns: "common" }),
      render: (a) =>
        a.status === "qualified" && (
          <TableActionButton icon={CalendarPlus} label={t("applicants.scheduleInterview")}
            onClick={(event) => {
              event.currentTarget.focus();
              setApplicant(a);
            }} />
        ),
    },
  ];

  return loading ? (
    <Loading />
  ) : (
    <>
      <PaginatedTable targetId={scheduleId}
        columns={columns}
        rows={assigned}
        emptyText={t("assigned.empty")}
      />
      {applicant && (
        <ScheduleInterviewModal
          applicant={applicant}
          onClose={() => setApplicant(null)}
          update={getAssigned}
        />
      )}
    </>
  );
}
