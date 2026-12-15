import { afterEach, expect, it, vi } from "vitest";
import api, { ACCESS_TOKEN_KEY } from "./axios";
import { downloadApplicantArtifact } from "./HrApi/applicantExportsApi";

const adapter = async config => ({ config, data: {}, headers: {}, status: 200, statusText: "OK" });
const original = api.defaults.adapter;

afterEach(() => {
  api.defaults.adapter = original;
  localStorage.clear();
  vi.restoreAllMocks();
});

it.each([
  ["post", "auth/login"], ["put", "/trainer/1"], ["patch", "notification/read-all"],
  ["delete", "trainer/1"], ["get", "auth/logout"], ["get", "application/activateTrainee/1"],
  ["get", "/application/1/assign/3"], ["get", "/application/acceptOrRejectApplicant/1/accepted"],
  ["get", "application/trainer/1/rejected?context=2"],
])("refreshes both headers on every %s %s dispatch", async (method, url) => {
  vi.spyOn(Date, "now").mockReturnValue(1800000000123);
  const first = await api.request({ method, url, adapter });
  const retry = await api.request(first.config);
  for (const { config } of [first, retry]) {
    expect(config.headers.get("X-Request-Timestamp")).toBe("1800000000");
    expect(config.headers.get("X-Request-Nonce")).toMatch(/^[0-9a-f]{32}$/);
  }
  expect(first.config.headers.get("X-Request-Nonce")).not.toBe(retry.config.headers.get("X-Request-Nonce"));
});

it.each(["notification/unread-count", "application/trainer/assigned", "/application/trainer/interview",
  "application/1/attachments/cv"])("only timestamps reads of %s", async url => {
  const { config } = await api.get(url, { adapter });
  expect(config.headers.get("X-Request-Timestamp")).toMatch(/^\d{10}$/);
  expect(config.headers.has("X-Request-Nonce")).toBe(false);
});

it("posts only an opaque ticket in a native download, never a session token", async () => {
  const token = "header." + btoa(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + 600 })) + ".signature";
  localStorage.setItem(ACCESS_TOKEN_KEY, token);
  const ticket = "f".repeat(64);
  api.defaults.adapter = async config => {
    expect(config.url).toBe("/applicant-export-downloads/snapshot/42/authorize");
    expect(config.headers.get("Authorization")).toBe("Bearer " + token);
    expect(config.headers.get("X-Request-Nonce")).toMatch(/^[0-9a-f]{32}$/);
    return { ...await adapter(config), data: { ticket } };
  };
  const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(function () {
    expect(this.method).toBe("post");
    expect(this.action).toMatch(/\/snapshot\/42\/ticket$/);
    expect([...new FormData(this)]).toEqual([["ticket", ticket]]);
    expect(this.outerHTML).not.toContain(token);
  });
  await downloadApplicantArtifact("snapshot", 42);
  expect(submit).toHaveBeenCalledOnce();
  expect(document.querySelector("form")).toBeNull();
});

it("keeps Retry-After on a 429 and only retries on caller request with fresh headers", async () => {
  const sent = [];
  const transport = async config => {
    sent.push(config.headers.toJSON());
    if (sent.length === 1) {
      throw Object.assign(new Error("Quota"), { config, response: { status: 429, headers: { "retry-after": "60" } } });
    }
    return adapter(config);
  };
  const clock = vi.spyOn(Date, "now").mockReturnValue(1800000000000);
  const denied = await api.post("auth/login", {}, { adapter: transport }).catch(error => error);
  expect(denied.response.headers["retry-after"]).toBe("60");
  expect(sent).toHaveLength(1);
  clock.mockReturnValue(1800000061000);
  expect((await api.request(denied.config)).status).toBe(200);
  expect(sent.map(h => h["X-Request-Timestamp"])).toEqual(["1800000000", "1800000061"]);
  expect(sent[1]["X-Request-Nonce"]).not.toBe(sent[0]["X-Request-Nonce"]);
});

it("discards an export handoff if the signed-in account changes while authorizing", async () => {
  const token = id => "header." + btoa(JSON.stringify({ sub: id, exp: Math.floor(Date.now() / 1000) + 600 })) + ".signature";
  localStorage.setItem(ACCESS_TOKEN_KEY, token(1));
  const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
  let issued = false;
  api.defaults.adapter = async config => {
    issued = true;
    localStorage.setItem(ACCESS_TOKEN_KEY, token(2));
    return { ...await adapter(config), data: { ticket: "a".repeat(64) } };
  };
  await downloadApplicantArtifact("snapshot", 42);
  expect(issued).toBe(true);
  expect(submit).not.toHaveBeenCalled();
});
