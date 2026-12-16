// @vitest-environment node
import { readFileSync } from "node:fs";
import { JSDOM } from "jsdom";
import { expect, it } from "vitest";

it("sends fresh API headers for every fallback reset attempt", async () => {
  const view = readFileSync(new URL("../../../backend/resources/views/auth/reset-password.blade.php", import.meta.url), "utf8");
  const requests = [];
  const { window } = new JSDOM(view, {
    url: "https://api.example.test/reset-password?email=person@example.test&token=example",
    runScripts: "dangerously",
    beforeParse(browser) {
      browser.fetch = async (url, options) => {
        requests.push({ url, ...options });
        return { ok: false, json: async () => ({ message: "Retry" }) };
      };
    },
  });
  try {
    const form = window.document.getElementById("resetForm");
    form.elements.password.value = form.elements.password_confirmation.value = "ExamplePass123!";
    form.requestSubmit();
    form.requestSubmit();
    expect(requests).toHaveLength(2);
    for (const { url, method, headers, body } of requests) {
      expect(url).toBe("/api/v1/auth/reset-password");
      expect(method).toBe("POST");
      expect(JSON.parse(body)).toMatchObject({ token: "example", email: "person@example.test" });
      expect(headers["X-Request-Nonce"]).toMatch(/^[0-9a-f]{32}$/);
      expect(Math.abs(Date.now() / 1000 - Number(headers["X-Request-Timestamp"]))).toBeLessThan(5);
    }
    expect(requests[0].headers["X-Request-Nonce"]).not.toBe(requests[1].headers["X-Request-Nonce"]);
  } finally {
    window.close();
  }
});
