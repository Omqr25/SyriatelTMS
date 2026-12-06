import { ChevronDown } from "lucide-react";
import { useTranslation } from "react-i18next";
import Card from "../../components/ui/Card";
import Table from "../../components/ui/Table";
import styles from "./Evaluation.module.css";

export default function EvaluationHistory({ columns, rows, emptyText, requests = false }) {
  const { t } = useTranslation("evaluation");
  const historyColumns = [
    { key: "training_program_id", align: "center", compact: true, header: t("trainingProgramId"), render: (row) => row.training_program_id ?? "—" },
    ...columns,
  ];

  return (
    <Card as="details" className={styles.history}>
      <summary>{t(requests ? "previousRequests" : "previousEvaluations")} <ChevronDown size={16} aria-hidden="true" /></summary>
      <Table columns={historyColumns} rows={rows} emptyText={emptyText} />
    </Card>
  );
}
