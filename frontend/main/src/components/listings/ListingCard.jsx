import { CalendarDays, ClipboardList, Megaphone, Users } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./ListingCard.module.css";

export function AnnouncementList({ children }) {
  const { t } = useTranslation("hr");
  return (
    <section className={styles.list} aria-label={t("announcements.listTitle")}>
      {children}
    </section>
  );
}

export function AnnouncementCard({ announcement, audience, dateFormat, actions, children }) {
  const { t } = useTranslation("hr");
  const { title, description, publisher, created_at, updated_at, announced_at } = announcement;
  return (
    <ListingCard title={title} description={description} actions={actions}
      badge={<>
        {publisher?.name && <span className={styles.publisher}><Users size={18} aria-hidden="true" /><bdi>{publisher.name}</bdi></span>}
        {audience && <span className={styles.audience}>{audience}</span>}
      </>}
      metadata={<>
        <span className={styles.date}>
          <CalendarDays size={20} aria-hidden="true" />
          {dateFormat && t("announcements.published")}
          <time dateTime={created_at}>{dateFormat && created_at ? dateFormat.format(new Date(created_at)) : announced_at}</time>
        </span>
        {dateFormat && updated_at && updated_at !== created_at && (
          <span className={styles.date}>
            {t("announcements.updated")}
            <time dateTime={updated_at}>{dateFormat.format(new Date(updated_at))}</time>
          </span>
        )}
      </>}>
      {children}
    </ListingCard>
  );
}

export function ListingCard({ survey, title, description, badge, metadata, actions, children }) {
  return (
    <article className={styles.card}>
      <div className={styles.content}>
        {survey ? (
          <header className={styles.surveyHeader}>
            <ClipboardList className={styles.icon} aria-hidden="true" />
            <h4 dir="auto">{title}</h4>
            {badge}
          </header>
        ) : (
          <>
            <header className={styles.badges}>
              <Megaphone className={styles.icon} aria-hidden="true" />
              {badge}
            </header>
            <h4 dir="auto">{title}</h4>
          </>
        )}
        {description && <p dir="auto">{description}</p>}
        <div className={styles.footer}>
          <div className={styles.metadata}>{metadata}</div>
          {actions && <div className={survey ? styles.surveyAction : styles.actions}>{actions}</div>}
        </div>
        {children}
      </div>
    </article>
  );
}
