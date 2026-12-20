import { ClipboardList, Megaphone } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./ListingCard.module.css";

export function ListingCard({ survey = false, title, description, metadata, menu, primaryAction, children }) {
  const Icon = survey ? ClipboardList : Megaphone;
  return (
    <article className={styles.card}>
      <span className={styles.icon}><Icon size={22} aria-hidden="true" /></span>
      <div className={styles.body}>
        <header className={styles.header}>
          <div className={styles.metadata}>{metadata}</div>
          {menu}
        </header>
        <h4 dir="auto">{title}</h4>
        {description && <p className={styles.description} dir="auto">{description}</p>}
        {primaryAction && <div className={styles.primaryAction}>{primaryAction}</div>}
        {children}
      </div>
    </article>
  );
}

export function AnnouncementCard({ announcement, dateFormat, audience, menu, children }) {
  const { t } = useTranslation("hr");
  const { title, description, publisher, created_at, updated_at, announced_at } = announcement;
  const published = created_at && dateFormat ? dateFormat.format(new Date(created_at)) : announced_at;
  return (
    <ListingCard title={title} description={description} menu={menu} metadata={<>
      {publisher?.name && <bdi className={styles.sender}>{publisher.name}</bdi>}
      {published && <span>{t("announcements.published")} <time dateTime={created_at}>{published}</time></span>}
      {dateFormat && updated_at && updated_at !== created_at && (
        <span>{t("announcements.updated")} <time dateTime={updated_at}>{dateFormat.format(new Date(updated_at))}</time></span>
      )}
      {audience && <span>{audience}</span>}
    </>}>
      {children}
    </ListingCard>
  );
}
