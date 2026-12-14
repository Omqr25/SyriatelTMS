import { meetsPasswordPolicy, usePasswordMinimum } from "./passwordPolicy";
import { useState } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import Button from "../../components/ui/Button";
import { Field, Input } from "../../components/ui/Field";
import LanguageSwitcher from "../../components/layout/LanguageSwitcher";
import Logo from "../../components/layout/Logo";
import form from "../../components/ui/Form.module.css";
import styles from "./LoginPage.module.css";
import { requestPasswordReset, resetPassword } from "../../Api/passwordResetApi";
import { useAuth } from "../../context/AuthContext";

export default function PasswordRecoveryPage({ reset = false }) {
  const { t } = useTranslation("auth");
  const { invalidateAccountSessions } = useAuth();
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const token = params.get("token") || "";
  const email = params.get("email") || "";
  const activation = reset && params.get("activate") === "1";
  const invalidLink = reset && (!token || !email);
  const minimum = usePasswordMinimum(reset && !invalidLink);
  const [loading, setLoading] = useState(false);
  const [success, setSuccess] = useState(false);
  const [error, setError] = useState("");

  async function handleSubmit(event) {
    event.preventDefault();
    if (loading || invalidLink) return;
    const fields = new FormData(event.currentTarget);
    setError("");
    if (reset && fields.get("password") !== fields.get("password_confirmation")) {
      setError(t("recovery.passwordMismatch"));
      return;
    }
    if (reset && !meetsPasswordPolicy(fields.get("password"), minimum)) {
      setError(t("recovery.passwordHint", { minimum }));
      return;
    }
    setLoading(true);
    try {
      if (reset) {
        const { data } = await resetPassword({
          token,
          email,
          password: fields.get("password"),
          password_confirmation: fields.get("password_confirmation"),
        });
        if (data) invalidateAccountSessions(data.user_id, data.session_version);
        toast.success(t(activation ? "recovery.activateSuccess" : "recovery.resetSuccess"));
        navigate("/login", { replace: true });
      } else {
        await requestPasswordReset(fields.get("email").trim());
        setSuccess(true);
      }
    } catch (err) {
      if (reset && err.response?.status === 503) {
        toast.error(t("recovery.resetFailed"));
        return;
      }
      const data = err.response?.data;
      const validationErrors = data?.errors ? Object.values(data.errors).flat().join(" ") : "";
      setError(validationErrors || data?.message || t("recovery.requestFailed"));
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className={styles.page}>
      <aside className={styles.hero}>
        <div className={styles.heroText}>
          <h1>{t("heroTitle")}</h1>
          <p>{t("heroText")}</p>
        </div>
      </aside>
      <main className={styles.side}>
        <div className={styles.lang}><LanguageSwitcher /></div>
        <div className={styles.card}>
          <Logo height={64} className={styles.logo} />
          <h2>{t(activation ? "recovery.activateTitle" : reset ? "recovery.resetTitle" : "recovery.forgotTitle")}</h2>
          <p className={styles.subtitle}>{t(activation ? "recovery.activateDescription" : reset ? "recovery.resetDescription" : "recovery.forgotDescription")}</p>
          {success ? (
            <p className={styles.notice} role="status">
              {t("recovery.emailSent")}
            </p>
          ) : invalidLink ? (
            <p className={styles.error} role="alert">{t("recovery.invalidLink")}</p>
          ) : (
            <form className={form.form} onSubmit={handleSubmit}>
              <Field label={t("label.email", { ns: "common" })}>
                <Input type="email" name="email" autoComplete="email" required
                  defaultValue={reset ? email : ""} readOnly={reset} disabled={loading} />
              </Field>
              {reset && (
                <>
                  <Field label={t("recovery.newPassword")}>
                    <Input type="password" name="password" autoComplete="new-password"
                      minLength={minimum} required disabled={loading} aria-describedby="password-hint" />
                  </Field>
                  <p id="password-hint" className={styles.hint}>{t("recovery.passwordHint", { minimum })}</p>
                  <Field label={t("recovery.confirmPassword")}>
                    <Input type="password" name="password_confirmation" autoComplete="new-password"
                      minLength={minimum} required disabled={loading} />
                  </Field>
                </>
              )}
              {error && <p className={styles.error} role="alert">{error}</p>}
              <Button type="submit" size="lg" fullWidth loading={loading}>
                {t(activation ? "recovery.activateSubmit" : reset ? "recovery.resetSubmit" : "recovery.sendLink")}
              </Button>
            </form>
          )}
          {reset && !success && (
            <Link className={styles.link} to="/forgot-password">{t("recovery.requestNewLink")}</Link>
          )}
          <Link className={styles.link} to="/login">{t("recovery.backToLogin")}</Link>
        </div>
      </main>
    </div>
  );
}
