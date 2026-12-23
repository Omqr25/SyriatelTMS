import { usePageSort } from "../../../components/ui/useTableSort";
import { isRecruitingProgram } from "../workspace/programPresentation";
import TableActionButton from "../../../components/ui/TableActionButton";
import { useCallback, useEffect, useState } from "react";
import { createPortal } from "react-dom";
import { FileText, Upload } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import {
  confirmEnglishScores,
  downloadEnglishScoreTemplate,
  downloadEnglishScoreExceptions,
  ENGLISH_SCORES_CHANGED,
  getEnglishScoreHistory,
  getEnglishScoreRows,
  previewEnglishScores,
} from "../../../Api/HrApi/englishScoreImportsApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import FileUpload from "../../../components/ui/FileUpload";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import Modal from "../../../components/ui/Modal";
import { Field, Select } from "../../../components/ui/Field";
import Pagination from "../../../components/ui/Pagination";
import Table from "../../../components/ui/Table";
import styles from "./EnglishScoreImportsPage.module.css";

const ROW_TONES = {
  ready: "blue", replacement: "amber", applied: "green",
  unchanged: "neutral", duplicate: "neutral", replacement_skipped: "amber",
};

function useImportPageData(fetchData, page, refreshKey) {
  const [result, setResult] = useState({ data: [], totalPages: 0, loading: true });
  useEffect(() => {
    const request = new AbortController();
    setResult({ data: [], totalPages: 0, loading: true });
    fetchData(page, request.signal)
      .then(({ data, meta }) => {
        if (!request.signal.aborted) setResult({ data, totalPages: meta.total_pages, pageSize: meta.per_page });
      })
      .catch(() => {
        if (!request.signal.aborted) setResult({ data: [], totalPages: 0, error: true });
      });
    return () => request.abort();
  }, [fetchData, page, refreshKey]);

  return result;
}

export function BatchSummary({ summary, confirmed = false, replaceExisting = false }) {
  const { t } = useTranslation("englishScores");
  const { counts, total_rows: total, exception_rows: exceptions } = summary;
  // Confirmation reclassifies the valid preview rows, including skipped and stale scores.
  const valid = ["ready", "replacement", "unchanged", "applied", "replacement_skipped", "stale"]
    .reduce((sum, status) => sum + (counts[status] ?? 0), 0);
  const ready = (counts.ready ?? 0) + (replaceExisting ? counts.replacement ?? 0 : 0);
  const count = confirmed ? counts.applied ?? 0 : ready;
  let tone = "neutral";
  if (exceptions > (counts.replacement_skipped ?? 0) && !count) tone = "red";
  else if (exceptions || (!confirmed && !replaceExisting && counts.replacement)) tone = "amber";
  else if (confirmed && count === total && count > 0) tone = "green";
  else if (count) tone = "blue";

  return (
    <>
      <div className={styles.metrics}>
        <div>
          <strong>{t("matched", { matched: summary.matched_rows, total: summary.total_rows })}</strong>
        </div>
        <div>
          <strong>{t("validMatches", { valid, total })}</strong>
          <Badge tone={tone}>{t(confirmed ? "appliedCount" : "readyCount", { count, total })}</Badge>
        </div>
        <div><strong>{t("withoutScores", { remaining: summary.applicants_without_scores, total: summary.applicant_count })}</strong></div>
        <div><strong>{t("exceptionsCount", { count: summary.exception_rows })}</strong></div>
      </div>
      <div className={styles.chips}>
        {Object.entries(counts).filter(([status]) => status !== "applied").map(([status, count]) => (
          <Badge key={status} tone={ROW_TONES[status] ?? "red"}>
            {t(`rowStatus.${status}`)} · {count}
          </Badge>
        ))}
      </div>
    </>
  );
}

