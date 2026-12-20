import { Link } from "react-router-dom";
import {
  CalendarDays,
  UserRound,
  Building2,
  Paperclip,
  ArrowRight,
} from "lucide-react";

import { useTranslation } from "react-i18next";
import styles from "./TrainingProgramTaskCard.module.css";

export default function TrainingProgramTaskCard({ task }) {
  const { t } = useTranslation();
  if (!task) return null;

  const statusMap = {
    pending: "PENDING",
    "in progress": "IN_PROGRESS",
    completed: "COMPLETED",
    cancelled: "CANCELLED",
    "for review": "FOR_REVIEW",
    "need fix": "NEED_FIX",
    overdue: "OVERDUE",
  };

  const late =
    !task.historical &&
    task.deadline_iso &&
    new Date(task.deadline_iso) <= new Date() &&
    ["pending", "in progress", "need fix"].includes(task.status);
  const rawStatus = late ? "overdue" : task?.status?.trim().toLowerCase();
  const normalizedStatus = statusMap[rawStatus] || "UNKNOWN";

  return (
    <Link
      to={`/trainee/tasks/details/${task.id}`}
      className={styles.card}
      aria-label={`${t("task.viewDetails")}: ${task.name}`}
    >
      <div className={styles.header}>
        <h4 className={styles.title}><bdi>{task.name}</bdi></h4>
        <span className={`${styles.status} ${styles[`status_${normalizedStatus}`]}`}>
          {t(`task.status.${normalizedStatus}`, {
            defaultValue: task.status || t("task.status.UNKNOWN"),
          })}
        </span>
        <ArrowRight size={18} className={styles.arrow} aria-hidden="true" />
      </div>
      {task.description && <p className={styles.description}><bdi>{task.description}</bdi></p>}
      <ul className={styles.info}>
        <li>
          <CalendarDays size={16} aria-hidden="true" />
          <span>{t("task.deadline")}: <bdi>{task.deadline?.split(" ")[0] || "—"}</bdi></span>
        </li>
        {task.trainee?.name && <li>
          <UserRound size={16} aria-hidden="true" />
          <bdi>{task.trainee.name}</bdi>
        </li>}
        {task.trainee?.department?.name && <li>
          <Building2 size={16} aria-hidden="true" />
          <bdi>{task.trainee.department.name}</bdi>
        </li>}
        {task.attachments?.length > 0 && <li>
          <Paperclip size={16} aria-hidden="true" />
          <span>{t("task.attachments")}: <bdi>{task.attachments.length}</bdi></span>
        </li>}
      </ul>
    </Link>
  );
}
