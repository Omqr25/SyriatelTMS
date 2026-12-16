import { useId, useRef, useState } from "react";
import { Upload } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "./Button";
import fieldStyles from "./Field.module.css";
import styles from "./FileUpload.module.css";

function matchesType(file, accept) {
  if (!accept) return true;
  const name = file.name.toLowerCase();
  const type = file.type.toLowerCase();

  return accept.toLowerCase().split(",").some((entry) => {
    const rule = entry.trim();
    if (rule.startsWith(".")) return name.endsWith(rule);
    if (rule.endsWith("/*")) return type.startsWith(rule.slice(0, -1));
    return type === rule;
  });
}

export default function FileUpload({ label, accept, maxBytes, file, onSelect, onRemove, required = false, disabled = false }) {
  const { t, i18n } = useTranslation("common", { keyPrefix: "fileUpload" });
  const inputRef = useRef(null);
  const browseRef = useRef(null);
  const labelId = useId();
  const statusId = useId();
  const [dragging, setDragging] = useState(false);
  const [error, setError] = useState("");

  function select(files) {
    if (disabled || !files.length) return;
    if (files.length > 1) return setError("oneFile");
    const [selected] = files;
    if (!matchesType(selected, accept)) return setError("invalidType");
    if (selected.size === 0) return setError("emptyFile");
    if (maxBytes && selected.size > maxBytes) return setError("tooLarge");
    setError("");
    onSelect(selected);
  }

  function fileSize(bytes) {
    const unit = bytes >= 1024 ** 2 ? "megabyte" : bytes >= 1024 ? "kilobyte" : "byte";
    const scale = unit === "megabyte" ? 1024 ** 2 : unit === "kilobyte" ? 1024 : 1;
    return new Intl.NumberFormat(i18n.language, { style: "unit", unit, maximumFractionDigits: 1 }).format(bytes / scale);
  }

  const acceptedTypes = accept?.split(",").map((type) => type.trim()).filter(Boolean) ?? [];
  const extensions = acceptedTypes.filter((type) => type.startsWith("."));
  const fileTypes = (extensions.length ? extensions : acceptedTypes).join(", ");
  const restrictions = [fileTypes, maxBytes && t("sizeLimit", { size: fileSize(maxBytes) })].filter(Boolean);

  return (
    <div className={styles.upload} role="group" aria-labelledby={labelId}
      data-dragging={dragging && !disabled ? "" : undefined}
      aria-disabled={disabled || undefined}
      onDragOver={(event) => {
        if (!event.dataTransfer.types.includes("Files")) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = disabled ? "none" : "copy";
        if (!disabled) setDragging(true);
      }}
      onDragLeave={(event) => {
        if (!event.relatedTarget || !event.currentTarget.contains(event.relatedTarget)) setDragging(false);
      }}
      onDrop={(event) => {
        event.preventDefault();
        setDragging(false);
        select(event.dataTransfer.files);
      }}>
      <span className={styles.label} id={labelId}>
        {label}
        {required && <span className={fieldStyles.required} aria-hidden="true" data-required-indicator="" />}
      </span>
      <input ref={inputRef} type="file" accept={accept} disabled={disabled} hidden
        aria-labelledby={labelId}
        onChange={(event) => {
          select(event.currentTarget.files);
          event.currentTarget.value = "";
        }} />
      <Upload className={styles.icon} size={28} aria-hidden="true" />
      <p className={styles.instruction}>{t("dropHint")}</p>
      <div className={styles.controls}>
        <Button ref={browseRef} size="sm" variant="primary" disabled={disabled}
          aria-describedby={statusId} onClick={() => inputRef.current?.click()}>
          {t(file ? "replace" : "browse")}
        </Button>
        {file && onRemove && (
          <Button size="sm" variant="secondary" disabled={disabled} onClick={() => {
            setError("");
            onRemove();
            browseRef.current?.focus();
          }}>{t("remove")}</Button>
        )}
      </div>
      <div id={statusId} className={styles.status} aria-live="polite">
        {restrictions.length > 0 && <div className={styles.restrictions}>{restrictions.map((item) => <bdi key={item}>{item}</bdi>)}</div>}
        {file && <div className={styles.selection}><strong><bdi>{file.name}</bdi></strong> · <bdi>{fileSize(file.size)}</bdi></div>}
      </div>
      {error && <p className={styles.error} role="alert">
        {t(error, { size: maxBytes ? fileSize(maxBytes) : "" })}
      </p>}
    </div>
  );
}
