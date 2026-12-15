import api, { ACCESS_TOKEN_KEY } from "../axios";
import { isTokenExpired } from "../../features/auth/auth.utils";

const exportsPath = (program) => `/training_program/${program}/applicant-exports`;

export async function listApplicantExports(program, signal, params) {
  return (await api.get(exportsPath(program), { signal, params })).data;
}

export async function requestApplicantExport(program, payload, language) {
  return (await api.post(exportsPath(program), payload, { headers: { "Accept-Language": language } })).data.id;
}

export async function changeApplicantExport(program, snapshot, action, kind, language) {
  return (await api.post(`${exportsPath(program)}/${snapshot}/${action}`, { kind }, { headers: { "Accept-Language": language } })).data;
}

export async function downloadExportReport(program, snapshot, language) {
  const { data } = await api.get(`${exportsPath(program)}/${snapshot}/report`, { responseType: "blob", headers: { "Accept-Language": language } });
  const url = URL.createObjectURL(data);
  const link = document.createElement("a");
  link.href = url;
  link.download = `applicant-export-report-${snapshot}.xlsx`;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export async function downloadApplicantArtifact(snapshot, artifact) {
  const token = localStorage.getItem(ACCESS_TOKEN_KEY);
  if (!token || isTokenExpired(token)) {
    window.dispatchEvent(new Event("auth:unauthorized"));
    return;
  }

  const path = `/applicant-export-downloads/${snapshot}/${artifact}`;
  const { data } = await api.post(`${path}/authorize`, null, { headers: { Authorization: `Bearer ${token}` } });
  if (localStorage.getItem(ACCESS_TOKEN_KEY) !== token) return;
  if (!/^[a-f0-9]{64}$/.test(data?.ticket)) throw new Error("Invalid download ticket");

  // Top-level navigation permits a scoped HttpOnly cookie across frontend/API origins.
  // Native attachment handling streams large files without buffering them in JavaScript.
  const form = document.createElement("form");
  form.hidden = true;
  form.method = "POST";
  form.action = api.getUri({ url: `${path}/ticket` });
  const credential = document.createElement("input");
  credential.type = "hidden";
  credential.name = "ticket";
  credential.value = data.ticket;
  form.append(credential);
  document.body.append(form);
  try {
    form.submit();
  } finally {
    form.remove();
  }
}
