import { apiBaseUrl } from '../../apiBaseUrl.mjs';

export const apiBase = apiBaseUrl(import.meta.env.VITE_API_URL, import.meta.env.PROD, window.location.protocol);
