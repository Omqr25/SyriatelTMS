import api from "../axios";

export const getMyInterview = async () => {
  const response = await api.get("application/trainer/interview");
  return response.data;
};

export const SetInterviewResult = async (id, formData, language) => {
  const response = await api.patch(
    `application/trainer/${id}/interview/result`,
    formData,
    { headers: { "Accept-Language": language } },
  );
  return response.data;
};

export const getMyTraineesApi = async () => {
  const response = await api.get("trainee/trainer/roster");
  return response.data;
};

const planScope = cycleId => ({ params: { training_program_id: cycleId } });

export const createProgramApi = async (data) => {
  const body = {
    title: data.name,
    description: data.description,
    start_date: data.startDate,
    deadline: data.endDate,
    phases: data.phases,
  };
  const response = await api.post("program", body, planScope(data.cycleId));
  return response.data;
};

export const getMyProgramApi = async (config) => {
  const response = await api.get("program/ownedPrograms", config);
  return response.data;
};

export const getProgramApi = async (id, config) => {
  const response = await api.get(`program/${id}`, config);
  return response.data;
};

export const getTaskCandidatesApi = async (id, config) => {
  const path = id ? `program/${id}/task-candidates` : "program/task-candidates";
  const response = await api.get(path, config);
  return response.data;
};

export const updateProgramApi = async (id, data) => {
  const body = {
    title: data.name,
    description: data.description,
    start_date: data.startDate,
    deadline: data.endDate,
    phases: data.phases,
  };
  const response = await api.put(`program/${id}`, body, planScope(data.cycleId));
  return response.data;
};

export const deleteProgramApi = async (id, cycleId) => {
  const response = await api.delete(`program/${id}`, planScope(cycleId));
  return response.data;
};

export const createTaskApi = async (phaseId, data) => {
  const response = await api.post(`task/${phaseId}/tasks`, data);
  return response.data;
};

export const getTaskApi = async (taskId) => {
  const response = await api.get(`task/tasks/${taskId}`);
  return response.data;
};

export const createFeedbackApi = async (taskId, body) => {
  const response = await api.post(`task/tasks/${taskId}/feedback`, body);
  return response.data;
};

export const deleteTaskApi = async (taskId) => {
  const response = await api.delete(`task/tasks/${taskId}`);
  return response.data;
};

export const updateTaskApi = async (taskId, body) => {
  const response = await api.put(`task/tasks/${taskId}`, body);
  return response.data;
};

export const getTraineeEvaluationsApi = async (id) => {
  const response = await api.get(`evaluation/trainee/${id}`);
  return response.data;
};

const evaluationLanguage = (locale) => ({ "Accept-Language": locale ?? "en" });

export const getEvaluationFormApi = async (id, isReevaluation, locale, signal) => {
  const subject = isReevaluation ? "reevaluation_requests" : "trainee";
  const response = await api.get(`evaluation/${subject}/${id}/form`, { headers: evaluationLanguage(locale), signal });
  return response.data;
};

export const createEvaluationApi = async (id, body, locale) => {
  const response = await api.post(`evaluation/trainee/${id}`, body, { headers: evaluationLanguage(locale) });
  return response.data;
};

export const getDashboardDataSupervisorApi = async (signal) => {
  const response = await api.get("dashboard/trainer", { signal });
  return response.data;
};

export const getSupervisorEvaluationRosterApi = async (locale, signal) =>
  (await api.get("evaluation/trainer/roster", { headers: evaluationLanguage(locale), signal })).data;

export const getReevaluationRequestsApi = async (locale) => {
  const response = await api.get("evaluation/trainer/reevaluation_requests", { headers: evaluationLanguage(locale) });
  return response.data;
};

export const rejectReevaluationApi = async (id, reason, locale) => {
  const response = await api.patch(
    `evaluation/reevaluation_requests/${id}/decision`,
    { decision: "rejected", decision_note: reason },
    { headers: evaluationLanguage(locale) },
  );
  return response.data;
};

export const createReEvaluationApi = async (id, body, locale) => {
  const response = await api.patch(
    `evaluation/reevaluation_requests/${id}/decision`,
    { ...body, decision: "accepted" },
    { headers: evaluationLanguage(locale) },
  );
  return response.data;
};

export const sendAnnouncementsSupervisorApi = async (body) => {
  const response = await api.post("announcement/trainerSendAnnouncement", body);
  return response.data;
};

export const getAllAnnouncementsSupervisorApi = async () => {
  const response = await api.get("announcement/getSentByMe");
  return response.data;
};
