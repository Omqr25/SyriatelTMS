import { createContext, useContext } from "react";
import { createPortal } from "react-dom";
import TabBar from "../ui/TabBar";
import Badge from "../ui/Badge";
import styles from "./AppShell.module.css";

export const MobileTabs = createContext(null);

// The page still owns selection, tab memory, counts and unsaved-change checks.
export default function PrimaryTabs(props) {
  const drawer = useContext(MobileTabs);
  if (!drawer) return <TabBar {...props} />;

  const { selected, tabs, prefix, select } = props;
  return <>
    <h1 className={styles.pageHeading} id={`${prefix}-tab-${selected}`}>
      {tabs.find(tab => tab.id === selected).text}
    </h1>
    {drawer.target && createPortal(tabs.map(({ id, text, count }) => (
      <button type="button" key={id} aria-current={id === selected ? "page" : undefined}
        className={`${styles.link} ${id === selected ? styles.active : ""}`}
        onClick={() => {
          const accepted = select(id);
          if (accepted || id === selected) drawer.close();
        }}>
        {text}
        {count != null && <Badge tone="red">{count}</Badge>}
      </button>
    )), drawer.target)}
  </>;
}
