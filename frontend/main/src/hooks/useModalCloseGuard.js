import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { areValuesEqual, isFormDirty } from "../utils/formEquality";

export { areValuesEqual, isFormDirty };

/**
 * Dirty-state-aware modal close guard implementing enterprise UX rules:
 * - Clean (!isDirty): immediately closes on backdrop, Escape, X, or Cancel.
 * - Dirty + backdrop click: keeps modal open and triggers a ~300ms shake.
 * - Dirty + explicit close (X, Cancel, Escape): opens discard confirmation.
 * - Open + dirty: attaches window `beforeunload` listener.
 * - forceClose(): bypasses guards and closes immediately after successful submit.
 */
export default function useModalCloseGuard({
  isOpen = true,
  isDirty,
  initialValues,
  currentValues,
  onClose,
  onDiscard,
  isSubmitting = false,
  shakeDuration = 300,
} = {}) {
  const dirty = useMemo(() => {
    if (typeof isDirty === "boolean") return isDirty;
    if (initialValues !== undefined || currentValues !== undefined) {
      return !areValuesEqual(initialValues, currentValues);
    }
    return false;
  }, [isDirty, initialValues, currentValues]);

  const [showDiscardConfirm, setShowDiscardConfirm] = useState(false);
  const [isShaking, setIsShaking] = useState(false);
  const [shakeKey, setShakeKey] = useState(0);

  const onCloseRef = useRef(onClose);
  const onDiscardRef = useRef(onDiscard);
  const isSubmittingRef = useRef(isSubmitting);
  const dirtyRef = useRef(dirty);
  const shakeTimerRef = useRef(null);
  const beforeUnloadHandlerRef = useRef(null);
  const bypassBeforeUnloadRef = useRef(false);

  onCloseRef.current = onClose;
  onDiscardRef.current = onDiscard;
  isSubmittingRef.current = isSubmitting;
  dirtyRef.current = dirty;

  const detachBeforeUnload = useCallback(() => {
    bypassBeforeUnloadRef.current = true;
    if (beforeUnloadHandlerRef.current) {
      window.removeEventListener("beforeunload", beforeUnloadHandlerRef.current);
      beforeUnloadHandlerRef.current = null;
    }
  }, []);

  useEffect(() => {
    if (!isOpen || !dirty) {
      setShowDiscardConfirm(false);
      bypassBeforeUnloadRef.current = false;
      return undefined;
    }

    bypassBeforeUnloadRef.current = false;
    const handleBeforeUnload = (event) => {
      if (bypassBeforeUnloadRef.current) return;
      event.preventDefault();
      event.returnValue = "";
    };

    beforeUnloadHandlerRef.current = handleBeforeUnload;
    window.addEventListener("beforeunload", handleBeforeUnload);

    return () => {
      window.removeEventListener("beforeunload", handleBeforeUnload);
      if (beforeUnloadHandlerRef.current === handleBeforeUnload) {
        beforeUnloadHandlerRef.current = null;
      }
    };
  }, [isOpen, dirty]);

  useEffect(() => {
    if (!isOpen) {
      setIsShaking(false);
      if (shakeTimerRef.current) {
        clearTimeout(shakeTimerRef.current);
        shakeTimerRef.current = null;
      }
    }
  }, [isOpen]);

  useEffect(() => () => {
    if (shakeTimerRef.current) {
      clearTimeout(shakeTimerRef.current);
    }
  }, []);

  const triggerShake = useCallback(() => {
    if (shakeTimerRef.current) {
      clearTimeout(shakeTimerRef.current);
    }
    setIsShaking(true);
    setShakeKey((count) => count + 1);
    shakeTimerRef.current = setTimeout(() => {
      setIsShaking(false);
      shakeTimerRef.current = null;
    }, shakeDuration);
  }, [shakeDuration]);

  const requestClose = useCallback(
    (source = "explicit") => {
      if (isSubmittingRef.current) return false;
      if (!dirtyRef.current) {
        setShowDiscardConfirm(false);
        onCloseRef.current?.();
        return true;
      }
      if (source === "backdrop") {
        triggerShake();
        return false;
      }
      setShowDiscardConfirm(true);
      return false;
    },
    [triggerShake],
  );

  const handleBackdropClick = useCallback(
    () => requestClose("backdrop"),
    [requestClose],
  );

  const handleCloseRequest = useCallback(
    () => requestClose("explicit"),
    [requestClose],
  );

  const keepEditing = useCallback(() => {
    setShowDiscardConfirm(false);
  }, []);

  const confirmDiscard = useCallback(() => {
    setShowDiscardConfirm(false);
    detachBeforeUnload();
    onDiscardRef.current?.();
    onCloseRef.current?.();
  }, [detachBeforeUnload]);

  const markSubmitted = useCallback(() => {
    setShowDiscardConfirm(false);
    detachBeforeUnload();
  }, [detachBeforeUnload]);

  const forceClose = useCallback(() => {
    setShowDiscardConfirm(false);
    detachBeforeUnload();
    onCloseRef.current?.();
  }, [detachBeforeUnload]);

  return {
    isDirty: dirty,
    isShaking,
    shakeKey,
    showDiscardConfirm,
    triggerShake,
    requestClose,
    handleBackdropClick,
    handleCloseRequest,
    keepEditing,
    confirmDiscard,
    markSubmitted,
    forceClose,
    modalProps: {
      onClose: handleCloseRequest,
      onBackdropClick: handleBackdropClick,
      shaking: isShaking,
      shakeKey,
    },
    dialogProps: {
      open: showDiscardConfirm,
      onKeepEditing: keepEditing,
      onDiscard: confirmDiscard,
    },
  };
}
