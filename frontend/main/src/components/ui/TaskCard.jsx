import { ArrowUpLeft, CalendarDays, Paperclip } from "lucide-react";
import Card, { CardBody, CardFooter, CardHeader } from "./Card";
import StatusBadge from "./StatusBadge";
import styles from "./TaskCard.module.css";

export default function TaskCard({
  title, description, deadline, attachmentCount, attachmentLabel,
  status, statusLabel, children, footer, className = "", ...cardProps
}) {
  return <Card className={`${styles.card} ${className}`} {...cardProps}>
    <CardHeader title={title} actions={<ArrowUpLeft className={styles.arrow} size={18} aria-hidden="true" />}>
      <p className={styles.description}>{description}</p>
    </CardHeader>
    <CardBody>
      <div className={styles.info}>
        <span><CalendarDays size={16} aria-hidden="true" />{deadline}</span>
        {children}
      </div>
    </CardBody>
    <CardFooter>
      <StatusBadge domain="task" status={status}>{statusLabel}</StatusBadge>
      <div className={styles.stats}>
        <span title={attachmentLabel}><Paperclip size={15} aria-hidden="true" />{attachmentCount}</span>
        {footer}
      </div>
    </CardFooter>
  </Card>;
}
