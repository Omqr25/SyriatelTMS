import React, { createContext, useContext, useLayoutEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { BellRing, X } from "lucide-react";
import { ToastContainer } from "react-toastify";
import styles from "./BellFeedback.module.css";

const Anchor = createContext(null);

export function BellAnchor() {
  const setAnchor = useContext(Anchor);
  return <div ref={setAnchor} className={styles.anchor} />;
}

function Reveal({ children, isIn, playToast, done }) {
  return (
    <div className={styles.panel} data-open={isIn}
      onAnimationEnd={event => {
        if (event.target !== event.currentTarget) return;
        if (isIn) playToast();
        else done();
      }}>
      {children}
    </div>
  );
}

const labels = {
  en: { success: "Success", error: "Error", warning: "Warning", info: "Information", close: "Close", region: "Notifications" },
  ar: { success: "تم بنجاح", error: "خطأ", warning: "تنبيه", info: "معلومة", close: "إغلاق", region: "الإشعارات" },
};

export default function BellFeedback({ children, rtl }) {
  const [anchor, setAnchor] = useState(null);
  const fallback = useRef(null);
  const [host] = useState(() => document.createElement("div"));
  const text = labels[rtl ? "ar" : "en"];

  // Keep the same Toastify queue when navigation mounts or removes the staff header.
  useLayoutEffect(() => {
    (anchor ?? fallback.current).appendChild(host);
    return () => host.remove();
  }, [anchor, host]);

  return (
    <Anchor.Provider value={setAnchor}>
      {children}
      <div ref={fallback} className={styles.floating}>
        <span className={styles.bell}><BellRing size={19} aria-hidden="true" /></span>
      </div>
      {createPortal(
        <ToastContainer aria-label={text.region} rtl={rtl} limit={1}
          className={styles.container} toastClassName={styles.toast}
          transition={Reveal} autoClose={5000} hideProgressBar
          pauseOnHover={false} pauseOnFocusLoss={false} draggable={false} closeOnClick={false}
          icon={({ type }) => <strong>{text[type] ?? text.info}</strong>}
          closeButton={({ closeToast }) => (
            <button type="button" className={styles.close} aria-label={text.close}
              onClick={() => closeToast(true)}><X size={16} aria-hidden="true" /></button>
          )} />,
        host
      )}
    </Anchor.Provider>
  );
}
