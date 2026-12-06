import { createContext, useContext } from "react";
import useModalCloseGuard from "../../hooks/useModalCloseGuard";
import DiscardChangesDialog from "./DiscardChangesDialog";
import Modal from "./Modal";

const ModalGuardContext = createContext(null);

/**
 * Access close-guard helpers (`requestClose`, `forceClose`, `isDirty`, `isShaking`)
 * from inside a `<GuardedFormModal>`.
 */
export function useModalGuard() {
  return useContext(ModalGuardContext);
}

/**
 * Enterprise-grade form modal wrapper combining `<Modal>`, `useModalCloseGuard`,
 * and `<DiscardChangesDialog>`. Supports both boolean `isDirty` (e.g. React Hook Form)
 * and `initialValues` / `currentValues` deep comparison (for `useState` forms).
 */
export default function GuardedFormModal({
  isOpen = true,
  title,
  isDirty,
  initialValues,
  currentValues,
  isSubmitting = false,
  onClose,
  onDiscard,
  discardTitle,
  discardMessage,
  keepEditingLabel,
  discardLabel,
  dialogClassName = "",
  overlayClassName = "",
  confirmOnBackdrop = false,
  zIndex,
  initialFocusRef,
  showCloseButton = true,
  size,
  legacyLayout,
  footer,
  children,
}) {
  const guard = useModalCloseGuard({
    isOpen,
    isDirty,
    initialValues,
    currentValues,
    onClose,
    onDiscard,
    isSubmitting,
  });

  if (!isOpen) return null;

  const contextValue = {
    isDirty: guard.isDirty,
    isShaking: guard.isShaking,
    isSubmitting,
    requestClose: guard.handleCloseRequest,
    markSubmitted: guard.markSubmitted,
    forceClose: guard.forceClose,
  };

  const body = typeof children === "function" ? children(contextValue) : children;

  return (
    <ModalGuardContext.Provider value={contextValue}>
      <Modal
        title={title}
        size={size}
        legacyLayout={legacyLayout}
        footer={typeof footer === "function" ? footer(contextValue) : footer}
        {...guard.modalProps}
        onBackdropClick={confirmOnBackdrop ? guard.handleCloseRequest : guard.modalProps.onBackdropClick}
        zIndex={zIndex}
        initialFocusRef={initialFocusRef}
        showCloseButton={showCloseButton}
        overlayClassName={overlayClassName}
        dialogClassName={dialogClassName}
      >
        {body}
      </Modal>
      <DiscardChangesDialog
        {...guard.dialogProps}
        title={discardTitle}
        message={discardMessage}
        keepEditingLabel={keepEditingLabel}
        discardLabel={discardLabel}
      />
    </ModalGuardContext.Provider>
  );
}
