import api from "../../../Api/axios";

const path = "/hr/surveys";
const programContext = (id) => id ? { headers: { "X-Training-Program": id } } : {};
const options = (language, config) => ({ ...config, headers: { ...config?.headers, "Accept-Language": language } });

export async function listSurveys(params, signal) {
  return (await api.get("/hr/current/surveys", { params, signal })).data;
}

export async function listSurveyHistory(params, signal) {
  return (await api.get(`${path}/history`, { params, signal })).data;
}

export async function getSurvey(id, signal, programId) {
  return (await api.get(`${path}/${id}`, { signal, ...programContext(programId) })).data.data;
}

export async function previewSurveyHistory(id, signal) {
  return (await api.get(`${path}/history/${id}`, { signal })).data.data;
}

export async function countEligibleSurveyTrainees(params, signal) {
  return (await api.get(`${path}/eligible-count`, { params, signal })).data.data.eligible_count;
}

export async function saveSurvey(id, fields, language) {
  const response = id == null
    ? await api.post(path, fields, options(language))
    : await api.put(`${path}/${id}`, fields, options(language));
  return response.data.data;
}

export async function surveyAction(id, action, fields, language) {
  const surveyPath = `${path}/${id}`;
  if (action === "delete") {
    await api.delete(surveyPath, options(language, { data: fields }));
    return null;
  }

  const response = action === "deadline"
    ? await api.patch(`${surveyPath}/deadline`, fields, options(language))
    : await api.post(`${surveyPath}/${action}`, fields, options(language, action === "clone"
      ? { headers: { "X-Training-Program": fields.training_program_id } } : undefined));
  return response.data.data;
}

export async function getSurveyAnalytics(id, signal, departmentId, programId) {
  return (await api.get(`${path}/${id}/analytics`, { signal, ...programContext(programId), params: { department_id: departmentId || undefined } })).data.data;
}

export async function listSurveyResponses(id, page, signal, departmentId, programId) {
  return (await api.get(`${path}/${id}/responses`, { params: { page, department_id: departmentId || undefined }, signal, ...programContext(programId) })).data;
}

export async function downloadSurveyExport(id, format, language, departmentId, programId) {
  const { data } = await api.get(`${path}/${id}/export`, options(language, {
    ...programContext(programId),
    params: { format, department_id: departmentId || undefined },
    responseType: "blob",
  }));
  const url = URL.createObjectURL(data);
  const link = document.createElement("a");
  link.href = url;
  link.download = `survey-${id}.${format}`;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}
