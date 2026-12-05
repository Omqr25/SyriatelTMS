
import api from "../axios";

export const createInterviewApi = async (applicationId, data, language) => {
  const response = await api.post(`application/${applicationId}/interview`, data, {
    headers: { "Accept-Language": language },
  });
  return response.data;
};

export const getAllInterviewApi = async () => {
  const response = await api.get("application/interviewApplications");
  return response.data;
};

export async function rescheduleInterviewApi(applicationId, interviewId, data, language) {
  const response = await api.patch(`application/${applicationId}/interview/${interviewId}`, data, {
    headers: { "Accept-Language": language },
  });
  return response.data;
}

export async function cancelInterviewApi(applicationId, interviewId, version, language) {
  const response = await api.patch(`application/${applicationId}/interview/${interviewId}/cancel`, {
    schedule_version: version,
  }, { headers: { "Accept-Language": language } });
  return response.data;
}

export async function getInterviewFeedback(id, signal, language) {
  const response = await api.get(`application/interviews/${id}/feedback`, {
    signal,
    headers: { "Accept-Language": language },
  });
  return response.data.data;
}
