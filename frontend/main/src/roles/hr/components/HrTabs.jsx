import { useEffect, useRef } from "react";
import { useTranslation } from "react-i18next";
import { useLocation, useNavigate } from "react-router-dom";
import { useAuth } from "../../../context/AuthContext";
import styles from "./HrTabbedPage.module.css";

export function useHrTabs(ids, canSwitch) {
  const { pathname, search, hash } = useLocation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const requested = new URLSearchParams(search).get("tab");
  const selected = ids.includes(requested) ? requested : ids[0];
  const storageKey = user?.sub != null ? `syriatel:hr-tabs:${user.sub}:${user.iat ?? ""}:${pathname}` : null;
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
    const key = `${storageKey ?? pathname}:${id}`;
    let saved = memory.current.get(key);
    if (!saved && storageKey) {
      try {
        saved = JSON.parse(sessionStorage.getItem(key));
      } catch {
        // A missing or unreadable entry opens the tab with its default URL.
      }
    }
    const query = new URLSearchParams(saved?.search);
    query.set("tab", id);
    navigate({ pathname, search: query.toString(), hash: saved?.hash ?? "" });
    return true;
  }

  return { selected, select };
}

export default function HrTabBar({ label, tabs, prefix, panelId, selected, select }) {
  const { i18n } = useTranslation();

  function onKeyDown(event) {
    let index = tabs.findIndex(({ id }) => id === selected);
    if (event.key === "Home") index = 0;
    else if (event.key === "End") index = tabs.length - 1;
    else if (event.key === "ArrowLeft" || event.key === "ArrowRight") {
      const backward = (event.key === "ArrowLeft") === (i18n.dir() === "ltr");
      index = (index + tabs.length + (backward ? -1 : 1)) % tabs.length;
    } else return;

    event.preventDefault();
    if (select(tabs[index].id)) event.currentTarget.querySelectorAll('[role="tab"]')[index].focus();
  }

  return (
    <div role="tablist" aria-label={label} className={styles.tabs} onKeyDown={onKeyDown}>
      <div className={styles.track}>
        {tabs.map(({ id, text }) => (
          <button key={id} id={`${prefix}-tab-${id}`} type="button" role="tab" aria-selected={selected === id}
            aria-controls={selected === id ? panelId : undefined} tabIndex={selected === id ? 0 : -1}
            className={styles.tab} data-label={text} onClick={() => select(id)}>
            <span>{text}</span>
          </button>
        ))}
      </div>
    </div>
  );
}
