import Card, { CardIcon } from "./Card";
import styles from "./Card.module.css";

export default function StatCard({ label, value, icon, className = "", ...cardProps }) {
  return <Card className={`${styles.stat} ${className}`} {...cardProps}>
    <div>
      <p className={styles.statLabel}>{label}</p>
      <p className={styles.statValue}>{value}</p>
    </div>
    <CardIcon icon={icon} size={48} />
  </Card>;
}
