import Pagination from "../../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../../hooks/useCardPage";
import layout from "../../../../components/layout/PageLayout.module.css";
import { useCallback } from "react";
import { Clock } from "lucide-react";
import { useTranslation } from "react-i18next";
import SurveyActionLink from "../../../../features/surveys/SurveyActionLink";
import Badge from "../../../../components/ui/Badge";
import Card from "../../../../components/ui/Card";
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
      <SurveyActionLink to={path}>{t(status === "open" ? "traineeSurvey:open" : "traineeSurvey:view")}</SurveyActionLink>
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
            <Card key={a.id}>
              <div className={styles.top}>
                <h4>{a.title}</h4>
                <Badge>{a.publisher?.name}</Badge>
              </div>
              <p className={styles.details}>{a.description}</p>
              <div className={styles.dates}>
                <span className={styles.date}>
                  <Clock size={14} aria-hidden="true" /> {t("announcements.published")}
                  <time dateTime={a.created_at}>
                    {a.created_at ? dateFormat.format(new Date(a.created_at)) : a.announced_at}
                  </time>
                </span>
                {a.updated_at && a.updated_at !== a.created_at && (
                  <span className={styles.date}>
                    {t("announcements.updated")}
                    <time dateTime={a.updated_at}>{dateFormat.format(new Date(a.updated_at))}</time>
                  </span>
                )}
              </div>
              <SurveyAnnouncement announcement={a} locale={i18n.language} t={t} />
            </Card>
          ))}
        </section>
        <Pagination {...cards.pagination} />
      </>}
    </div>
  );
}
