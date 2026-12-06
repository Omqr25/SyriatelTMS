import { Link } from "react-router-dom";
import { Building2, FileCheck2, UserRound } from "lucide-react";
import { useTranslation } from "react-i18next";
import TaskCard from "../../../../components/ui/TaskCard";
import { taskStatusKey } from "../../../../features/taskStatus";

export default function TrainingProgramTaskCard({ task, available }) {
  const { t } = useTranslation();
  if (!task) return null;

  const late = task.deadline_iso && new Date(task.deadline_iso) <= new Date() &&
    ["pending", "in progress", "need fix"].includes(task.status);
  const status = late ? "overdue" : task.status?.trim().toLowerCase();
  const key = status === "draft" ? "UNKNOWN" : taskStatusKey(status);

  return <TaskCard as={Link} interactive={available}
    to={available ? `/trainee/tasks/details/${task.id}` : "#"}
    aria-label={`${t("task.viewDetails")}: ${task.name}`}
    title={task.name} description={task.description || t("task.noDescription")}
    deadline={`${t("task.deadline")}: ${task.deadline?.split(" ")[0] || "—"}`}
    status={status} statusLabel={t(`task.status.${key}`, { defaultValue: task.status || t("task.status.UNKNOWN") })}
    attachmentCount={task.attachments?.length ?? 0} attachmentLabel={t("task.attachments")}
    footer={<span><FileCheck2 size={15} aria-hidden="true" />
      {t(task.is_mine ? "taskWorkspace:myTask" : "taskWorkspace:teamTask")}
    </span>}>
    <span><UserRound size={16} aria-hidden="true" />{task.trainee?.name || t("task.unknownTrainee")}</span>
    <span><Building2 size={16} aria-hidden="true" />{task.trainee?.department?.name || t("task.unknownDepartment")}</span>
  </TaskCard>;
}
