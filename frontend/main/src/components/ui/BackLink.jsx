import { ArrowLeft, ArrowRight } from "lucide-react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import styles from "./Button.module.css";

export default function BackLink({ children, ...props }) {
  const { t, i18n } = useTranslation("common");
  const Arrow = i18n.resolvedLanguage === "ar" ? ArrowRight : ArrowLeft;

  return (
    <Link {...props} className={`${styles.btn} ${styles.secondary} ${styles.md} ${styles.backLink}`}>
      <Arrow size={16} aria-hidden="true" />
      {children ?? t("action.back")}
    </Link>
  );
}
