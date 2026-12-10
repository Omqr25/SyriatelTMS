import { CircleAlert, CircleCheck, Info, TriangleAlert, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import { cssTransition, ToastContainer } from "react-toastify";
import styles from "./ToastNotifications.module.css";

const icons = { success: CircleCheck, error: CircleAlert, warning: TriangleAlert };
const transition = cssTransition({ enter: styles.enter, exit: styles.exit, collapse: false });

function ToastIcon({ type, isLoading }) {
  if (isLoading) return null;
  const Icon = icons[type] ?? Info;
  return <Icon className={styles.semanticIcon} size={18} aria-hidden="true" />;
}

export default function ToastNotifications() {
  const { t, i18n } = useTranslation("common");
  const rtl = i18n.dir() === "rtl";

  return <ToastContainer
    aria-label={t("toastFeedback")}
    role={undefined}
    className={styles.container}
    toastClassName={styles.toast}
    position={rtl ? "top-left" : "top-right"}
    rtl={rtl}
    autoClose={5000}
    hideProgressBar={false}
    pauseOnHover={false}
    pauseOnFocusLoss={false}
    newestOnTop
    draggable={false}
    closeOnClick={false}
    transition={transition}
    icon={ToastIcon}
    closeButton={({ closeToast }) => <button type="button" className={styles.close}
      onClick={event => { event.stopPropagation(); closeToast(true); }} aria-label={t("action.close")}>
      <X size={16} aria-hidden="true" />
    </button>}
  />;
}
