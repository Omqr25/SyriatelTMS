import api from "../axios";

export const getDashboardDataApi = async () => {
  const response = await api.get("dashboard/hr");
  console.log(response.data)
  return response.data;
};

export const getAllEvaluationApi = async () => {
  const response = await api.get("evaluation/allEvaluations");
  console.log(response.data)
  return response.data;
};


export const getAllAnnouncementsApi = async () => {
  const response = await api.get("announcement/getSentByMe");
  return response.data;
};


export const sendAnnouncementsApi = async (body) => {
  const response = await api.post("announcement/hrSendAnnouncement", body);
  return response.data;
};


export const getReportApi = async (programId, signal) => {
  const response = await api.get("reports/training_cycle", {
    signal,
    headers: programId == null ? undefined : { "X-Training-Program": String(programId) },
  });
  const data = response?.data?.data ?? response?.data ?? response;
  return data;
};

export const updateAnnouncementApi = async (id, body) => {
  const response = await api.put(`announcement/${id}`, body);
  return response.data;
};

export const deleteAnnouncementApi = async (id) => {
  const response = await api.delete(`announcement/${id}`);
  return response.data;
};
