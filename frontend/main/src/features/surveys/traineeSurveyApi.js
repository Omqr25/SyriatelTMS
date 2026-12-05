import api from "../../Api/axios";
import i18n from "../../i18n";

const path = "trainee/surveys";
const config = (signal) => ({ signal, headers: { "Accept-Language": i18n.resolvedLanguage } });

export async function listTraineeSurveys(signal) {
  return (await api.get(path, config(signal))).data.data;
}

export async function getTraineeSurvey(id, signal) {
  return (await api.get(`${path}/${id}`, config(signal))).data.data;
}

export async function saveSurveyDraft(id, payload) {
  return (await api.put(`${path}/${id}/draft`, payload, config())).data.data;
}

export async function submitSurvey(id, payload) {
  return (await api.post(`${path}/${id}/submit`, payload, config())).data.data;
}
