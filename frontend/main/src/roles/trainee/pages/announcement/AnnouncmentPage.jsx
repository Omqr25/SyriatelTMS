import Pagination from "../../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../../hooks/useCardPage";
import layout from "../../../../components/layout/PageLayout.module.css";
import { useCallback, useState } from "react";
import { AnnouncementCard, AnnouncementDetailsDialog, ListingAction, ListingDate } from "../../../../components/listings/ListingCard";
import { useTranslation } from "react-i18next";
import Badge from "../../../../components/ui/Badge";
import styles from "./AnnouncementPage.module.css";
import useAnnouncements from "../../../../hooks/useAnnouncements.js";
import Loading from "../../../../components/ui/Loading.jsx";

import { useNotifications } from "../../../../context/NotificationContext";
import { getAnnouncementsTraineeApi } from "../../../../Api/Trainee/announcementApi";
import { effectiveSurveyStatus, statusTone, surveyTimeFormatter, traineeSurveyPath } from "../../../../features/surveys/surveyPresentation";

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
  const [openAnnouncementId, setOpenAnnouncementId] = useState(null);
  const openAnnouncement = announcements.find(({ id }) => id === openAnnouncementId);
  const path = traineeSurveyPath(openAnnouncement?.survey_id);
  const closesAt = openAnnouncement?.survey_closes_at;
  const status = path && effectiveSurveyStatus({ status: openAnnouncement.survey_status ?? "open", closes_at: closesAt });

  return (
    <div className={layout.stack} data-page-scroll="">
      {loading ? <Loading /> : <>
        <section className={styles.list} aria-label={t("announcements.listTitle")}>
          {cards.items.map((announcement) => (
            <AnnouncementCard key={announcement.id} title={announcement.title}
              onOpen={() => setOpenAnnouncementId(announcement.id)} />
          ))}
        </section>
        <Pagination {...cards.pagination} />
        {openAnnouncement && (
          <AnnouncementDetailsDialog announcement={openAnnouncement} formatDateTime={dateFormat.format}
            onClose={() => setOpenAnnouncementId(null)}
            status={path && <Badge tone={statusTone(status)}>{t(`traineeSurvey:status.${status}`)}</Badge>}
            deadline={path && closesAt && <ListingDate>
              {t("traineeSurvey:closesAt", { date: surveyTimeFormatter(i18n.language).format(new Date(closesAt)) })}
            </ListingDate>}
            surveyAction={path ? <ListingAction to={path}>
              {t(status === "open" ? "traineeSurvey:open" : "traineeSurvey:view")}
            </ListingAction> : undefined} />
        )}
      </>}
    </div>
  );
}
