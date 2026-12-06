import { forwardRef, useEffect, useState } from "react";
import { createPortal } from "react-dom";
import Button from "./Button";
import styles from "./TableActionButton.module.css";

const TableActionButton = forwardRef(function TableActionButton(
  { label, icon, variant = "secondary", disabledReason, className = "", ...props },
  ref,
) {
  const [position, setPosition] = useState(null);

  useEffect(() => {
    if (!position) return;
    const dismiss = () => setPosition(null);
    const onKey = event => { if (event.key === "Escape") dismiss(); };
    window.addEventListener("scroll", dismiss, true);
    window.addEventListener("resize", dismiss);
    document.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("scroll", dismiss, true);
      window.removeEventListener("resize", dismiss);
      document.removeEventListener("keydown", onKey);
    };
  }, [position]);

  function show(event) {
    const { left, width, top, bottom } = event.currentTarget.getBoundingClientRect();
    setPosition({
      left: `clamp(7rem, ${left + width / 2}px, calc(100vw - 7rem))`,
      ...(top >= 80 ? { bottom: window.innerHeight - top } : { top: bottom }),
    });
  }

  return (
    <span className={styles.action}
      onFocus={show} onBlur={() => setPosition(null)}
      onPointerEnter={event => { if (event.pointerType !== "touch") show(event); }}
      onPointerLeave={event => {
        if (!event.currentTarget.contains(document.activeElement)) setPosition(null);
      }}>
      <Button {...props} ref={ref} icon={icon} variant={variant} size="sm"
        aria-label={label} aria-description={props.disabled ? disabledReason : undefined}
        className={[styles.button, variant === "success" && styles.positive, className].filter(Boolean).join(" ")} />
      {position && createPortal(
        <span className={styles.tooltip} style={position} aria-hidden="true">
          {label}{props.disabled && disabledReason ? ` · ${disabledReason}` : ""}
        </span>,
        document.body,
      )}
    </span>
  );
});

export default TableActionButton;
