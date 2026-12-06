import { cloneElement, forwardRef, isValidElement, useId, useState } from "react";
import { useTranslation } from "react-i18next";
import { CircleAlert } from "lucide-react";
import styles from "./Field.module.css";

function nativeError(control) {
  const { validity, min, max, minLength, maxLength, type } = control;
  if (validity.valid) return null;
  if (validity.valueMissing) return { key: "required" };
  if (validity.typeMismatch && type === "email") return { key: "email" };
  if (validity.tooShort) return { key: "tooShort", limit: minLength };
  if (validity.tooLong) return { key: "tooLong", limit: maxLength };
  if (validity.rangeUnderflow) return { key: "min", limit: min };
  if (validity.rangeOverflow) return { key: "max", limit: max };
  return { key: "invalid" };
}

export function Field(props) {
  const { label, children, help, error, localizeValidation = false } = props;
  const { t } = useTranslation("common");
  const [validation, setValidation] = useState(null);
  const message = error || (localizeValidation && validation && t(
    `formValidation.${validation.key}`, { limit: validation.limit },
  ));
  const id = useId();
  const helpId = help ? `${id}-help` : undefined;
  const errorId = message ? `${id}-error` : undefined;
  const control = isValidElement(children) ? children : null;
  const describedBy = [control?.props["aria-describedby"], helpId, errorId].filter(Boolean).join(" ");
  const validationHandlers = localizeValidation && control ? {
    onInvalid(event) {
      control.props.onInvalid?.(event);
      if (event.defaultPrevented) return;
      event.preventDefault();
      const input = event.currentTarget;
      setValidation(nativeError(input));
      const firstInvalid = Array.from(input.form?.elements ?? [])
        .find(element => element.willValidate && !element.validity.valid);
      if (input === firstInvalid) input.focus();
    },
    onChange(event) {
      control.props.onChange?.(event);
      if (validation) setValidation(nativeError(event.currentTarget));
    },
  } : null;
  const field = (
    <label className={styles.field}>
      <span className={styles.label}>
        {label}
        {control?.props.required && <span className={styles.required} aria-hidden="true" data-required-indicator="" />}
      </span>
      {control && (helpId || errorId || validationHandlers) ? cloneElement(control, {
        ...validationHandlers,
        "aria-describedby": describedBy || undefined,
        "aria-invalid": errorId ? true : control.props["aria-invalid"],
      }) : children}
    </label>
  );

  // Opt in with an error or help prop, even when its value is empty.
  if (!(localizeValidation || "help" in props || "error" in props)) return field;

  return (
    <div className={styles.withMessages}>
      {field}
      {helpId && <p id={helpId} className={styles.help}>{help}</p>}
      <div aria-live="polite">
        {errorId && <p id={errorId} className={styles.error}>
          <CircleAlert size={14} aria-hidden="true" />
          <span>{message}</span>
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
