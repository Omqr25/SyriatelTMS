import api from "../axios";
import i18n from "../../i18n";

const language = () => ({ headers: { "Accept-Language": i18n.resolvedLanguage } });

export const getTraineeEvaluation = async () => {
    const response = await api.get("evaluation/me", language());
    return response.data
}

export const requestReEvaluation = async (formData) => {
    const response = await api.post("evaluation/me/reevaluation_request", formData, language());
    return response.data
}
