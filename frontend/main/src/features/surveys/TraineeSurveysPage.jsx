import Pagination from "../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../hooks/useCardPage";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import SurveyActionLink from "./SurveyActionLink";
import layout from "../../components/layout/PageLayout.module.css";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card from "../../components/ui/Card";
import Loading from "../../components/ui/Loading";
import { useNotifications } from "../../context/NotificationContext";
import { listTraineeSurveys } from "./traineeSurveyApi";
import { effectiveSurveyStatus, statusTone, surveyTimeFormatter, traineeSurveyPath } from "./surveyPresentation";
import styles from "./TraineeSurveys.module.css";

export default function TraineeSurveysPage() {
  const { t, i18n } = useTranslation("traineeSurvey");
  const { announcementRevision } = useNotifications() ?? {};
  const [surveys, setSurveys] = useState(null);
  const cards = useCardPage(surveys ?? [], cardPageSizes.traineeSurveys);
  const [error, setError] = useState(false);
  const [retry, setRetry] = useState(0);
  const formatter = surveyTimeFormatter(i18n.language);

  useEffect(() => {
    const request = new AbortController();
    listTraineeSurveys(request.signal).then((items) => {
      if (request.signal.aborted) return;
      setSurveys(items);
      setError(false);
    }).catch(() => {
      if (!request.signal.aborted) setError(true);
    });
    return () => request.abort();
  }, [announcementRevision, retry]);

  return (
    <div className={layout.stack} data-page-scroll="">
      {error && (
        <Card className={styles.message} role="alert">
          <p>{t("loadError")}</p>
          <Button variant="secondary" onClick={() => setRetry((value) => value + 1)}>{t("retry")}</Button>
        </Card>
      )}
      {!surveys && !error && <Loading />}
      {surveys?.length === 0 && !error && <Card><p>{t("empty")}</p></Card>}
      {cards.items.map((survey) => {
        const status = effectiveSurveyStatus(survey);
        const action = survey.can_respond ? { draft: "resume", pending: "open" }[status] : undefined;
        return (
          <Card key={survey.id} as="article" className={styles.survey}>
            <div className={styles.heading}>
              <h4 dir="auto">{survey.title}</h4>
              <Badge tone={statusTone(status)}>{t(`status.${status}`)}</Badge>
            </div>
            {survey.description && <p className={styles.description} dir="auto">{survey.description}</p>}
            <div className={styles.footer}>
              {survey.closes_at && (
                <p>{t("closesAt", { date: formatter.format(new Date(survey.closes_at)) })}</p>
              )}
              <SurveyActionLink to={traineeSurveyPath(survey.id)}>
                {t(action ?? "view")}
              </SurveyActionLink>
            </div>
          </Card>
        );
      })}
      <Pagination {...cards.pagination} />
    </div>
  );
}
