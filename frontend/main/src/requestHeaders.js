export function requestHeaders(write = false) {
  const headers = { "X-Request-Timestamp": String(Math.floor(Date.now() / 1000)) };
  if (write) {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    headers["X-Request-Nonce"] = Array.from(bytes, byte => byte.toString(16).padStart(2, "0")).join("");
  }
  return headers;
}
