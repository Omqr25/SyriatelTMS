import api from "../axios";
export const getAllTraineesApi = async (params = {}) => {
  const response = await api.get("/hr/current/trainees", { params });
  return response.data;
};

export const activeTraineeAccountApi = async (id, language, choices) => {
  const response = await api.post(`application/${id}/activate`, choices, {
    headers: { "Accept-Language": language },
  });
  return response.data;
};

export const fireTraineeApi = async (id, reason) => {
  const response = await api.post(`trainee/fire/${id}`, { reason });
  return response.data;
};

export async function getPlacement(id, signal) {
  return (await api.get(`application/${id}/placement`, { signal })).data.data;
}

export async function updatePlacement(id, data) {
  return (await api.put(`application/${id}/placement`, data)).data.data;
}
