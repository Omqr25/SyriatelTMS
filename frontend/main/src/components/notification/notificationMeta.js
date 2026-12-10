import {
  Award,
  Bell,
  CalendarClock,
  CalendarRange,
  ClipboardCheck,
  ClipboardList,
  FileCheck2,
  Megaphone,
  Sparkles,
  Users,
} from "lucide-react";
import { traineeSurveyPath, traineeSurveysPath } from "../../features/surveys/surveyPresentation";

const SURVEY_TYPES = ["survey_published", "survey_reminder", "survey_closing_soon"];

const DESTINATIONS = {
  HR: {
    evaluation_completed: "/hr/evaluations",
    training_program_registration_reminder: "/hr/registration",
  },
  SUPERVISOR: {
    application_assigned: "/supervisor/assigned-requests",
    "training_program.dates_changed": "/supervisor/programs",
    interview: "/supervisor/interviews",
    reevaluation_request_created: "/supervisor/re-evaluations",
    vacation_request_created: "/supervisor/attendance?tab=leave",
  },
  TRAINEE: {
    evaluation_completed: "/trainee/evaluation",
    reevaluation_completed: "/trainee/evaluation",
    vacation_request_decided: "/trainee/attendance?tab=leave",
    "training_program.dates_changed": "/trainee/training-programs",
    announcement: "/trainee/announcements",
  },
};

export const ACTIONABLE_TYPES = [
  "task_assigned",
  "task_evidence_submitted",
  "task_feedback_added",
  "application_assigned",
  "interview",
  "interview_evaluated",
  "reevaluation_request_created",
  "vacation_request_created",
  "vacation_request_decided",
  ...SURVEY_TYPES,
];

const ACTIONABLE_TYPE_SET = new Set(ACTIONABLE_TYPES);

const DEFAULT_META = { category: "general", tone: "red", Icon: Bell };

const NOTIFICATION_META_MAP = {
  task_assigned: { category: "task", tone: "blue", Icon: ClipboardCheck },
  task_evidence_submitted: { category: "task", tone: "blue", Icon: FileCheck2 },
  task_feedback_added: { category: "task", tone: "blue", Icon: ClipboardCheck },
  vacation_request_created: { category: "leave", tone: "amber", Icon: CalendarClock },
  vacation_request_decided: { category: "leave", tone: "amber", Icon: CalendarClock },
  training_program_registration_reminder: { category: "program", tone: "amber", Icon: CalendarRange },
  "training_program.dates_changed": { category: "program", tone: "amber", Icon: CalendarRange },
  evaluation_completed: { category: "evaluation", tone: "green", Icon: Award },
  reevaluation_completed: { category: "evaluation", tone: "green", Icon: Award },
  matching_allocation_completed: { category: "evaluation", tone: "green", Icon: Sparkles },
  reevaluation_request_created: { category: "evaluation", tone: "red", Icon: Award },
  application_assigned: { category: "interview", tone: "blue", Icon: Users },
  interview: { category: "interview", tone: "blue", Icon: Users },
  interview_evaluated: { category: "interview", tone: "blue", Icon: FileCheck2 },
  announcement: { category: "announcement", tone: "purple", Icon: Megaphone },
  survey_published: { category: "announcement", tone: "purple", Icon: ClipboardList },
  survey_reminder: { category: "announcement", tone: "purple", Icon: ClipboardList },
  survey_closing_soon: { category: "announcement", tone: "amber", Icon: CalendarClock },
};

const RELATIVE_UNITS = [
  { maxMs: 3_600_000, divisor: 60_000, unit: "minute" },
  { maxMs: 86_400_000, divisor: 3_600_000, unit: "hour" },
  { maxMs: 604_800_000, divisor: 86_400_000, unit: "day" },
  { maxMs: 2_592_000_000, divisor: 604_800_000, unit: "week" },
  { maxMs: 31_536_000_000, divisor: 2_592_000_000, unit: "month" },
  { maxMs: Infinity, divisor: 31_536_000_000, unit: "year" },
];

function positiveId(value) {
  const id = typeof value === "string" && /^\d+$/.test(value) ? Number(value) : value;
  return Number.isSafeInteger(id) && id > 0 ? id : null;
}

function parseValidDate(value) {
  if (value === null || value === undefined || value === "") {
    return null;
  }
  if (typeof value !== "string" && typeof value !== "number" && !(value instanceof Date)) {
    return null;
  }
  const parsed = value instanceof Date ? new Date(value.getTime()) : new Date(value);
  return Number.isNaN(parsed.getTime()) ? null : parsed;
}

/**
 * Resolves the route path for a notification based on user role and metadata.
 */
