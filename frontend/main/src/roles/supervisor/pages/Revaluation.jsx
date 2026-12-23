import TableActionButton from "../../../components/ui/TableActionButton";
import { ClipboardList, Eye } from "lucide-react";
import { useEffect, useId, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import PaginatedTable from "../../../components/ui/PaginatedTable";
import styles from "./Pages.module.css";

import Button from "../../../components/ui/Button";
import { Field, Textarea } from "../../../components/ui/Field";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import EvaluationHistory from "../../../features/evaluation/EvaluationHistory";
import EvaluationResult from "../../../features/evaluation/EvaluationResult";
import resultStyles from "../../../features/evaluation/Evaluation.module.css";
import { rejectReevaluationApi } from "../../../Api/SupervisorApi/supervisorApi";
import { useNavigate, useSearchParams } from "react-router-dom";
function reviewable(request) {
  return request?.status === "pending" && !request.historical;
}

export default function Revaluation({ requests, refresh }) {
  const { t, i18n } = useTranslation("hr");
  const formId = useId();

  const navigate = useNavigate();
  const [query, setQuery] = useSearchParams();
  const requestId = query.get("request");
  const [selected, setSelected] = useState(null);
  const [rejecting, setRejecting] = useState(false);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const pending = reviewable(selected) && selected.actionable === true;

  function review(request) {
    setSelected(request);
    setRejecting(false);
    setReason("");
    setError("");
  }

  useEffect(() => {
    if (!requestId) return;
    const request = requests.find(({ id }) => String(id) === requestId);
    if (request) review(request);
    const next = new URLSearchParams(query);
    next.delete("request");
    setQuery(next, { replace: true });
  }, [requestId, requests, query, setQuery]);

  function closeModal() {
    setSelected(null);
    setRejecting(false);
    setReason("");
    setError("");
  }

  async function reject(event, forceClose) {
    event.preventDefault();
    if (busy || !pending || !reason.trim()) return;
    setBusy(true);
    setError("");
    try {
      await rejectReevaluationApi(selected.id, reason.trim(), i18n.resolvedLanguage);
      toast.success(t("evaluation:rejectedRequest"));
      forceClose();
      await refresh();
    } catch (failure) {
      const message = failure.response?.data?.message || t("evaluation:rejectError");
      setError(message);
      toast.error(message);
    } finally {
      setBusy(false);
    }
  }

  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "short", timeStyle: "short", timeZone: "Asia/Damascus" });
  const requestDate = (request) => request.created_at
    ? <time dateTime={request.created_at}>{date.format(new Date(request.created_at))}</time>
    : "—";
  const requestStatus = { pending: "pendingRequest", accepted: "acceptedRequest", rejected: "rejectedRequest", expired: "expiredRequest" };
  const actionLabel = (request) => t(reviewable(request) ? "evaluation:reviewRequest" : "common:action.viewDetails");
  const columns = [
    {
      key: "id", sortValue: row => row.trainee.id,
      compact: true,
      header: t("trainees.traineeId"),
      render: (tr) => <span className={styles.id}>#{tr.trainee.id}</span>,
    },
    {
      key: "name", sortValue: row => row.trainee.name,
      header: t("label.name", { ns: "common" }),
      render: (tr) => <strong className={styles.strong}>{tr.trainee.name}</strong>,
    },
    {
      key: "status",
      compact: true,
      header: t("label.status", { ns: "common" }),
      render: (tr) => t(`evaluation:${requestStatus[tr.status]}`),
    },
    {
      key: "reason",
      header: t("label.reason", { ns: "common" }),
      render: (tr) => tr.reason ?? "—",
    },
    {
      key: "created_at",
      compact: true,
      header: t("evaluation:requestDate"),
      render: requestDate,
    },
    {
      key: "score", sortValue: row => row.evaluation?.overall_rating,
      compact: true,
      header: t("evaluation:overall"),
      render: ({ evaluation }) => <bdi>{evaluation?.overall_rating == null ? "—" : `${evaluation.overall_rating} / 5`}</bdi>,
    },
    {
      key: "action",
      align: "center",
      compact: true,
      header: t("label.actions", { ns: "common" }),
      render: (tr) => (
        <TableActionButton icon={reviewable(tr) ? ClipboardList : Eye} label={actionLabel(tr)}
          variant={reviewable(tr) ? "info" : "secondary"} onClick={() => review(tr)} />
      ),
    },
  ];

  return (
    <>
      <PaginatedTable targetId={requestId} columns={columns} rows={requests.filter((request) => !request.historical)} emptyText={t("trainees.empty")} />
      <EvaluationHistory targetId={requestId} columns={columns} rows={requests.filter((request) => request.historical)}
        emptyText={t("trainees.empty")} />
      {selected && (
        <GuardedFormModal
          title={actionLabel(selected)}
          isDirty={Boolean(pending && rejecting && reason !== "")}
          isSubmitting={busy}
          onClose={closeModal}
          onDiscard={closeModal}
          size="large"
          footer={pending ? ({ requestClose }) => rejecting ? (
            <>
              <Button variant="secondary" disabled={busy} onClick={() => {
                setRejecting(false);
                setReason("");
                setError("");
              }}>{t("common:action.cancel")}</Button>
              <Button type="submit" form={formId} variant="danger" loading={busy} disabled={busy || !reason.trim()}>
                {t("evaluation:confirmRejection")}
              </Button>
            </>
          ) : (
            <>
              <Button variant="secondary" onClick={requestClose}>{t("common:action.cancel")}</Button>
              <Button variant="secondary" onClick={() => setRejecting(true)}>{t("evaluation:rejectRequest")}</Button>
              <Button onClick={() => navigate(`/supervisor/evaluations/re-evaluations/${selected.id}/evaluate`)}>
                {t("evaluation:approveReevaluate")}
              </Button>
            </>
          ) : null}
        >
          {({ forceClose }) => (
            <div className={resultStyles.page}>
              <dl className={resultStyles.profile}>
                <div><dt>{t("common:label.name")}</dt><dd>{selected.trainee.name} (#{selected.trainee.id})</dd></div>
                {selected.trainee.email && <div><dt>{t("common:label.email")}</dt><dd><bdi>{selected.trainee.email}</bdi></dd></div>}
                <div><dt>{t("evaluation:requestDate")}</dt><dd>{requestDate(selected)}</dd></div>
                <div><dt>{t("common:label.status")}</dt><dd>{t(`evaluation:${requestStatus[selected.status]}`)}</dd></div>
                <div><dt>{t("common:label.reason")}</dt><dd className={resultStyles.savedNote}>{selected.reason ?? "—"}</dd></div>
                {selected.status === "rejected" && selected.decision_note && (
                  <div><dt>{t("evaluation:rejectionReason")}</dt><dd className={resultStyles.savedNote}>{selected.decision_note}</dd></div>
                )}
              </dl>
              {selected.evaluation
                ? <EvaluationResult evaluation={selected.evaluation} showHiring />
                : <p>{t("evaluation:empty")}</p>}
              {selected.status === "pending" && !pending && selected.unavailable_reason && <p>{selected.unavailable_reason}</p>}
              {pending && rejecting && (
                <form id={formId} className={resultStyles.page} onSubmit={(event) => reject(event, forceClose)}>
                  <Field localizeValidation label={t("evaluation:rejectionReason")}>
                    <Textarea required maxLength={255} rows={3} value={reason} disabled={busy}
                      onChange={(event) => setReason(event.target.value)} />
                  </Field>
                  {error && <p role="alert" className={resultStyles.error}>{error}</p>}
                </form>
              )}
            </div>
          )}
        </GuardedFormModal>
      )}
    </>
  );
}
