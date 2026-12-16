import { useEffect, useState } from "react";
import api from "../../Api/axios";

export default function useHrReport(path, filters = {}, live = false) {
  const key = JSON.stringify([path, filters]);
  const [result, setResult] = useState(null);
  const [revision, retry] = useState(0);
  useEffect(() => {
    const [url, params] = JSON.parse(key);
    if (!url) return;
    const controller = new AbortController();
    let pending = false;
    async function load() {
      if (pending || (live && document.hidden)) return;
      pending = true;
      try {
        const { data } = await api.get(url, { params, signal: controller.signal });
        if (!controller.signal.aborted) setResult({ key, data: data.data });
      } catch {
        if (!controller.signal.aborted) setResult({ key, error: true });
      } finally {
        pending = false;
      }
    }
    load();
    if (!live) return () => controller.abort();
    const interval = window.setInterval(load, 60_000);
    window.addEventListener("focus", load);
    document.addEventListener("visibilitychange", load);
    return () => {
      controller.abort();
      window.clearInterval(interval);
      window.removeEventListener("focus", load);
      document.removeEventListener("visibilitychange", load);
    };
  }, [key, revision, live]);
  return { ...(result?.key === key ? result : {}), retry: () => { setResult(null); retry((value) => value + 1); } };
}
