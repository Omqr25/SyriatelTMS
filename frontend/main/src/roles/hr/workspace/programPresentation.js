export function programPhase(program) {
  return program.completion_at && new Date(program.completion_at) <= new Date()
    ? "completed"
    : program.lifecycle_phase ?? program.phase;
}

export function isRecruitingProgram(program) {
  return !program.is_draft && !program.archived_at && !program.administratively_archived_at
    && ["registration_open", "registration_closed", "in_progress"].includes(programPhase(program));
}

export function isHistoricalProgram(program, phase = programPhase(program)) {
  return Boolean(phase === "completed" || program.administratively_archived_at
    || (program.archived_at && !program.is_draft));
}

export function formatProgramDate(formatter, value) {
  const date = Date.parse(`${value}T12:00:00+03:00`);
  return Number.isNaN(date) ? "—" : formatter.format(date);
}
