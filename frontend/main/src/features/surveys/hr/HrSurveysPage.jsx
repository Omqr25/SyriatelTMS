import { ListingAction, ListingCard, ListingDate } from "../../../components/listings/ListingCard";
import { programPhase } from "../../../roles/hr/workspace/programPresentation";
import { useEffect, useState } from "react";
import { Copy, Plus } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import PageHeader from "../../../components/ui/PageHeader";
import Pagination from "../../../components/ui/Pagination";
import TabBar from "../../../components/ui/TabBar";
import HrSurveyEditor from "./HrSurveyEditor";
import HrSurveyHistory from "./HrSurveyHistory";
import { SurveyFailure, SurveyStatus } from "./HrSurveySummary";
import { listSurveys } from "./hrSurveyApi";
import { formatSurveyDate, surveyStatuses } from "./surveyFields";
import styles from "./HrSurveys.module.css";

const filters = ["all", ...surveyStatuses];

function usePrograms() {
  const [programs, setPrograms] = useState([]);
  const [error, setError] = useState(null);
  const [version, reload] = useState(0);
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    const request = new AbortController();
    setError(null);
    setLoading(true);
    getProgramsApi(request.signal).then((response) => {
      if (!request.signal.aborted) setPrograms(response.programs);
    }).catch((reason) => {
      if (!request.signal.aborted) setError(reason);
    }).finally(() => {
      if (!request.signal.aborted) setLoading(false);
    });
    return () => request.abort();
  }, [version]);

  return { programs, error, loading, reload: () => reload((value) => value + 1) };
}

function SurveyRecord({ survey, onOpen, t, locale }) {
  const time = survey.status === "scheduled" ? survey.opens_at : survey.closes_at;
  return (
    <ListingCard survey title={survey.title} description={survey.description} metadata={<>
      <SurveyStatus survey={survey} t={t} />
      {survey.training_program?.name && <bdi>{survey.training_program.name}</bdi>}
      {survey.published_at && survey.counts && <span>{t("completionRatio", survey.counts)}</span>}
    </>} footer={time && <ListingDate>
      {t(survey.status === "scheduled" ? "opens" : "closes", { date: formatSurveyDate(time, locale) })}
    </ListingDate>} primaryAction={<ListingAction onClick={() => onOpen(survey.id)}>
        {t(survey.status === "draft" ? "editDraft" : "viewSurvey")}
      </ListingAction>} />
  );
}

export default function HrSurveysPage() {
  const { t, i18n } = useTranslation("hrSurvey");
  const locale = i18n.resolvedLanguage;
  const [params, setParams] = useSearchParams();
  const requestedStatus = params.get("status");
  const status = filters.includes(requestedStatus) ? requestedStatus : "all";
  const requestedPage = Number(params.get("page"));
  const page = Number.isSafeInteger(requestedPage) && requestedPage > 0 ? requestedPage : 1;
  const recordId = params.get("survey");
  const [newSurvey, setNewSurvey] = useState(false);
  const [showHistory, setShowHistory] = useState(false);
  const [list, setList] = useState(null);
  const [error, setError] = useState(null);
  const [version, setVersion] = useState(0);
  const programs = usePrograms();
  const availablePrograms = programs.programs.filter((program) => !program.archived_at
    && !program.administratively_archived_at && !program.is_draft
    && ["in_progress", "completed"].includes(programPhase(program)));

  function updateParams(values, replace = false) {
    setParams((current) => {
      const next = new URLSearchParams(current);
      Object.entries(values).forEach(([key, value]) => (value == null ? next.delete(key) : next.set(key, value)));
      return next;
    }, { replace });
  }

  function refresh() {
    setVersion((value) => value + 1);
  }

  useEffect(() => {
    const request = new AbortController();
    setList(null);
    setError(null);
    listSurveys({ page, status: status === "all" ? undefined : status }, request.signal).then((value) => {
      if (request.signal.aborted) return;
      if (value.last_page < page) {
        setParams((current) => {
          const next = new URLSearchParams(current);
          next.set("page", value.last_page);
          return next;
        }, { replace: true });
      } else setList(value);
    }).catch((reason) => {
      if (!request.signal.aborted) setError(reason);
    });
    return () => request.abort();
  }, [status, page, setParams, version]);

  const actions = (
    <Button variant="secondary" icon={Copy} onClick={() => setShowHistory(true)}>{t("history")}</Button>
  );

  return (
    <div className={styles.stack}>
      <PageHeader title={t("title")} action={actions} />
      <FloatingActionButton icon={Plus} onClick={() => setNewSurvey(true)} disabled={programs.loading || availablePrograms.length === 0}>
        {t("newSurvey")}
      </FloatingActionButton>
      <SurveyFailure error={programs.error} t={t} onReload={programs.reload} />
      <TabBar label={t("statusFilter")} prefix="survey-status" panelId="survey-status-panel" embedded
        tabs={filters.map((id) => ({ id, text: t(`status.${id}`) }))}
        selected={status} select={(value) => {
          if (status === value) return false;
          updateParams({ status: value === "all" ? null : value, page: null });
          return true;
        }} />
      <div id="survey-status-panel" className={styles.stack} role="tabpanel" aria-labelledby={`survey-status-tab-${status}`}>
        <SurveyFailure error={error} t={t} onReload={refresh} />
        {!list && !error && <p role="status">{t("loading")}</p>}
        {list?.data.length === 0 && <Card><p>{t("noSurveys")}</p></Card>}
        {list?.data.map((survey) => (
          <SurveyRecord key={survey.id} survey={survey} onOpen={(id) => updateParams({ survey: id })} t={t} locale={locale} />
        ))}
        {list && <Pagination currentPage={list.current_page} totalPages={list.last_page}
          onPageChange={(value) => updateParams({ page: value })} />}
      </div>
      {showHistory && <HrSurveyHistory programs={programs.programs} onClose={() => setShowHistory(false)}
        onCloned={(survey) => {
          setShowHistory(false);
          updateParams({ survey: survey.id, status: null, page: null });
          refresh();
        }} />}
      {(newSurvey || recordId) && (
        <HrSurveyEditor key={recordId ?? "new"} id={recordId} programs={programs.programs} availablePrograms={availablePrograms}
          onClose={() => {
            setNewSurvey(false);
            if (recordId) updateParams({ survey: null }, true);
          }} onChanged={refresh} />
      )}
    </div>
  );
}
