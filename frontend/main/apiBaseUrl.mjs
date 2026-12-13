export function apiBaseUrl(value, production = false, pageProtocol) {
  if (production && pageProtocol && pageProtocol !== "https:") {
    throw new Error("The production portal requires HTTPS.");
  }
  const configured = value?.trim().replace(/\/+$/, "");
  if (!configured) return "/api/v1";

  const origin = "https://localhost";
  const isRelative = configured.startsWith("/") && !configured.startsWith("//");
  const url = parseUrl(configured, isRelative ? origin : undefined);
  if (!url || (production && url.protocol !== "https:") || !/^https?:$/.test(url.protocol) || url.username || url.password || url.search || url.hash
    || (isRelative && (url.origin !== origin || url.pathname.startsWith("//"))) || !url.pathname.endsWith("/api/v1")) {
    throw new Error("VITE_API_URL must point to an HTTPS or same-origin /api/v1 endpoint in production.");
  }
  return isRelative ? url.pathname : url.href;
}

function parseUrl(url, base) {
  try {
    return new URL(url, base);
  } catch {
    return null;
  }
}
