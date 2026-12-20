import { CalendarDays, ClipboardList, Users } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./ListingCard.module.css";

function Megaphone() {
  return (
    <svg viewBox="0 0 80 80" fill="none" stroke="currentColor" strokeWidth="3.6"
      strokeLinejoin="round" strokeLinecap="round" aria-hidden="true">
      <path d="M24 28Q42 25 61 10Q66 7 66 13V60Q66 65 61 62Q43 48 24 48H14Q5 48 5 38T14 28ZM24 28V48M66 26C78 26 78 46 66 46M17 48L24 68Q26 73 32 71Q37 69 34 64L28 49" />
    </svg>
  );
}

export function AnnouncementList({ children }) {
  const { t } = useTranslation("hr");
  return (
    <section className={styles.list} aria-label={t("announcements.listTitle")}>
      <header className={styles.banner}>
        <Megaphone />
        <div>
          <h2>{t("nav.announcements")}</h2>
          <p>{t("announcements.subtitle")}</p>
        </div>
      </header>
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
      <div className={styles.art} aria-hidden="true">
        {survey ? <ClipboardList strokeWidth={1.35} /> : <Megaphone />}
      </div>
      <div className={styles.content}>
        <div className={styles.badges}>{badge}</div>
        <h4 dir="auto">{title}</h4>
        {description && <p dir="auto">{description}</p>}
        <div className={styles.footer}>
          <div className={styles.metadata}>{metadata}</div>
          {actions && <div className={styles.actions}>{actions}</div>}
        </div>
        {children}
      </div>
    </article>
  );
}
