import React, { createContext, useContext, useCallback, useLayoutEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { BellRing, X } from "lucide-react";
import { ToastContainer } from "react-toastify";
import styles from "./BellFeedback.module.css";

const Anchor = createContext(null);

export function BellAnchor() {
  const setAnchor = useContext(Anchor)?.setAnchor;
  return <div ref={setAnchor} className={styles.anchor} />;
}

export function DialogFeedbackSlot({ layer = 60 }) {
  const register = useContext(Anchor)?.registerDialog;
  const slot = useRef(null);

  useLayoutEffect(() => register?.(slot.current, layer), [register, layer]);

  return register && <div ref={slot} className={styles.dialogAnchor} />;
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
  const [dialogAnchors, setDialogAnchors] = useState([]);
  const registerDialog = useCallback((element, layer) => {
    const target = { element, layer };
    setDialogAnchors(anchors => [...anchors, target]);
    return () => setDialogAnchors(anchors => anchors.filter(candidate => candidate !== target));
  }, []);
  const activeDialog = dialogAnchors.reduce(
    (top, candidate) => !top || candidate.layer >= top.layer ? candidate : top,
    null,
  );
  const destination = activeDialog?.element ?? anchor;
  const [host] = useState(() => document.createElement("div"));
  const text = labels[rtl ? "ar" : "en"];

  // Move the host without remounting Toastify or restarting its queue.
  useLayoutEffect(() => {
    (destination ?? fallback.current).appendChild(host);
    return () => host.remove();
  }, [destination, host]);

  return (
    <Anchor.Provider value={{ setAnchor, registerDialog }}>
      {children}
      <div ref={fallback} className={styles.floating}>
        <span className={styles.bell}><BellRing size={19} aria-hidden="true" /></span>
      </div>
      {createPortal(
        <ToastContainer aria-label={text.region} rtl={rtl} limit={1}
          className={styles.container} toastClassName={styles.toast}
          transition={Reveal} autoClose={5000} hideProgressBar
          pauseOnHover={Boolean(activeDialog)} pauseOnFocusLoss={false} draggable={false} closeOnClick={false}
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
