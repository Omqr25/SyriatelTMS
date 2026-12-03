import { useTranslation } from "react-i18next";
import styles from "./TabBar.module.css";

export default function TabBar({ label, tabs, prefix, panelId, selected, select, embedded = false }) {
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
    <div role="tablist" aria-label={label} className={embedded ? styles.embedded : styles.tabs} onKeyDown={onKeyDown}>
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
