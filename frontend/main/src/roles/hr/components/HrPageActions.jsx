import RefreshingIndicator from "../../../components/ui/RefreshingIndicator";
import styles from "./HrTabbedPage.module.css";

export default function HrPageActions({ action, update }) {
  if (!action && !update) return null;

  return (
    <div className={styles.pageActions}>
      {update && <RefreshingIndicator />}
      {action && <div className={styles.action}>{action}</div>}
    </div>
  );
}
