import { Select } from "../../../components/ui/Field";
import { useEffect, useState } from "react";
import { Download } from "lucide-react";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import Pagination from "../../../components/ui/Pagination";
import { downloadSurveyExport, getSurveyAnalytics, listSurveyResponses } from "./hrSurveyApi";
import { SurveyFailure } from "./HrSurveySummary";
import { formatSurveyDate } from "./surveyFields";
import styles from "./HrSurveys.module.css";

function useReport(load, dependencies, refresh = false) {
  const [result, setResult] = useState({ data: null });
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    let request;
    function read() {
      request?.abort();
      request = new AbortController();
      const { signal } = request;
      load(signal).then((data) => {
        if (!signal.aborted) setResult({ data });
      }).catch((error) => {
        if (!signal.aborted) setResult((old) => ({ ...old, error }));
      });
    }

    read();
    const timer = refresh && window.setInterval(() => {
      if (document.visibilityState === "visible") read();
    }, 30_000);
    return () => {
      request?.abort();
      if (timer) window.clearInterval(timer);
    };
  }, [...dependencies, revision, refresh]);

  return { ...result, reload: () => setRevision((value) => value + 1) };
}

function Metrics({ analytics, t, locale }) {
  const number = new Intl.NumberFormat(locale, { maximumFractionDigits: 2 });
  const percent = new Intl.NumberFormat(locale, { style: "percent", maximumFractionDigits: 1 });
  return (
    <div className={styles.stack}>
      <div className={styles.metricGrid}>
        {["pending", "draft", "submitted", "excluded"].map((key) => (
          <Card as="div" key={key} className={styles.metric}>
            <span>{t(`metrics.${key}`)}</span>
            <strong>{number.format(analytics[key])}</strong>
          </Card>
        ))}
      </div>
      <div className={styles.chartItem}>
        <span>{t("responseRate")}</span>
        <meter min={0} max={100} value={analytics.response_rate}
          aria-label={t("responseRate")} />
        <strong>{percent.format(analytics.response_rate / 100)}</strong>
      </div>
    </div>
  );
}

function QuestionReport({ question, t, locale }) {
  const number = new Intl.NumberFormat(locale, { maximumFractionDigits: 4 });
  return (
    <div className={styles.analysisQuestion}>
      <strong dir="auto">{question.prompt}</strong>
      <span className={styles.muted}>{t("answered", { count: question.answered })}</span>
      {question.options?.map(({ id, label, count }) => (
        <div className={styles.chartItem} key={id}>
          <span dir="auto">{label}</span>
          <meter min={0} max={Math.max(question.answered, 1)} value={count} aria-label={label} />
          <strong>{number.format(count)}</strong>
        </div>
      ))}
      {question.type === "number" && question.average != null && (
        <div className={styles.chips}>
          {[["average", "average"], ["min", "minReading"], ["max", "maxReading"]].map(([key, text]) => (
            <span key={key}>{t(text, { value: number.format(question[key]) })}</span>
          ))}
        </div>
      )}
    </div>
  );
}

function ResponseList({ id, department, t, locale, context }) {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useReport((signal) => listSurveyResponses(id, page, signal, department || undefined, ...context), [id, page, department, ...context]);
  return (
    <div className={styles.stack}>
      {!data && !error && <p role="status">{t("loading")}</p>}
      <SurveyFailure error={error} t={t} onReload={reload} />
      {data?.data?.length === 0 && <p>{t("noResponses")}</p>}
      {data?.data?.map((response, index) => (
        <details className={styles.collapsible} key={response.id ?? `${data.current_page}:${index}`}>
          <summary>
            <bdi>{response.trainee_name ?? t("anonymousResponse")}</bdi>
            {response.trainee_email && <span> · <bdi>{response.trainee_email}</bdi></span>}
            {response.submitted_at && <span> · {formatSurveyDate(response.submitted_at, locale)}</span>}
          </summary>
          {response.answers.length === 0 && <p>{t("noAnswers")}</p>}
          <dl className={styles.answers}>
            {response.answers.map((answer) => (
              <div key={answer.question_id}>
                <dt dir="auto">{answer.prompt}</dt>
                <dd dir="auto">{answer.text_value ?? answer.numeric_value ?? answer.option_labels?.join(" · ")}</dd>
              </div>
            ))}
          </dl>
        </details>
      ))}
      {data && <Pagination currentPage={data.current_page} totalPages={data.last_page} onPageChange={setPage} />}
    </div>
  );
}

export default function HrSurveyAnalytics({ id, status, t, locale, programId }) {
  const context = programId ? [programId] : [];
  const [department, setDepartment] = useState("");
  const { data, error, reload } = useReport((signal) => getSurveyAnalytics(id, signal, department, ...context), [id, status, department, ...context], status === "open");
  const [showResponses, setShowResponses] = useState(false);
  const [exporting, setExporting] = useState(null);
  const [exportError, setExportError] = useState(null);

  async function exportReport(format) {
    setExporting(format);
    setExportError(null);
    try {
      await downloadSurveyExport(id, format, locale, department || undefined, ...context);
    } catch (reason) {
      setExportError(reason);
    } finally {
      setExporting(null);
    }
  }

  return (
    <section className={styles.analytics} aria-label={t("analytics")}>
      <h4>{t("analytics")}</h4>
      {!data && !error && <p role="status">{t("loading")}</p>}
      <SurveyFailure error={error} t={t} onReload={reload} />
      {data && (
        <>
          {Boolean(data.departments?.length) && <label>
            {t("departmentFilter")}
            <Select value={department} onChange={(event) => setDepartment(event.target.value)}>
              <option value="">{t("allDepartments")}</option>
              {data.departments.map((entry) => <option key={entry.department_snapshot_id} value={entry.department_snapshot_id}>
                {entry.department_snapshot_name}
              </option>)}
            </Select>
          </label>}
          <Metrics analytics={data} t={t} locale={locale} />
          <details className={styles.collapsible}>
            <summary>{t("questionBreakdown")}</summary>
            <div className={styles.stack}>
              {data.questions.map((question) => <QuestionReport key={question.id} question={question} t={t} locale={locale} />)}
            </div>
          </details>
          <details className={styles.collapsible} onToggle={(event) => setShowResponses(event.currentTarget.open)}>
            <summary>{t("individualResponses")}</summary>
            {showResponses && <ResponseList key={department} id={id} department={department} context={context} t={t} locale={locale} />}
          </details>
          <div className={styles.actions}>
            {["xlsx", "csv"].map((format) => (
              <Button key={format} variant="secondary" icon={Download} disabled={Boolean(exporting)}
                loading={exporting === format} onClick={() => exportReport(format)}>
                {t("export", { format: format.toUpperCase() })}
              </Button>
            ))}
          </div>
          <SurveyFailure error={exportError} t={t} />
        </>
      )}
    </section>
  );
}
