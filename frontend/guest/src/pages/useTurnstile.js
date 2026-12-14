import { useCallback, useEffect, useRef, useState } from "react";

const sitekey = import.meta.env.VITE_TURNSTILE_SITE_KEY;

export default function useTurnstile(active, language) {
  const container = useRef(null);
  const widget = useRef(null);
  const [token, setToken] = useState("");
  const [failed, setFailed] = useState(false);

  const reset = useCallback(() => {
    setToken("");
    if (widget.current != null) window.turnstile.reset(widget.current);
  }, []);

  useEffect(() => {
    if (!active || !sitekey) return;
    let disposed = false;
    const fail = () => {
      if (disposed) return;
      setToken("");
      setFailed(true);
    };
    const render = () => {
      if (disposed) return;
      try {
        widget.current = window.turnstile.render(container.current, {
          sitekey,
          action: "trainee_register",
          language,
          "refresh-expired": "manual",
          "expired-callback": reset,
          "error-callback": fail,
          callback: (value) => {
            if (disposed) return;
            setFailed(false);
            setToken(value);
          },
        });
      } catch {
        fail();
      }
    };

    let script = document.getElementById("turnstile-api");
    if (window.turnstile) {
      render();
    } else {
      if (!script) {
        script = document.createElement("script");
        script.id = "turnstile-api";
        script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
        document.head.appendChild(script);
      }
      script.addEventListener("load", render);
      script.addEventListener("error", fail);
    }
    return () => {
      disposed = true;
      script?.removeEventListener("load", render);
      script?.removeEventListener("error", fail);
      if (widget.current != null) window.turnstile.remove(widget.current);
      widget.current = null;
      setToken("");
    };
  }, [active, language, reset]);

  return { container, token, reset, failed: !sitekey || failed };
}
