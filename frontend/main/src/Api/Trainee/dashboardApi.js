import api from "../axios";

export const getDahshboard = async () => {
    const response = await api.get("dashboard/trainee");
    return response.data

}