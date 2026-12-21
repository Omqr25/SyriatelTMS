import { ArrowRight, CalendarDays, ClipboardList, Megaphone, Users } from "lucide-react";
import { useId } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import Button from "../ui/Button";
import Modal from "../ui/Modal";
import styles from "./ListingCard.module.css";

export function ListingAction({ to, children, ...props }) {
  const content = <>{children}<ArrowRight size={16} className={styles.arrow} aria-hidden="true" /></>;
  return to
    ? <Link className={styles.action} to={to} {...props}>{content}</Link>
    : <Button variant="secondary" className={styles.action} {...props}>{content}</Button>;
}

export function ListingDate({ children }) {
  return (
    <span className={styles.date}>
      <CalendarDays size={18} aria-hidden="true" />
      <span>{children}</span>
    </span>
  );
}

export function ListingCard({ survey = false, title, description, metadata, menu, footer, primaryAction }) {
  const Icon = survey ? ClipboardList : Megaphone;
  return (
    <article className={styles.card}>
      {(metadata || menu) && <header className={styles.header}>
        <div className={styles.metadata}>{metadata}</div>
        {menu}
      </header>}
      <div className={styles.content}>
        <span className={styles.icon}><Icon size={34} aria-hidden="true" /></span>
        <div className={styles.body}>
          <h4 dir="auto">{title}</h4>
          {description && <p className={styles.description} dir="auto">{description}</p>}
        </div>
      </div>
      {(footer || primaryAction) && <footer className={styles.footer}>
        <div className={styles.footerDetails}>{footer}</div>
        {primaryAction && <div className={survey ? styles.surveyAction : styles.footerAction}>{primaryAction}</div>}
      </footer>}
    </article>
  );
}

export function AnnouncementCard({ title, menu, onOpen }) {
  const { t } = useTranslation("hr");
  const titleId = useId();
  return (
    <article className={`${styles.card} ${styles.announcement}`}>
      <div className={styles.content}>
        <span className={styles.icon}><Megaphone size={24} aria-hidden="true" /></span>
        <div className={styles.body}>
          <h4 id={titleId}><bdi>{title}</bdi></h4>
        </div>
      </div>
      <div className={styles.announcementActions}>
        <ListingAction aria-haspopup="dialog" aria-describedby={titleId} onClick={onOpen}>
          {t("announcements.open")}
        </ListingAction>
        {menu}
      </div>
    </article>
  );
}

export function AnnouncementDetailsDialog({ announcement, formatDateTime, audience, status, deadline, surveyAction, onClose }) {
  const { t } = useTranslation("hr");
  const { title, description, publisher, created_at, updated_at, announced_at } = announcement;
  const published = created_at && formatDateTime ? formatDateTime(new Date(created_at)) : announced_at;
  return (
    <Modal title={title} onClose={onClose} dialogClassName={styles.announcementDialog} footer={surveyAction}>
      <div className={styles.announcementDetails}>
        <p className={styles.description}><bdi>{description}</bdi></p>
        <div className={styles.metadata}>
          {publisher?.name && <span className={styles.sender}><Users size={17} aria-hidden="true" /><bdi>{publisher.name}</bdi></span>}
          {audience && <span><bdi>{audience}</bdi></span>}
          {published && <ListingDate>{t("announcements.published")} <time dateTime={created_at}>{published}</time></ListingDate>}
          {formatDateTime && updated_at && updated_at !== created_at && (
            <ListingDate>{t("announcements.updated")} <time dateTime={updated_at}>{formatDateTime(new Date(updated_at))}</time></ListingDate>
          )}
          {status}
          {deadline}
        </div>
      </div>
    </Modal>
  );
}
