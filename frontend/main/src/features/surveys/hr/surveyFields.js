export const surveyStatuses = ["draft", "scheduled", "open", "closed", "archived"];
export const surveyQuestionTypes = ["text", "number", "single_choice", "multiple_choice"];

export function isChoice(type) {
  return type === "single_choice" || type === "multiple_choice";
}

export function authoringFields(survey, nextKey) {
  return {
    training_program_id: String(survey?.training_program_id ?? ""),
    title: survey?.title ?? "",
    description: survey?.description ?? "",
    is_anonymous: Boolean(survey?.is_anonymous),
    include_completed_trainees: Boolean(survey?.include_completed_trainees),
    include_late_joiners: Boolean(survey?.include_late_joiners),
    duration_value: survey?.duration_value ?? 24,
    duration_unit: survey?.duration_unit ?? "h",
    questions: (survey?.questions ?? []).map((question) => ({
      ...question,
      key: nextKey(),
      options: (question.options ?? []).map((option) => ({ ...option, key: nextKey() })),
    })),
  };
}

export function authoringPayload(fields, revision) {
  return {
    ...fields,
    training_program_id: Number(fields.training_program_id),
    duration_value: Number(fields.duration_value),
    ...(revision == null ? {} : { expected_revision: revision }),
    questions: fields.questions.map((question) => ({
      id: question.id,
      prompt: question.prompt,
      type: question.type,
      helper_text: question.helper_text || null,
      required: question.required,
      max_length: question.type === "text" ? Number(question.max_length || 2000) : null,
      min_value: question.type === "number" ? question.min_value ?? null : null,
      max_value: question.type === "number" ? question.max_value ?? null : null,
      ui_variant: question.type === "number" ? question.ui_variant || null : null,
      options: isChoice(question.type) ? question.options.map(({ id, label }) => ({ id, label })) : [],
    })),
  };
}

export function moveItem(items, index, offset) {
  const result = [...items];
  [result[index], result[index + offset]] = [result[index + offset], result[index]];
  return result;
}

const damascusTimeZone = "Asia/Damascus";
const damascusWallClock = new Intl.DateTimeFormat("en-GB", {
  timeZone: damascusTimeZone,
  year: "numeric", month: "2-digit", day: "2-digit",
  hour: "2-digit", minute: "2-digit", hourCycle: "h23",
});

export function damascusDateTimeInput(date) {
  const parts = Object.fromEntries(damascusWallClock.formatToParts(date).map(({ type, value }) => [type, value]));
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export function fromDamascusWallTime(value) {
  if (!value) return undefined;
  const wallMillis = Date.parse(`${value}Z`);
  const zeroOffset = new Date(wallMillis);
  const localMillis = Date.parse(`${damascusDateTimeInput(zeroOffset)}Z`);
  return new Date(wallMillis - (localMillis - wallMillis)).toISOString();
}

export function formatSurveyDate(value, locale) {
  return new Intl.DateTimeFormat(locale, {
    dateStyle: "medium", timeStyle: "short", timeZone: damascusTimeZone,
  }).format(new Date(value));
}
