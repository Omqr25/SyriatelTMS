import { useCallback, useEffect, useId, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Info } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./Evaluation.module.css";

export default function CriterionInfo({ name, description }) {
  const { t, i18n } = useTranslation("evaluation");
  const id = useId();
  const button = useRef(null);
  const popover = useRef(null);
  const [position, setPosition] = useState(null);
  const direction = i18n.dir();

  const positionPopover = useCallback(() => {
    const bounds = button.current.getBoundingClientRect();
    const margin = 12;
    const gap = 6;
    if (bounds.bottom < 0 || bounds.top > window.innerHeight) {
      setPosition(null);
      return;
    }
    const width = Math.min(320, window.innerWidth - 2 * margin);
    const below = window.innerHeight - bounds.bottom - gap - margin;
    const above = bounds.top - gap - margin;
    const openAbove = below < 160 && above > below;
    const start = direction === "rtl" ? bounds.right - width : bounds.left;
    setPosition({
      width,
      left: Math.max(margin, Math.min(start, window.innerWidth - width - margin)),
      maxHeight: Math.max(0, openAbove ? above : below),
      [openAbove ? "bottom" : "top"]: openAbove ? window.innerHeight - bounds.top + gap : bounds.bottom + gap,
    });
  }, [direction]);

  const open = position !== null;
  useEffect(() => {
    if (!open) return;
    positionPopover();

    function closeOutside(event) {
      if (!button.current?.contains(event.target) && !popover.current?.contains(event.target)) setPosition(null);
    }
    function closeOnEscape(event) {
      if (event.key === "Escape") setPosition(null);
    }
    document.addEventListener("pointerdown", closeOutside);
    document.addEventListener("keydown", closeOnEscape);
    window.addEventListener("scroll", positionPopover, true);
    window.addEventListener("resize", positionPopover);
    return () => {
      document.removeEventListener("pointerdown", closeOutside);
      document.removeEventListener("keydown", closeOnEscape);
      window.removeEventListener("scroll", positionPopover, true);
      window.removeEventListener("resize", positionPopover);
    };
  }, [open, positionPopover]);

  return (
    <>
      <button ref={button} type="button" className={styles.infoButton}
        aria-label={t("assessmentFor", { name })} aria-expanded={open}
        aria-controls={open ? id : undefined} aria-describedby={open ? id : undefined}
        onClick={() => open ? setPosition(null) : positionPopover()}>
        <Info size={15} aria-hidden="true" />
      </button>
      {open && createPortal(
        <div ref={popover} id={id} dir={direction} className={styles.infoPopover} style={position}>
          <strong>{t("assessment")}</strong>
          <p>{description}</p>
        </div>,
        document.body,
      )}
    </>
  );
}
