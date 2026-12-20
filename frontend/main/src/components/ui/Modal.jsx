import { useEffect, useRef } from 'react';
import { X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DialogFeedbackSlot } from '../../feedback/BellFeedback';
import styles from './Modal.module.css';

export default function Modal({
  title,
  onClose,
  onBackdropClick,
  shaking = false,
  shakeKey = 0,
  zIndex,
  initialFocusRef,
  showCloseButton = true,
  overlayClassName = '',
  dialogClassName = '',
  size = 'medium',
  legacyLayout = false,
  footer,
  children,
}) {
  const { t } = useTranslation();
  const dialog = useRef(null);
  const close = useRef(onClose);
  const backdropMouseDown = useRef(false);
  const firstShakeRender = useRef(true);
  close.current = onClose;

  useEffect(() => {
    const previous = document.activeElement;
    const element = dialog.current;
    const focusables = () => [...element.querySelectorAll(
      'button, input, select, textarea, a[href], details > summary:first-of-type, [tabindex]',
    )].filter((item) => item.tabIndex >= 0 && !item.matches(':disabled') && !item.closest('[hidden]'));

    const initialTarget = initialFocusRef?.current && element.contains(initialFocusRef.current)
      ? initialFocusRef.current
      : focusables()[0] ?? element;
    initialTarget.focus();

    function onKey(event) {
      if (Array.from(document.querySelectorAll('[aria-modal="true"]')).at(-1) !== element) return;
      if (event.key === 'Escape' && !event.defaultPrevented) {
        event.preventDefault();
        close.current?.();
      } else if (event.key === 'Tab') {
        const items = focusables();
        const first = items[0];
        const last = items.at(-1);
        if (!first || !element.contains(document.activeElement)
          || (!event.shiftKey && document.activeElement === last)
          || (event.shiftKey && document.activeElement === first)) {
          event.preventDefault();
          ((event.shiftKey ? last : first) ?? element).focus();
        }
      }
    }
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('keydown', onKey);
      if (previous && previous !== document.body && previous.isConnected) {
        previous.focus();
      } else {
        const fallback = Array.from(document.querySelectorAll('[aria-modal="true"]'))
          .filter((modal) => modal !== element)
          .at(-1);
        fallback?.focus();
      }
    };
  }, [initialFocusRef]);

  useEffect(() => {
    if (firstShakeRender.current) {
      firstShakeRender.current = false;
      return;
    }
    const element = dialog.current;
    if (!shaking || !element) return;
    element.classList.remove(styles.shake);
    void element.offsetWidth;
    element.classList.add(styles.shake);
  }, [shakeKey, shaking]);

  function handleOverlayMouseDown(event) {
    backdropMouseDown.current = event.target === event.currentTarget;
  }

  function handleOverlayMouseUp(event) {
    const startedOnBackdrop = backdropMouseDown.current;
    backdropMouseDown.current = false;
    if (!startedOnBackdrop || event.target !== event.currentTarget) return;
    if (onBackdropClick) onBackdropClick();
    else close.current?.();
  }

  return (
    <div
      className={[styles.overlay, !legacyLayout && styles.centered, overlayClassName].filter(Boolean).join(' ')}
      style={zIndex != null ? { zIndex } : undefined}
      onMouseDown={handleOverlayMouseDown}
      onMouseUp={handleOverlayMouseUp}
    >
      <div
        className={[styles.dialog, !legacyLayout && styles.standard, styles[size], shaking && styles.shake, dialogClassName].filter(Boolean).join(' ')}
        ref={dialog}
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-label={title}
        data-shaking={shaking ? 'true' : undefined}
      >
        <header className={styles.header}>
          <h3>{title}</h3>
          {showCloseButton && (
            <button type="button" className={styles.close} onClick={onClose} aria-label={t('action.close')}>
              <X size={18} />
            </button>
          )}
        </header>
        <DialogFeedbackSlot layer={zIndex} />
        <div className={styles.body}>{children}</div>
        {footer && <footer className={styles.footer}>{footer}</footer>}
      </div>
    </div>
  );
}
