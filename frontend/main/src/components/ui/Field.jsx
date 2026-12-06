import { cloneElement, forwardRef, isValidElement, useId } from "react";
import { CircleAlert } from "lucide-react";
import styles from "./Field.module.css";

export function Field(props) {
  const { label, children, help, error } = props;
  const id = useId();
  const helpId = help ? `${id}-help` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  const control = isValidElement(children) ? children : null;
  const describedBy = [control?.props["aria-describedby"], helpId, errorId].filter(Boolean).join(" ");
  const field = (
    <label className={styles.field}>
      <span className={styles.label}>
        {label}
        {control?.props.required && <span className={styles.required} aria-hidden="true" data-required-indicator="" />}
      </span>
      {control && (helpId || errorId) ? cloneElement(control, {
        "aria-describedby": describedBy,
        "aria-invalid": errorId ? true : control.props["aria-invalid"],
      }) : children}
    </label>
  );

  // Opt in with an error or help prop, even when its value is empty.
  if (!("help" in props || "error" in props)) return field;

  return (
    <div className={styles.withMessages}>
      {field}
      {helpId && <p id={helpId} className={styles.help}>{help}</p>}
      <div aria-live="polite">
        {errorId && <p id={errorId} className={styles.error}>
          <CircleAlert size={14} aria-hidden="true" />
          <span>{error}</span>
        </p>}
      </div>
    </div>
  );
}

function controlClass(className) {
  return [styles.control, className].filter(Boolean).join(" ");
}

export const Input = forwardRef(function Input({ className, ...props }, ref) {
  return <input {...props} ref={ref} className={controlClass(className)} />;
});

export const Select = forwardRef(function Select({ className, ...props }, ref) {
  return <select {...props} ref={ref} className={controlClass(className)} />;
});

export const Textarea = forwardRef(function Textarea({ className, rows = 3, ...props }, ref) {
  return <textarea {...props} ref={ref} rows={rows} className={controlClass(className)} />;
});
