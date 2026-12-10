
import api from "../axios";

export const getAllAssignApi = async () => {

  const response = await api.get("hr/current/assigned-applications");

  // console.log(response.data)
  return response.data;
};
