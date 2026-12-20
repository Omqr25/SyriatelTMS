import Pagination from "../../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../../hooks/useCardPage";
import layout from "../../../../components/layout/PageLayout.module.css";
import { useCallback } from "react";
import { AnnouncementCard } from "../../../../components/listings/ListingCard";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import Badge from "../../../../components/ui/Badge";
import styles from "./AnnouncementPage.module.css";
import useAnnouncements from "../../../../hooks/useAnnouncements.js";
import Loading from "../../../../components/ui/Loading.jsx";

import { useNotifications } from "../../../../context/NotificationContext";
import { getAnnouncementsTraineeApi } from "../../../../Api/Trainee/announcementApi";
import { effectiveSurveyStatus, statusTone, surveyTimeFormatter, traineeSurveyPath } from "../../../../features/surveys/surveyPresentation";

function SurveyAnnouncement({ announcement, locale, t }) {
  const path = traineeSurveyPath(announcement.survey_id);
  if (!path) return null;
  const closesAt = announcement.survey_closes_at;
  const status = effectiveSurveyStatus({ status: announcement.survey_status ?? "open", closes_at: closesAt });
  return (
    <div className={styles.surveyActions}>
      <Badge tone={statusTone(status)}>{t(`traineeSurvey:status.${status}`)}</Badge>
      {closesAt && <span>{t("traineeSurvey:closesAt", { date: surveyTimeFormatter(locale).format(new Date(closesAt)) })}</span>}
      <Link to={path}>{t(status === "open" ? "traineeSurvey:open" : "traineeSurvey:view")}</Link>
    </div>
  );
}

export default function AnnouncementsPage() {
  const { t, i18n } = useTranslation("hr");
  const dateFormat = new Intl.DateTimeFormat(i18n.language, {
    dateStyle: "medium",
    timeStyle: "short",
  });
  const { refresh, announcementRevision } = useNotifications();
  const loadAnnouncements = useCallback(async () => {
    const result = await getAnnouncementsTraineeApi();
    refresh();
    return result;
  }, [refresh]);
  const { announcements, loading } = useAnnouncements(loadAnnouncements, undefined, announcementRevision);

  const cards = useCardPage(announcements, cardPageSizes.announcements);
  return (
    <div className={layout.stack} data-page-scroll="">
      {loading ? <Loading /> : <>
        <section className={styles.list} aria-label={t("announcements.listTitle")}>
          {cards.items.map((a) => (
            <AnnouncementCard key={a.id} announcement={a} dateFormat={dateFormat}>
              <SurveyAnnouncement announcement={a} locale={i18n.language} t={t} />
            </AnnouncementCard>
          ))}
        </section>
        <Pagination {...cards.pagination} />
      </>}
    </div>
  );
}
