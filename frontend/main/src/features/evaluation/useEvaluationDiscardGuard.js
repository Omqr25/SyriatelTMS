import { useEffect } from "react";

// Match the certificate editor's in-app link and browser unload protection.
export default function useEvaluationDiscardGuard(dirty, busy, message) {
  useEffect(() => {
    if (!dirty && !busy) return;

    const unload = (event) => {
      event.preventDefault();
      event.returnValue = "";
    };
    const links = (event) => {
      const link = event.target.closest?.("a[href]");
      if (link && !link.target && link.href !== window.location.href && (busy || !window.confirm(message))) {
        event.preventDefault();
        event.stopPropagation();
      }
    };
    window.addEventListener("beforeunload", unload);
    document.addEventListener("click", links, true);
    return () => {
      window.removeEventListener("beforeunload", unload);
      document.removeEventListener("click", links, true);
    };
  }, [dirty, busy, message]);
}
