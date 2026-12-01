import { useTranslation } from "react-i18next";
import Table from "../../../components/ui/Table";
import styles from "./Pages.module.css";

import Button from "../../../components/ui/Button";
import { useNavigate } from "react-router-dom";
export default function Revaluation({ requests }) {
  const { t, i18n } = useTranslation("hr");

  const navigate = useNavigate();
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "short", timeStyle: "short", timeZone: "Asia/Damascus" });
  const columns = [
    {
      key: "id",
      header: t("trainees.traineeId"),
      render: (tr) => <span className={styles.id}>#{tr.trainee.id}</span>,
    },
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (tr) => <strong className={styles.strong}>{tr.trainee.name}</strong>,
    },
    {
      key: "status",
      header: t("label.status", { ns: "common" }),
      render: (tr) => tr.status === "pending" ? t("evaluation:pendingRequest") : tr.status,
    },
    {
      key: "reason",
      header: t("label.reason", { ns: "common" }),
      render: (tr) => tr.reason ?? "—",
    },
    {
      key: "created_at",
      header: t("evaluation:requestDate"),
      render: (tr) => tr.created_at
        ? <time dateTime={tr.created_at}>{date.format(new Date(tr.created_at))}</time>
        : "—",
    },
    {
      key: "score",
      header: t("evaluation.score", { ns: "hr" }),
      render: (tr) => tr?.evaluation?.score ?? "—",
    },
    {
      key: "action",
      header: t("label.actions", { ns: "common" }),
      render: (tr) => (
        <Button size="sm" onClick={() => navigate(`/supervisor/evaluations/re-evaluations/${tr.id}/evaluate`)}>
          {t("evaluation.viewAndREvaluation")}
        </Button>
      ),
    },
  ];

  return <Table columns={columns} rows={requests} emptyText={t("trainees.empty")} />;
}
