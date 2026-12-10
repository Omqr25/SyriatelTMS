import TableActionButton from "../../../components/ui/TableActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import Table from "../../../components/ui/Table";

import styles from "./Pages.module.css";
import Loading from "../../../components/ui/Loading";
import { toast } from "react-toastify";
import { useEffect, useState } from "react";
import ApplicantAnswers from "../../hr/components/ApplicantAnswers";
import ApplicantDetailsModal from "../../hr/components/ApplicantDetailsModal";
import { Check, Eye, X } from "lucide-react";
import { getMyAssignApi } from "../../../Api/SupervisorApi/assignedApi";
import useAssigned from "../../../hooks/SupervisorHooks/useassigned";
export default function AssignedRequestsPage() {
  const { t } = useTranslation("hr");

  const [query, setQuery] = useSearchParams();
  const requested = query.get("record");
  const [applicant, setApplicant] = useState([]);
  const [actionLoading, setActionLoading] = useState("");
  const [assigned, setAssigned] = useState([]);
  const [loading, setLoading] = useState(true);
  const [modal, setModal] = useState(null); // { type: 'details' | 'assign' | 'schedule', applicant }

  const { error, loadingAction, TrainerAcceptOrRejectApplication } =
    useAssigned();

  const handelAcceptOrReject = async (id, type) => {
    try {
      await TrainerAcceptOrRejectApplication(id, type);
      toast.success(t(type === "accepted" ? "assigned.accepted" : "assigned.rejected"));
      await getMyApplicants(true)
    } catch (error) {
      const message =
        error.response?.data?.message || error.message || t("assigned.decisionFailed");
      toast.error(message);
    }
  };

  const closeModal = () => {
    setModal(null);
  };

  const getMyApplicants = async (silent=false) => {
    if (silent) {

    }else{
    setLoading(true);
    }
    try {
      const data = await getMyAssignApi();
      console.log(data);
      setAssigned(data.data);
    } catch (error) {
      console.log(error);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    getMyApplicants();
  }, []);

  useEffect(() => {
    if (loading || !requested) return;
    const row = assigned.find(({ id }) => String(id) === requested);
    if (row) {
      setApplicant(row);
      setModal({ type: "details" });
    }
    const next = new URLSearchParams(query);
    next.delete("record");
    setQuery(next, { replace: true });
  }, [assigned, loading, query, requested, setQuery]);

  const rows = assigned;

  const handleViewDetails = async (a) => {
    setActionLoading(a.id);
    // console.log(id)

    // const data =await getApplicant (id);
    setApplicant(a);
    // console.log(data)
    setActionLoading(null);
    if (!a) {
      return;
    }

    setModal({
      type: "details",
    });
  };

  const columns = [
    {
      key: "name",
      header: t("assigned.applicant"),
      render: (a) => <strong className={styles.strong}>{a.full_name}</strong>,
    },
    {
      key: "status",
      align: "center",
      compact: true,
      header: t("label.status", { ns: "common" }),
      render: (a) => t(`status.applicant.${a.status}`, { ns: "common" }),
    },
    {
      key: "gpa",
      align: "center",
      compact: true,
      header: t("label.gpa", { ns: "common" }),
      render: (a) => <span className={styles.accent}>{a.gpa}</span>,
    },
    {
      key: "actions",
      align: "center",
      compact: true,
      header: t("label.actions", { ns: "common" }),
      render: (a) => (
        <div className="flexCenter gap8">
          <TableActionButton icon={Eye} label={t("action.viewDetails", { ns: "common" })}
            loading={a.id == actionLoading} onClick={() => handleViewDetails(a)} />
          <TableActionButton icon={Check} variant="success" label={t("assigned.accept")}
            loading={loadingAction === `accepted-${a.id}`} onClick={() => handelAcceptOrReject(a.id, "accepted")} />
          <TableActionButton icon={X} variant="danger" label={t("assigned.reject")}
            loading={loadingAction === `rejected-${a.id}`} onClick={() => handelAcceptOrReject(a.id, "rejected")} />
        </div>
      ),
    },
  ];

  return (
    <div className={layout.stack} data-page-scroll="">
      {loading ? <Loading /> : <>
        <Table columns={columns} rows={rows} emptyText={t("assigned.empty")} />

        {/* {modal?.type === "schedule" && applicant && (
              <ScheduleInterviewModal applicant={applicant} onClose={closeModal} />
            )} */}

        {modal?.type === "details" && applicant && (
          <ApplicantDetailsModal
            // applicant={modal.applicant}
            applicant={applicant}
            extraDetails={<ApplicantAnswers key={applicant.id} applicationId={applicant.id} />}
            onClose={closeModal}
            // onAssign={() => open("assign", modal.applicant)}
            // onSchedule={() => open("schedule", modal.applicant)}
            // onAssign={() => openModal("assign")}
            onSchedule={() => openModal("schedule")}
          />
        )}
      </>}
    </div>
  );
}
