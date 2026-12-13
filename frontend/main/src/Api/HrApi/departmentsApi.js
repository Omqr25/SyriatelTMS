import api from "../axios";

export const getDepartmentsApi = async (signal) => {
  const response = await api.get("/department", { signal });
  return response.data;
};


export const createDepartmentsApi = async (formData) => {
  const response = await api.post("/department",formData);


  return response.data;
};



