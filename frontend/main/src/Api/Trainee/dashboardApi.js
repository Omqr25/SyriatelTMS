import api from "../axios";

export const getDahshboard = async (config) => {
    const response = await api.get("dashboard/trainee", config);
    return response.data

}