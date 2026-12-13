
import api from "../axios";

export const getAllAssignApi = async () => {

  const response = await api.get("hr/current/assigned-applications");

  return response.data;
};
