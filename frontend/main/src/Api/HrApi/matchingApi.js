import api from "../axios";

const matchingPath = (program) => `/training-programs/${program}/matching`;
const positionsPath = (program) => `${matchingPath(program)}/positions`;
const languageHeader = (language) => ({ headers: { "Accept-Language": language } });

export async function getMatchingRuns(program, signal) {
  return (await api.get(`${matchingPath(program)}/runs`, { signal })).data.data;
}

export async function getMatchingRun(program, run, page, signal, sorting) {
  return (await api.get(`${matchingPath(program)}/runs/${run}`, { signal, params: { page, ...sorting } })).data.data;
}

export async function generatePlacements(program, language) {
  return (await api.post(`${matchingPath(program)}/runs`, {}, languageHeader(language))).data.data;
}

export async function getMatchingPositions(program, signal) {
  return (await api.get(positionsPath(program), { signal })).data.data;
}

export async function getPositionApplicants(program, position, signal) {
  return (await api.get(`${positionsPath(program)}/${position}/applicants`, { signal })).data.data;
}

export async function saveMatchingPosition(program, position, fields, language) {
  const request = position
    ? api.patch(`${positionsPath(program)}/${position}`, fields, languageHeader(language))
    : api.post(positionsPath(program), fields, languageHeader(language));
  return (await request).data.data;
}

export async function retryPositionEmbedding(program, position, language) {
  await api.post(`${positionsPath(program)}/${position}/retry`, {}, languageHeader(language));
}

export async function deleteMatchingPosition(program, position, language) {
  await api.delete(`${positionsPath(program)}/${position}`, languageHeader(language));
}

export async function savePlacementLock(program, application, position, language, override) {
  await api.put(`${matchingPath(program)}/locks/${application}`, { position_id: position, ...override }, languageHeader(language));
}

export async function removePlacementLock(program, application, language) {
  await api.delete(`${matchingPath(program)}/locks/${application}`, languageHeader(language));
}

export async function searchMatchingReviews(program, filters, signal) {
  // Keep applicant search terms out of URLs and access logs.
  return (await api.post(`${matchingPath(program)}/reviews/search`, filters, { signal })).data.data;
}

export async function assessMatching(program) {
  return (await api.post(`${matchingPath(program)}/assessments`, {})).data.data;
}

export async function getMatchingReview(program, id, signal) {
  return (await api.get(`${matchingPath(program)}/reviews/${id}`, { signal })).data.data;
}

export async function decideMatchingReview(program, { id, fingerprint, version }, action, reason) {
  return (await api.post(`${matchingPath(program)}/reviews/${id}/${action}`, { fingerprint, version, reason })).data.data;
}

export async function getMatchingSuggestions(program, id, signal) {
  return (await api.get(`${matchingPath(program)}/reviews/${id}/suggestions`, { signal, timeout: 6000 })).data.data;
}

export async function getMatchingTerminology(program, signal) {
  const { data } = (await api.get(`${matchingPath(program)}/terminology`, { signal })).data;
  if (!data?.registry_version || ![data.concepts, data.pending, data.history, data.exceptions].every(Array.isArray)) {
    throw new Error("Invalid terminology catalog");
  }
  return data;
}

export async function changeMatchingTerminology(program, change) {
  const { data } = (await api.post(`${matchingPath(program)}/terminology`, change)).data;
  if (change.action === "preview" && (!data?.confirmation || !Array.isArray(data.changes) || data.collisions !== 0)) {
    throw new Error("Invalid terminology preview");
  }
  return data;
}

export async function downloadMatchingTerminology(program, revision) {
  const response = await api.get(`${matchingPath(program)}/terminology`, { params: { revision } });
  const snapshot = response.data.data;
  if (snapshot?.version !== revision || !Array.isArray(snapshot.concepts)) throw new Error("Invalid snapshot");
  const file = new Blob([JSON.stringify(snapshot, null, 2)], { type: "application/json" });
  const link = document.createElement("a");
  link.href = URL.createObjectURL(file);
  link.download = `terminology-${revision}.json`;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}

const definitions = "/position-definitions";

export async function getPositionDefinitions(department, signal) {
  return (await api.get(definitions, { params: { department_id: department }, signal })).data.data;
}

export async function saveDefinition(row, fields, language) {
  const request = row
    ? api.patch(`${definitions}/${row.id}`, { ...fields, expected_revision: row.revision }, languageHeader(language))
    : api.post(definitions, fields, languageHeader(language));
  return (await request).data.data;
}

export async function archiveDefinition(row, language) {
  await api.post(`${definitions}/${row.id}/archive`, { expected_revision: row.revision }, languageHeader(language));
}

export async function previewPosition(program, position, language) {
  return (await api.get(`${positionsPath(program)}/${position}/sync`, languageHeader(language))).data.data;
}

export async function syncPosition(program, position, confirmation, language) {
  await api.post(`${positionsPath(program)}/${position}/sync`, { confirmation }, languageHeader(language));
}

export async function getApplicantRecommendations(program, application, signal) {
  return (await api.get(`${matchingPath(program)}/recommendations/${application}`, { signal })).data.data;
}
