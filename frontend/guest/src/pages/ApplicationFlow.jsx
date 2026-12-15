import { requestHeaders } from "../requestHeaders";
import { useCallback, useEffect, useState } from "react";
import { Link, Navigate, useNavigate, useParams } from "react-router-dom";
import { CheckCircle2, ShieldCheck } from "lucide-react";
import { useTranslation } from "react-i18next";
import axios from "axios";
import { apiBase } from "../apiBase";
import Application from "./Application";
import useTurnstile from "./useTurnstile";
import styles from "./Application.module.css";

function Verification({ returning, onVerified }) {
  const { t, i18n } = useTranslation();
  const language = i18n.resolvedLanguage;
  const { token, container, failed, reset } = useTurnstile(true, language);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!token || error) return;
    const controller = new AbortController();
    axios.post(
      `${apiBase}/application/verify`,
      { "cf-turnstile-response": token },
      { signal: controller.signal, headers: { ...requestHeaders(true), "Accept-Language": language } },
    ).then(({ data }) => {
      if (controller.signal.aborted) return;
      if (typeof data?.session !== "string" || !data.session) {
        setError(t("verification.invalidResponse"));
        return;
      }
      onVerified(data.session);
    }).catch((reason) => {
      if (controller.signal.aborted) return;
      const { response } = reason;
      if (!response) {
        setError(t("verification.connectionFailed"));
      } else if (response.status >= 500) {
        setError(t("verification.unavailable"));
      } else {
        setError(response.data?.message || t("verification.failed"));
      }
    });
    return () => controller.abort();
  }, [token, error, language, onVerified, t]);

  return (
    <section className={styles.verification}>
      <div className={styles.successCard}>
        <ShieldCheck size={44} color="#e50914" aria-hidden />
        <h1>{t("verification.title")}</h1>
        <p aria-live="polite">
          {t(token && !error ? "verification.checking" : returning ? "verification.resume" : "verification.intro")}
        </p>
        <div ref={container} className={styles.challenge} />
        {(error || failed) && <p role="alert">{error || t("form.errors.verification")}</p>}
        {error && (
          <button className={styles.homeButton} onClick={() => { reset(); setError(""); }}>
            {t("verification.retry")}
          </button>
        )}
        <Link className={styles.back} to="/">{t("nav.home")}</Link>
      </div>
    </section>
  );
}

export default function ApplicationFlow() {
  const { t } = useTranslation();
  const [submitted, setSubmitted] = useState(false);
  const { step } = useParams();
  const navigate = useNavigate();
  const [session, setSession] = useState(null);
  const [expired, setExpired] = useState(false);

  const verified = useCallback((token) => {
    setSubmitted(false);
    setSession({ token, expiresAt: Date.now() + 60 * 60 * 1000 });
    setExpired(false);
    navigate("/apply", { replace: true });
  }, [navigate]);

  if (submitted && !step) {
    return (
      <section className={styles.success}>
        <div className={styles.successCard}>
          <CheckCircle2 className={styles.successIcon} size={64} />
          <h1>{t("form.success.title")}</h1>
          <p>{t("form.success.message")}</p>
          <Link to="/" className={styles.homeButton}>
            {t("nav.home")}
          </Link>
        </div>
      </section>
    );
  }

  const needsCheck = !session || expired || !!step;

  // Keep the mounted form and File objects in memory during re-verification.
  return (
    <>
      {needsCheck && step !== "verify" && <Navigate to="/apply/verify" replace />}
      {step === "verify" && <Verification returning={!!session} onVerified={verified} />}
      {session && (
        <div hidden={needsCheck}>
          <Application
            session={session}
            onExpired={() => setExpired(true)}
            onSubmitted={() => {
              setSession(null);
              setSubmitted(true);
            }}
          />
        </div>
      )}
    </>
  );
}
