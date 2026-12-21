import api from "../axios";

const matchingPath = (program) => `/training-programs/${program}/matching`;
const positionsPath = (program) => `${matchingPath(program)}/positions`;
const languageHeader = (language) => ({ headers: { "Accept-Language": language } });

export async function getMatchingRuns(program, signal) {
  return (await api.get(`${matchingPath(program)}/runs`, { signal })).data.data;
}

export async function getMatchingRun(program, run, page, signal) {
  return (await api.get(`${matchingPath(program)}/runs/${run}`, { signal, params: { page } })).data.data;
}

export async function generatePlacements(program, language) {
  return (await api.post(`${matchingPath(program)}/runs`, {}, languageHeader(language))).data.data;
}

export async function getMatchingPositions(program, signal) {
  return (await api.get(positionsPath(program), { signal })).data.data;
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
