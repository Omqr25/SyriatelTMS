import { ArrowLeft, ArrowRight } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "./Button";
import { Link } from "react-router-dom";
import styles from "./Button.module.css";

export default function BackLink({ children, to, onClick, iconOnly = false, ...props }) {
  const { t, i18n } = useTranslation("common");
  const Arrow = (i18n.resolvedLanguage ?? i18n.language) === "ar" ? ArrowRight : ArrowLeft;

  if (onClick) return <Button {...props} icon={Arrow} variant="secondary" onClick={onClick}>
    {iconOnly ? null : children ?? t("action.back")}
  </Button>;

  return (
    <Link {...props} to={to} className={`${styles.btn} ${styles.secondary} ${styles.md} ${styles.backLink}`}>
      <Arrow size={16} aria-hidden="true" />
      {children ?? t("action.back")}
    </Link>
  );
}
