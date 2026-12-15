import axios from "axios";
import { requestHeaders } from "../requestHeaders";
import { apiBaseUrl } from "../../apiBaseUrl.mjs";

export const ACCESS_TOKEN_KEY = "syriatel-tms:access-token";

const api = axios.create({
  baseURL: apiBaseUrl(import.meta.env.VITE_API_URL, import.meta.env.PROD, window.location.protocol),
  timeout: 30000,
});

// إضافة JWT تلقائيًا إلى كل طلب
api.interceptors.request.use((config) => {
  const token = localStorage.getItem(ACCESS_TOKEN_KEY);

  if (token && !config.headers.has("Authorization") && !["auth/login", "auth/password-policy"].includes(config.url)) {
    config.headers.set("Authorization", `Bearer ${token}`);
  }

  if (typeof document !== "undefined" && document.documentElement.lang && !config.headers.has("Accept-Language")) {
    config.headers.set("Accept-Language", document.documentElement.lang);
  }

  const path = config.url?.replace(/^\//, "") ?? "";
  const action = path.split(/[?#]/, 1)[0].replace(/\/$/, "");
  const mutating = !["get", "head", "options"].includes(config.method?.toLowerCase()) ||
    action === "auth/logout" ||
    /^application\/(activateTrainee\/[^/]+|[^/]+\/assign\/[^/]+|(acceptOrRejectApplicant|trainer)\/[^/]+\/[^/]+)$/.test(action);
  config.headers.set(requestHeaders(mutating), true);
  const context = typeof window === "undefined" ? null : new URLSearchParams(window.location.search).get("training_program_id");
  const scoped = /^(application|trainee|evaluation|attendance|absence|vacation_request|announcement|english-score-imports|training-programs|hr\/surveys|reports\/training_cycle)(\/|$)/;
  if (context && window.location.pathname.startsWith("/hr/") && scoped.test(path)) {
    if (!config.headers.has("X-Training-Program")) config.headers.set("X-Training-Program", context);
  }

  return config;
});

api.interceptors.response.use(
  (response) => response,

  (error) => {
    const status = error.response?.status;

    const token = localStorage.getItem(ACCESS_TOKEN_KEY);
    const currentSession = token && error.config?.headers?.get("Authorization") === `Bearer ${token}`;
    if (status === 401 && currentSession) {
      window.dispatchEvent(new CustomEvent("auth:unauthorized", { detail: error.response?.data?.data?.reason }));
    }

    if (status === 403 && currentSession) {
      window.dispatchEvent(new Event("auth:forbidden"));
    }

    return Promise.reject(error);
  }
);


export default api;