export function destination(notification, role) {
  if (!notification) return undefined;
  const inbox = { HR: "hr", SUPERVISOR: "supervisor", TRAINEE: "trainee" }[role];
  const id = positiveId(notification.id);
  if (inbox && id && notification.destination_path === `/${inbox}/notification/${id}`) {
    return notification.destination_path;
  }

  if (role === "TRAINEE" && SURVEY_TYPES.includes(notification.type)) {
    return traineeSurveyPath(notification.metadata?.survey_id) ?? traineeSurveysPath;
  }

  if (role === "HR" && notification.type === "interview_evaluated") {
    const interview = positiveId(notification.metadata?.interview_id);
    const program = positiveId(notification.metadata?.training_program_id);
    const url = new URLSearchParams();
    if (interview) url.set("feedback", interview);
    if (program) url.set("training_program_id", program);
    return url.size ? `/hr/interviews?${url}` : "/hr/interviews";
  }
  if (role === "HR" && notification.type === "matching_allocation_completed") {
    const program = positiveId(notification.metadata?.program_id);
    const run = positiveId(notification.metadata?.run_id);
    if (program && run) return `/hr/placements?program=${program}&run=${run}`;
  }

  const leave = positiveId(notification.metadata?.vacation_request_id);
  if (leave && ((role === "SUPERVISOR" && notification.type === "vacation_request_created") ||
    (role === "TRAINEE" && notification.type === "vacation_request_decided"))) {
    return `/${inbox}/attendance?tab=leave&request=${leave}`;
  }
  const request = positiveId(notification.metadata?.reevaluation_request_id);
  if (role === "SUPERVISOR" && request && notification.type === "reevaluation_request_created") {
    return `/supervisor/evaluations?tab=reevaluation&request=${request}`;
  }

  if (role === "SUPERVISOR" && notification.type === "application_assigned") {
    const application = positiveId(notification.metadata?.application_id);
    if (application) return `/supervisor/assigned-requests?record=${application}`;
  }
  if (role === "SUPERVISOR" && notification.type === "interview") {
    const interview = positiveId(notification.metadata?.interview_id);
    if (interview) return `/supervisor/interviews?record=${interview}`;
  }

  const taskId = positiveId(notification.metadata?.task_id);
  if (taskId) {
    if (role === "SUPERVISOR" && notification.type === "task_evidence_submitted") {
      return `/supervisor/tasks/details/${taskId}`;
    }
    if (role === "TRAINEE" && ["task_assigned", "task_feedback_added"].includes(notification.type)) {
      return `/trainee/tasks/details/${taskId}`;
    }
  }
  return DESTINATIONS[role]?.[notification.type];
}

/**
 * Checks whether a notification type belongs to the actionable tasks/leave/evaluation set.
 */
export function isActionableType(type) {
  return typeof type === "string" && ACTIONABLE_TYPE_SET.has(type);
}

/**
 * Maps a notification type to its category, design tone, and Lucide icon component.
 */
export function getNotificationMeta(type) {
  if (typeof type === "string" && Object.prototype.hasOwnProperty.call(NOTIFICATION_META_MAP, type)) {
    return NOTIFICATION_META_MAP[type];
  }
  return DEFAULT_META;
}

/**
 * Groups a timestamp into 'today', 'yesterday', or 'earlier' using local calendar days.
 */
export function getDateGroup(dateValue, now = new Date()) {
  const date = parseValidDate(dateValue);
  if (!date) return "earlier";

  const reference = parseValidDate(now) ?? new Date();
  const startOfToday = new Date(reference.getFullYear(), reference.getMonth(), reference.getDate()).getTime();
  const startOfYesterday = new Date(reference.getFullYear(), reference.getMonth(), reference.getDate() - 1).getTime();
  const startOfTarget = new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();

  if (startOfTarget === startOfToday) return "today";
  if (startOfTarget === startOfYesterday) return "yesterday";
  return "earlier";
}

/**
 * Formats a notification timestamp into safe { relative, exact } strings for ar or en locales.
 */
export function formatNotificationTime(dateValue, language, justNowLabel = "") {
  const date = parseValidDate(dateValue);
  if (!date) {
    return { relative: "", exact: "" };
  }

  const locale = typeof language === "string" && language.toLowerCase().startsWith("ar") ? "ar" : "en";

  let exact = "";
  try {
    exact = new Intl.DateTimeFormat(locale, {
      year: "numeric",
      month: "short",
      day: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    }).format(date);
  } catch {
    exact = date.toLocaleString(locale);
  }

  const diffMs = date.getTime() - Date.now();
  const absMs = Math.abs(diffMs);

  let relative = "";
  if (absMs < 60_000 && typeof justNowLabel === "string" && justNowLabel.length > 0) {
    relative = justNowLabel;
  } else {
    try {
      const rtf = new Intl.RelativeTimeFormat(locale, { numeric: "auto" });
      if (absMs < 60_000) {
        const seconds = Math.trunc(diffMs / 1000) || 0;
        relative = rtf.format(seconds, "second");
      } else {
        const bucket = RELATIVE_UNITS.find(({ maxMs }) => absMs < maxMs);
        relative = rtf.format(Math.trunc(diffMs / bucket.divisor), bucket.unit);
      }
    } catch {
      relative = exact;
    }
  }

  return { relative, exact };
}
