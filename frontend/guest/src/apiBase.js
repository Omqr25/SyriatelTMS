import { apiBaseUrl } from '../apiBaseUrl.mjs';

const localDevelopment = import.meta.env.DEV && ["localhost", "127.0.0.1", "[::1]"].includes(window.location.hostname);
const configuredApi = import.meta.env.VITE_API_URL?.trim();
const defaultApi = localDevelopment ? "http://127.0.0.1:8000/api/v1" : undefined;

export const apiBase = apiBaseUrl(configuredApi || defaultApi, import.meta.env.PROD, window.location.protocol);
