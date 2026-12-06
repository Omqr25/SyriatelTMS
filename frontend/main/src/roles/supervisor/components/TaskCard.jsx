import { Link } from "react-router-dom";
import { UserRound } from "lucide-react";
import { useTranslation } from "react-i18next";
import SharedTaskCard from "../../../components/ui/TaskCard";
import { taskStatusKey } from "../../../features/taskStatus";

export default function TaskCard({ task, returnTo, showAssignee = true }) {
  const { t, i18n } = useTranslation();
  if (!task) return null;

  const status = task.status?.trim().toLowerCase();
  const key = taskStatusKey(status);
  const label = key === "DRAFT" ? t("supervisorTask:draft")
    : key === "PENDING" ? t("taskWorkspace:statuses.pending")
      : t(`task.status.${key}`, { defaultValue: task.status || t("task.status.UNKNOWN") });
  const date = task.deadline_iso || task.deadline;
  const parsed = new Date(date);
  const formatted = !date ? t("task.noDeadline") : Number.isNaN(parsed.getTime()) ? date
    : new Intl.DateTimeFormat(i18n.language, { year: "numeric", month: "short", day: "numeric" }).format(parsed);

  return <SharedTaskCard as={Link} interactive
    to={`/supervisor/tasks/details/${task.id}`} state={returnTo ? { returnTo } : undefined}
    aria-label={`${t("task.viewDetails")}: ${task.name}`}
    title={task.name} description={task.description || t("task.noDescription")}
    status={status} statusLabel={label} deadline={`${t("task.deadline")}: ${formatted}`}
    attachmentCount={task.attachments?.length ?? 0} attachmentLabel={t("task.attachments")}>
    {showAssignee && task.trainee && <span><UserRound size={16} aria-hidden="true" />{task.trainee.name}</span>}
  </SharedTaskCard>;
}
