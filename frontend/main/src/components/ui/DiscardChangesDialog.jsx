import { useRef } from "react";
import { createPortal } from "react-dom";
import { AlertTriangle } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "./Button";
import Modal from "./Modal";
import styles from "./DiscardChangesDialog.module.css";

/**
 * High-priority confirmation modal rendered above form modals via portal.
 * Focus defaults to "Keep Editing" and Escape dismisses only this dialog.
 */
export default function DiscardChangesDialog({
  open,
  onKeepEditing,
  onDiscard,
  title,
  message,
  keepEditingLabel,
  discardLabel,
}) {
  const { t } = useTranslation("common");
  const keepEditingRef = useRef(null);

  if (!open) return null;

  const resolvedTitle = title ?? t("unsavedChanges.title", { ns: "common" });
  const resolvedMessage = message ?? t("unsavedChanges.description", { ns: "common" });
  const resolvedKeepEditing = keepEditingLabel ?? t("unsavedChanges.keepEditing", { ns: "common" });
  const resolvedDiscard = discardLabel ?? t("unsavedChanges.discard", { ns: "common" });

  const content = (
    <Modal
      title={resolvedTitle}
      onClose={onKeepEditing}
      onBackdropClick={onKeepEditing}
      zIndex={80}
      initialFocusRef={keepEditingRef}
      showCloseButton={false}
      dialogClassName={styles.dialog}
    >
      <div className={styles.content}>
        <div className={styles.notice}>
          <span className={styles.icon} aria-hidden="true">
            <AlertTriangle size={20} />
          </span>
          <p className={styles.message}>{resolvedMessage}</p>
        </div>
        <div className={styles.actions}>
          <Button
            ref={keepEditingRef}
            type="button"
            variant="secondary"
            onClick={onKeepEditing}
          >
            {resolvedKeepEditing}
          </Button>
          <Button
            type="button"
            variant="danger"
            onClick={onDiscard}
          >
            {resolvedDiscard}
          </Button>
        </div>
      </div>
    </Modal>
  );

  return typeof document !== "undefined" ? createPortal(content, document.body) : content;
}
