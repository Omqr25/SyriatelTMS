import api from "../axios";
export const getAllTraineesApi = async (params = {}) => {
  try {
    const response = await api.get("/hr/current/trainees", { params });
    return response.data;
  } catch (error) {
    console.error("API Error:", error);
    throw error;
  }
};

export const activeTraineeAccountApi = async (id, language) => {
  const response = await api.get(`application/activateTrainee/${id}`, {
    headers: { "Accept-Language": language },
  });
  return response.data;
};

export const fireTraineeApi = async (id, reason) => {
  const response = await api.post(`trainee/fire/${id}`, { reason });
  console.log(response.data);
  return response.data;
};
