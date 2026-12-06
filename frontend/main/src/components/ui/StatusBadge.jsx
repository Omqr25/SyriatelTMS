import Badge from "./Badge";
import styles from "./Badge.module.css";

const tones = {
  matching: { queued: "blue", running: "blue", pending: "blue", completed: "green", failed: "red" },
  export: { ready: "green", queued: "blue", running: "blue", failed: "red", empty: "amber" },
  survey: { draft: "neutral", scheduled: "blue", open: "green", closed: "amber", archived: "neutral" },
  surveyParticipation: { pending: "blue", draft: "amber", submitted: "green", open: "blue" },
  scoreImport: { ready: "blue", replacement: "amber", applied: "green", unchanged: "neutral",
    duplicate: "neutral", replacement_skipped: "amber" },
  task: {
    completed: "green", accepted: "green", pending: "amber", "in progress": "blue",
    submitted: "blue", "for review": "blue", "need fix": "amber", "revision required": "amber",
    overdue: "red", rejected: "red", cancelled: "neutral", draft: "neutral",
  },
  applicant: {
    new: "blue", pending: "amber", assigned: "amber", qualified: "blue",
    interviewScheduled: "amber", "for interview": "amber", interviewed: "blue",
    accepted: "green", rejected: "red", active: "green", completed: "green", fired: "red", refreshing: "blue",
  },
  interview: { scheduled: "amber", completed: "green", accepted: "green" },
  registration: { registration_open: "green", in_progress: "blue", upcoming: "amber", completed: "green" },
  attendance: {
    absent: "red", excused: "green", unexcused: "red", pending: "amber",
    accepted: "green", rejected: "red", cancelled: "neutral", expired: "neutral",
  },
};

export default function StatusBadge({ domain, status, tone, children }) {
  const key = domain === "task" ? status?.replaceAll("_", " ") : status;
  const color = tone ?? tones[domain]?.[key] ?? (domain === "scoreImport" ? "red" : "neutral");
  return <Badge tone={color} className={styles.status}>{children}</Badge>;
}
