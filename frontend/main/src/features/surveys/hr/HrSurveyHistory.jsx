import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Select } from "../../../components/ui/Field";
import Modal from "../../../components/ui/Modal";
import Pagination from "../../../components/ui/Pagination";
import { previewSurveyHistory, listSurveyHistory, surveyAction } from "./hrSurveyApi";
import { CohortField } from "./HrSurveyFields";
import { SurveyFailure, SurveyPreview, SurveyStatus } from "./HrSurveySummary";
import styles from "./HrSurveys.module.css";

export default function HrSurveyHistory({ programs, currentProgramId, onClose, onCloned }) {
  const { t, i18n } = useTranslation("hrSurvey");
  const locale = i18n.resolvedLanguage;
  const [program, setProgram] = useState("");
  const [scope, setScope] = useState("same");
  const [page, setPage] = useState(1);
  const [history, setHistory] = useState(null);
  const [previewId, setPreviewId] = useState(null);
  const [preview, setPreview] = useState(null);
  const [destination, setDestination] = useState("");
  const [error, setError] = useState(null);
  const [previewError, setPreviewError] = useState(null);
  const [cloning, setCloning] = useState(false);
  const [version, reload] = useState(0);
  const previewPanel = useRef(null);

  useEffect(() => {
    const request = new AbortController();
    setHistory(null);
    setError(null);
    listSurveyHistory({ page, ...(program ? { training_program_id: program, scope } : { scope: "all" }) }, request.signal)
      .then((value) => {
        if (!request.signal.aborted) setHistory(value);
      }).catch((reason) => {
        if (!request.signal.aborted) setError(reason);
      });
    return () => request.abort();
  }, [program, scope, page, version]);

  useEffect(() => {
    if (!previewId) return undefined;
    const request = new AbortController();
    setPreview(null);
    setPreviewError(null);
    previewPanel.current?.scrollIntoView?.({ block: "nearest" });
    previewSurveyHistory(previewId, request.signal).then((value) => {
      if (request.signal.aborted) return;
      setPreview(value);
      setDestination(String(currentProgramId ?? (program || value.training_program_id)));
    }).catch((reason) => {
      if (!request.signal.aborted) setPreviewError(reason);
    });
    return () => request.abort();
  }, [previewId, program, currentProgramId]);

  function changeFilter(set, value) {
    set(value);
    setPage(1);
    setPreviewId(null);
  }

  async function clone(event) {
    event.preventDefault();
    if (cloning) return;
    setCloning(true);
    setPreviewError(null);
    try {
      const newDraft = await surveyAction(preview.id, "clone", { training_program_id: Number(destination) }, locale);
      onCloned(newDraft);
    } catch (reason) {
      setPreviewError(reason);
    } finally {
      setCloning(false);
    }
  }

  return (
    <Modal title={t("history")} dialogClassName={styles.dialog} onClose={() => !cloning && onClose()}>
      <div className={styles.stack}>
        <div className={styles.fields}>
          <CohortField programs={programs} title={t("cohort")} placeholder={t("allCohorts")}
            value={program} disabled={cloning} onChange={(event) => changeFilter(setProgram, event.target.value)} />
          {program && (
            <Field label={t("historyScope")}>
              <Select value={scope} disabled={cloning} onChange={(event) => changeFilter(setScope, event.target.value)}>
                <option value="same">{t("sameCohort")}</option>
                <option value="other">{t("otherCohorts")}</option>
              </Select>
            </Field>
          )}
        </div>
        <SurveyFailure error={error} t={t} onReload={() => reload((value) => value + 1)} />
        {!history && !error && <p role="status">{t("loading")}</p>}
        {history?.data.length === 0 && <p>{t("noHistory")}</p>}
        {history?.data.map((item) => (
          <Card key={item.id} className={styles.record}>
            <div className={styles.recordMain}>
              <strong dir="auto">{item.title}</strong>
              <div className={styles.chips}>
                <SurveyStatus survey={item} t={t} />
                <bdi>{item.training_program?.name}</bdi>
                {item.questions_count != null && <span>{t("questionCount", { count: item.questions_count })}</span>}
                {item.published_at && item.counts && <span>{t("completionRatio", item.counts)}</span>}
              </div>
            </div>
            <Button variant="secondary" size="sm" disabled={cloning} onClick={() => setPreviewId(item.id)}>{t("preview")}</Button>
          </Card>
        ))}
        {history && <Pagination currentPage={history.current_page} totalPages={history.last_page}
          onPageChange={(value) => { setPage(value); setPreviewId(null); }} />}
        {previewId && (
          <section ref={previewPanel} className={styles.previewPanel} aria-label={t("preview")}>
            <SurveyFailure error={previewError} t={t} />
            {!preview && !previewError && <p role="status">{t("loading")}</p>}
            {preview && (
              <>
                <h4 dir="auto">{preview.title}</h4>
                <SurveyPreview survey={preview} t={t} locale={locale} />
                <form className={styles.stack} onSubmit={clone}>
                  <CohortField programs={programs} title={t("cloneCohort")} placeholder={t("selectCohort")}
                    value={destination} required disabled={cloning} onChange={(event) => setDestination(event.target.value)} />
                  <div className={styles.actions}><Button type="submit" loading={cloning}>{t("clone")}</Button></div>
                </form>
              </>
            )}
          </section>
        )}
      </div>
    </Modal>
  );
}
