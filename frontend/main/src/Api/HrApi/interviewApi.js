
import api from "../axios";

export const createInterviewApi = async (applicationId, data) => {
  const response = await api.post(`application/${applicationId}/interview`, data);
  return response.data;
};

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
