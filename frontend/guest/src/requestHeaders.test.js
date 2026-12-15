import test from "node:test";
import assert from "node:assert/strict";
import { requestHeaders } from "./requestHeaders.js";

test("guest reads use Unix seconds without a nonce", () => {
  const before = Math.floor(Date.now() / 1000);
  const headers = requestHeaders();
  assert.deepEqual(Object.keys(headers), ["X-Request-Timestamp"]);
  const timestamp = Number(headers["X-Request-Timestamp"]);
  assert.ok(timestamp >= before && timestamp <= Math.floor(Date.now() / 1000));
});

test("guest verification and submission get independent nonces", () => {
  const verify = requestHeaders(true);
  const submit = requestHeaders(true);
  for (const headers of [verify, submit]) {
    assert.match(headers["X-Request-Timestamp"], /^\d{10}$/);
    assert.match(headers["X-Request-Nonce"], /^[a-f0-9]{32}$/);
  }
  assert.notEqual(verify["X-Request-Nonce"], submit["X-Request-Nonce"]);
});
