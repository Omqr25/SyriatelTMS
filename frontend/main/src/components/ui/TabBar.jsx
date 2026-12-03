import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import Badge from "./Badge";
import styles from "./TabBar.module.css";

export default function TabBar({ label, tabs, prefix, panelId, selected, select, embedded = false, links = false }) {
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

  const Container = links ? "nav" : "div";

  return (
    <Container role={links ? undefined : "tablist"} aria-label={label} className={embedded ? styles.embedded : styles.tabs}
      onKeyDown={links ? undefined : onKeyDown}>
      <div className={styles.track}>
        {tabs.map(({ id, text, count, to }) => {
          const active = selected === id;
          const content = <>
            <span className={styles.label} data-label={text}><span>{text}</span></span>
            {count != null && <Badge tone="red">{count}</Badge>}
          </>;
          return links ? (
            <Link key={id} to={to} aria-current={active ? "page" : undefined} className={styles.tab}>{content}</Link>
          ) : (
            <button key={id} id={`${prefix}-tab-${id}`} type="button" role="tab" aria-selected={active}
              aria-controls={active ? panelId : undefined} tabIndex={active ? 0 : -1}
              className={styles.tab} onClick={() => select(id)}>
              {content}
            </button>
          );
        })}
      </div>
    </Container>
  );
}
