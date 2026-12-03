
import api from "../axios";

export const createInterviewApi = async (applicationId, data, language) => {
  const response = await api.post(`application/${applicationId}/interview`, data, {
    headers: { "Accept-Language": language },
  });
  return response.data;
};

export async function getInterviewAvailability(applicationId, params, signal, language) {
  const response = await api.get(`application/${applicationId}/interview/availability`, {
    params, signal, headers: { "Accept-Language": language },
  });
  return response.data.data;
}

export const getAllInterviewApi = async () => {
  const response = await api.get("application/interviewApplications");
  return response.data;
};

export async function getInterviewFeedback(id, signal, language) {
  const response = await api.get(`application/interviews/${id}/feedback`, {
    signal,
    headers: { "Accept-Language": language },
  });
  return response.data.data;
}
