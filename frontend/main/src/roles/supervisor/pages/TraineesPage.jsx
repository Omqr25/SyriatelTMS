import layout from "../../../components/layout/PageLayout.module.css";
import { useTranslation } from "react-i18next";
import PaginatedTable from "../../../components/ui/PaginatedTable";
import styles from "./Pages.module.css";

import Loading from "../../../components/ui/Loading";
import { useEffect } from "react";
import useAssigned from "../../../hooks/SupervisorHooks/useassigned";
export default function TraineesPage() {
  const { t } = useTranslation("hr");

  const { myTrainees, loading, getMyTrainees } = useAssigned();

  useEffect(() => {
    getMyTrainees();
  }, [getMyTrainees]);
  const columns = [
    {
      key: "id",
      align: "center",
      compact: true,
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
  ];

  return (
    <div className={layout.stack} data-page-scroll="">
      {loading ? <Loading /> : <PaginatedTable columns={columns} rows={myTrainees} emptyText={t("trainees.empty")} />}
    </div>
  );
}
