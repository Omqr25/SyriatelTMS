import api from "../axios";

export const getSupervisorsApi = async () => {
  const response = await api.get("/trainer");

  return response.data;
};

export const createSupervisorsApi = async (formData) => {
  const response = await api.post("/trainer",formData);

  return response.data;
};



