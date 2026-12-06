const statusKeys = {
  draft: "DRAFT",
  pending: "PENDING",
  "in progress": "IN_PROGRESS",
  completed: "COMPLETED",
  cancelled: "CANCELLED",
  "for review": "FOR_REVIEW",
  "need fix": "NEED_FIX",
  overdue: "OVERDUE",
};

export function taskStatusKey(status) {
  return statusKeys[status] ?? "UNKNOWN";
}
