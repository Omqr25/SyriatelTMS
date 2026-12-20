import { Link } from "react-router-dom";
import buttonStyles from "../../components/ui/Button.module.css";
import styles from "./TraineeSurveys.module.css";

export default function SurveyActionLink({ to, children }) {
  return (
    <Link to={to} className={`${buttonStyles.btn} ${buttonStyles.primary} ${buttonStyles.md} ${styles.link}`}>
      {children}
    </Link>
  );
}