function BatchRows({ batch, programId }) {
  const { t, i18n } = useTranslation("englishScores");
  const [downloading, setDownloading] = useState(false);
  const [downloadFailed, setDownloadFailed] = useState(false);
  const [page, setPage] = useState(1);
  const { params, sort, onSort } = usePageSort(setPage, "row_number");
  const [exceptions, setExceptions] = useState(false);
  const [retry, setRetry] = useState(0);
  const loadRows = useCallback(
    (rowPage, signal) => getEnglishScoreRows(batch.id, rowPage, exceptions, signal, programId, params),
    [batch.id, exceptions, programId, params],
  );
  const result = useImportPageData(loadRows, page, retry);

  const download = async () => {
    setDownloading(true);
    setDownloadFailed(false);
    try {
      await downloadEnglishScoreExceptions(batch.id, i18n.language, programId);
    } catch {
      setDownloadFailed(true);
      toast.error(t("downloadFailed"));
    } finally {
      setDownloading(false);
    }
  };

  const columns = [
    { key: "row_number", compact: true, header: t("row") },
    { key: "email", header: t("email"), render: (row) => <bdi>{row.email || "—"}</bdi> },
    { key: "previous_score", compact: true, header: t("previousScore"), render: (row) => <bdi>{row.previous_score ?? "—"}</bdi> },
    { key: "score", compact: true, header: t("workbookScore"), render: (row) => <bdi>{row.score ?? (row.score_input || "—")}</bdi> },
    {
      key: "status", compact: true, header: t("result"),
      render: (row) => <Badge tone={ROW_TONES[row.status] ?? "red"}>{t(`rowStatus.${row.reason ?? row.status}`)}</Badge>,
    },
  ];

  return (
    <>
      <div className={styles.heading}>
        <label className={styles.checkbox}>
          <input type="checkbox" checked={exceptions} onChange={(event) => {
            setExceptions(event.target.checked);
            setPage(1);
          }} />
          {t("onlyExceptions")}
        </label>
        {batch.summary.exception_rows > 0 && (
          <Button size="sm" variant="secondary" loading={downloading} onClick={download}>{t("downloadExceptions")}</Button>
        )}
      </div>
      {downloadFailed && <p role="alert" className={styles.error}>{t("downloadFailed")}</p>}
      {result.error ? (
        <div role="alert" className={styles.heading}>
          {t("loadError")}
          <Button size="sm" variant="secondary" onClick={() => setRetry((value) => value + 1)}>{t("retry")}</Button>
        </div>
      ) : (
        <Table page={page} pageSize={result.pageSize ?? 25} sort={sort} onSort={onSort} columns={columns} rows={result.data} rowKey="row_number" emptyText={t(result.loading ? "loading" : "noRows")} />
      )}
      <Pagination currentPage={page} totalPages={result.totalPages} onPageChange={setPage} />
    </>
  );
}

function ImportHistory({ onSelect, refreshKey, programId }) {
  const { t, i18n } = useTranslation("englishScores");
  const [page, setPage] = useState(1);
  const [retry, setRetry] = useState(0);
  const { params, sort, onSort } = usePageSort(setPage, "confirmed_at");
  const loadHistory = useCallback((page, signal) => getEnglishScoreHistory(page, signal, programId, params), [programId, params]);
  const history = useImportPageData(loadHistory, page, refreshKey + retry);
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeStyle: "short" });
  const columns = [
    { key: "program_name", header: t("program") },
    { key: "file_name", header: t("workbook"), render: (batch) => <bdi>{batch.file_name}</bdi> },
    { key: "uploader_name", header: t("uploader") },
    { key: "confirmed_at", compact: true, header: t("confirmed"), render: (batch) => date.format(new Date(batch.confirmed_at)) },
    { key: "applied", compact: true, header: t("applied"), render: (batch) => batch.summary.counts.applied ?? 0 },
    {
      key: "actions", align: "center", compact: true, header: t("result"),
      render: (batch) => <TableActionButton icon={FileText} label={t("viewReport")} onClick={() => onSelect(batch)} />,
    },
  ];
  return (
    <Card className={`${styles.section} ${styles.history}`}>
      <h2>{t("history")}</h2>
      {history.error ? (
        <div role="alert" className={styles.heading}>
          {t("loadError")}
          <Button size="sm" variant="secondary" onClick={() => setRetry((value) => value + 1)}>{t("retry")}</Button>
        </div>
      ) : (
        <Table page={page} pageSize={history.pageSize} sort={sort} onSort={onSort} columns={columns} rows={history.data} emptyText={t(history.loading ? "loading" : "noHistory")} />
      )}
      <Pagination currentPage={page} totalPages={history.totalPages} onPageChange={setPage} />
    </Card>
  );
}

function ImportReport({ batch, programId }) {
  return (
    <>
      <p className={styles.description}><bdi>{batch.file_name}</bdi> · {batch.uploader_name}</p>
      <BatchSummary summary={batch.summary} confirmed />
      <BatchRows key={batch.id} batch={batch} programId={programId} />
    </>
  );
}

