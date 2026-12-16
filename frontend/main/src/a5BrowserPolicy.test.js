// @vitest-environment node
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { expect, it } from "vitest";
import { requestHeaders } from "./requestHeaders";
import { requestHeaders as guestHeaders } from "../../guest/src/requestHeaders";

const policy = readFileSync(new URL("../../../backend/docs/supported-browsers.md", import.meta.url), "utf8");

it("records the four proposed stable channels and IT decision owner", () => {
  for (const [name, floor] of Object.entries({ Chrome: 145, Edge: 145, Firefox: 144, Safari: 26.2 })) {
    expect(policy).toContain("| " + name + " stable | " + floor + " |");
  }
  expect(policy).toContain("| IT / managed endpoints | Pending sign-off |");
  expect(policy).toContain("BroadcastChannel is optional");
});

it.each(["main", "guest"])("matches the resolved %s production syntax targets", (client) => {
  const script = 'import {resolveConfig} from "vite"; const c = await resolveConfig({}, "build", "production"); process.stdout.write(JSON.stringify(c.build.target))';
  const targets = JSON.parse(execFileSync(process.execPath, ["--input-type=module", "-e", script], {
    cwd: new URL("../../" + client + "/", import.meta.url),
    encoding: "utf8",
  }));
  expect(policy).toContain("`" + targets.join(", ") + "` for " + client);
});

it.each([["main", requestHeaders], ["guest", guestHeaders]])("%s uses Web Crypto for distinct writes and timestamp-only reads", (_, headers) => {
  const read = headers();
  expect(read).toEqual({ "X-Request-Timestamp": expect.stringMatching(/^\d{10}$/) });
  const nonces = Array.from({ length: 8 }, () => headers(true)["X-Request-Nonce"]);
  for (const nonce of nonces) expect(nonce).toMatch(/^[a-f0-9]{32}$/);
  expect(new Set(nonces).size).toBe(nonces.length);
});
