const STATUSES = {
  pending: "blue",
  draft: "amber",
  submitted: "green",
  closed: "neutral",
  archived: "neutral",
  excluded: "neutral",
  open: "blue",
};

export const traineeSurveysPath = "/trainee/surveys";

export function isTraineeSurveyDetailPath(path) {
  return typeof path === "string" && /^\/trainee\/surveys\/[1-9]\d*\/?$/.test(path);
}

export function traineeSurveyPath(id) {
  if ((typeof id !== "number" && typeof id !== "string") || !/^[1-9]\d*$/.test(id)) return undefined;
  const numericId = Number(id);
  return Number.isSafeInteger(numericId) ? `${traineeSurveysPath}/${numericId}` : undefined;
}

export function surveyTimeFormatter(locale) {
  return new Intl.DateTimeFormat(locale, {
    dateStyle: "medium",
    timeStyle: "short",
    timeZone: "Asia/Damascus",
  });
}

export function effectiveSurveyStatus(survey, now = Date.now()) {
  if (survey.participation_status === "submitted" || survey.submitted_at) return "submitted";
  if (survey.status === "open" && Date.parse(survey.closes_at) <= now) return "closed";
  if (survey.status !== "open") return survey.status;
  return survey.participation_status ?? survey.status;
}

export function statusTone(status) {
  return STATUSES[status] ?? "neutral";
}