function ImportWorkflow({ onClose, onConfirmed }) {
  const { t, i18n } = useTranslation("englishScores");
  const [programs, setPrograms] = useState([]);
  const [programId, setProgramId] = useState("");
  const [file, setFile] = useState(null);
  const [preview, setPreview] = useState(null);
  const [report, setReport] = useState(null);
  const [replaceExisting, setReplaceExisting] = useState(false);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [programError, setProgramError] = useState(false);
  const [programRetry, setProgramRetry] = useState(0);

  useEffect(() => {
    const request = new AbortController();
    getProgramsApi(request.signal).then(({ programs: options }) => {
      if (!request.signal.aborted) {
        setPrograms(options.filter((program) => program.has_applicants && isRecruitingProgram(program)));
        setProgramError(false);
      }
    }).catch(() => {
      if (!request.signal.aborted) setProgramError(true);
    });
    return () => request.abort();
  }, [programRetry]);

  const run = async (step, action) => {
    setBusy(step);
    setError("");
    try {
      await action();
    } catch (failure) {
      const response = failure.response?.data;
      setError(
        response?.errors?.file?.[0]
        || response?.errors?.training_program_id?.[0]
        || t(failure.response?.status === 413 ? "fileTooLarge" : "requestError"),
      );
    } finally {
      setBusy("");
    }
  };

  const createPreview = (event) => {
    event.preventDefault();
    setPreview(null);
    setReplaceExisting(false);
    run("preview", async () => {
      setPreview(await previewEnglishScores(programId, file, i18n.language));
    });
  };

  const confirm = () => run("confirm", async () => {
    const confirmed = await confirmEnglishScores(preview.id, replaceExisting, i18n.language);
    setPreview(null);
    setReport(confirmed);
    setProgramId("");
    setFile(null);
    onConfirmed();
    if (confirmed.summary.counts.applied) {
      try {
        localStorage.setItem(ENGLISH_SCORES_CHANGED, String(confirmed.id));
      } catch {
        // The list still loads current scores when visited.
      }
    }
  });

  const selectFile = (selected) => {
    setFile(selected);
    setPreview(null);
    setError("");
  };

  return createPortal(
    <GuardedFormModal title={t("newImport")} onClose={onClose}
      isDirty={Boolean(programId || file || preview || busy)} isSubmitting={Boolean(busy)}
      showCloseButton={!busy} size="large">
      <div className={styles.workflow}>
        <Card className={`${styles.section} ${styles.intake}`}>
          <div className={styles.templateAction}>
            <Button size="sm" variant="secondary" loading={busy === "template"} disabled={!!busy}
              onClick={() => run("template", downloadEnglishScoreTemplate)}>
              {t("downloadTemplate")}
            </Button>
          </div>
          <p className={styles.description}>{t("instructions")}</p>
          {programError && (
            <div role="alert" className={styles.heading}>
              {t("loadError")}
              <Button size="sm" variant="secondary" onClick={() => setProgramRetry((value) => value + 1)}>{t("retry")}</Button>
            </div>
          )}
          <form className={styles.fields} onSubmit={createPreview}>
            <Field label={t("program")}>
              <Select value={programId} required disabled={!!busy} onChange={(event) => {
                setProgramId(event.target.value);
                setPreview(null);
              }}>
                <option value="">{t("selectProgram")}</option>
                {programs.map((program) => <option value={program.id} key={program.id}>{program.name}</option>)}
              </Select>
            </Field>
            <FileUpload label={t("workbook")} accept=".xlsx" maxBytes={5 * 1024 ** 2}
              file={file} disabled={Boolean(busy)} onSelect={selectFile} onRemove={() => selectFile(null)} />
            <Button type="submit" loading={busy === "preview"} disabled={!programId || !file || !!busy}>{t("preview")}</Button>
          </form>
          {error && <p role="alert" className={styles.error}>{error}</p>}
        </Card>

        {preview && (
          <Card className={styles.section}>
            <h2>{t("previewFor", { program: preview.program_name })}</h2>
            <BatchSummary summary={preview.summary} replaceExisting={replaceExisting} />
            <BatchRows key={preview.id} batch={preview} />
            <div className={styles.heading}>
              {preview.summary.counts.replacement > 0 && (
                <label className={styles.checkbox}>
                  <input type="checkbox" checked={replaceExisting} disabled={!!busy} onChange={(event) => setReplaceExisting(event.target.checked)} />
                  {t("replaceExisting")}
                </label>
              )}
              <Button onClick={confirm} loading={busy === "confirm"} disabled={!!busy}>{t("confirm")}</Button>
            </div>
          </Card>
        )}

        {report && (
          <Card className={styles.section}>
            <div className={styles.heading}>
              <h2>{t("reportFor", { program: report.program_name })}</h2>
              <Button size="sm" variant="secondary" onClick={() => setReport(null)}>{t("closeReport")}</Button>
            </div>
            <ImportReport batch={report} />
          </Card>
        )}
      </div>
    </GuardedFormModal>,
    document.body,
  );
}

export function EnglishScoreImportHistory({ programId, refreshKey = 0 }) {
  const { t } = useTranslation("englishScores");
  const [report, setReport] = useState(null);

  return (
    <>
      <ImportHistory onSelect={setReport} refreshKey={refreshKey} programId={programId} />
      {report && createPortal(
        <Modal title={t("reportFor", { program: report.program_name })} onClose={() => setReport(null)}>
          <div className={styles.section}><ImportReport batch={report} programId={programId} /></div>
        </Modal>,
        document.body,
      )}
    </>
  );
}

export default function EnglishScoreImportsPage() {
  const { t } = useTranslation("englishScores");
  const [importOpen, setImportOpen] = useState(false);
  const [historyRevision, setHistoryRevision] = useState(0);

  return (
    <div className={styles.page} data-page-scroll="">
      <EnglishScoreImportHistory refreshKey={historyRevision} />
      <FloatingActionButton icon={Upload} onClick={() => setImportOpen(true)}>{t("importScores")}</FloatingActionButton>
      {importOpen && <ImportWorkflow onClose={() => setImportOpen(false)}
        onConfirmed={() => setHistoryRevision((value) => value + 1)} />}
    </div>
  );
}
