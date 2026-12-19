import { useEffect, useRef } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { useAuth } from "../../../context/AuthContext";
export { default } from "../../../components/ui/TabBar";

function tabStorageKey(user, pathname) {
  return user?.sub != null ? `syriatel:hr-tabs:${user.sub}:${user.iat ?? ""}:${pathname}` : null;
}

export function hrTabTarget(pathname, id, user, search, memory) {
  const storageKey = tabStorageKey(user, pathname);
  const key = `${storageKey ?? pathname}:${id}`;
  let saved = memory?.get(key);
  if (!saved && storageKey) {
    try {
      saved = JSON.parse(sessionStorage.getItem(key));
    } catch {
      // A missing or unreadable entry opens the tab with its default URL.
    }
  }
  const query = new URLSearchParams(saved?.search);
  const program = new URLSearchParams(search).get("training_program_id");
  if (program && query.get("training_program_id") !== program) {
    for (const key of ["page", "survey", "schedule", "trainee", "program", "history_id", "run"]) query.delete(key);
    query.set("training_program_id", program);
  }
  query.set("tab", id);
  return { pathname, search: query.toString(), hash: saved?.hash ?? "" };
}

export function useHrTabs(ids, canSwitch) {
  const { pathname, search, hash } = useLocation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const requested = new URLSearchParams(search).get("tab");
  const selected = ids.includes(requested) ? requested : ids[0];
  const storageKey = tabStorageKey(user, pathname);
  const memory = useRef(new Map());

  useEffect(() => {
    const key = `${storageKey ?? pathname}:${selected}`;
    const context = { search, hash };
    memory.current.set(key, context);
    if (!storageKey) return;
    try {
      sessionStorage.setItem(key, JSON.stringify(context));
    } catch {
      // Switching tabs still works when storage is disabled.
    }
  }, [storageKey, pathname, selected, search, hash]);

  function select(id) {
    if (id === selected || (canSwitch && !canSwitch())) return false;
    navigate(hrTabTarget(pathname, id, user, search, memory.current));
    return true;
  }

  return { selected, select };
}
