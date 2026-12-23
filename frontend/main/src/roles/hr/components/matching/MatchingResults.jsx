import { usePageSort } from "../../../../components/ui/useTableSort";
import TableActionButton from "../../../../components/ui/TableActionButton";
import { useCallback, useState } from "react";
import { useTranslation } from "react-i18next";
import { Eye, LockKeyholeOpen, LockKeyhole } from "lucide-react";
import { getMatchingRun, removePlacementLock, savePlacementLock } from "../../../../Api/HrApi/matchingApi";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import { Field, Select, Textarea } from "../../../../components/ui/Field";
import GuardedFormModal from "../../../../components/ui/GuardedFormModal";
import Pagination from "../../../../components/ui/Pagination";
import Table from "../../../../components/ui/Table";
import PaginatedTable from "../../../../components/ui/PaginatedTable";
import { MatchingLoadError, MatchingStatus, matchingError } from "./MatchingFeedback";
import { EvidenceValue } from "./MatchingReviewDialog";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export const activeRun = (run) => run?.status === "queued" || run?.status === "running";

const formatScore = (score, language) => score == null ? "—" : new Intl.NumberFormat(language, {
  style: "percent", maximumFractionDigits: 1,
}).format(score);

const formatDate = (date, language) => date
  ? new Intl.DateTimeFormat(language, { dateStyle: "medium", timeStyle: "short" }).format(new Date(date))
  : "—";

function EvidenceList({ heading, entries }) {
  if (!entries?.length) return null;
  return (
    <section>
      <h4>{heading}</h4>
      <ul className={styles.detailList}>{entries.map((text, index) => <li key={index} dir="auto">{text}</li>)}</ul>
    </section>
  );
}

export function ScoreBreakdown({ values }) {
  const { t, i18n } = useTranslation("matching");
  return (
    <dl className={styles.breakdown}>
      {Object.entries(values).map(([key, score]) => (
        <div key={key}>
          <dt>{t(`scores.${key}`)}</dt>
          <dd><bdi>{formatScore(score, i18n.language)}</bdi></dd>
        </div>
      ))}
    </dl>
  );
}

function ResultDetails({ result, run, program, positions, locks, reviewed, canLock, onLockChange, onClose }) {
  const { t, i18n } = useTranslation("matching");
  const best = result.explanation?.individual_best;
  const applicant = result.application_name ?? t("applicationById", { id: result.application_id });
  const positionName = (id, title) => title ?? run.position_titles?.[id] ?? t("positionById", { id });
  const locked = locks.find((lock) => lock.application_id === result.application_id);
  const exception = run.review_snapshot?.locks.find((lock) => lock.application_id === result.application_id && lock.confirmed_at);
  const localize = (items) => result.eligibility
    ? items?.map((code) => t([`positions.${code}`, `unassigned.${code}`, `gate.${code}`, "statusUnknown"])) : items;
  const ready = positions.filter((position) => position.embedding_status === "completed");
  const choices = reviewed ? ready : [result, ...(result.alternatives ?? [])]
    .map((item) => ready.find((position) => position.id === item.position_id)).filter(Boolean);
  const initialSelected = String(choices.find((position) => position.id === locked?.position_id)?.id
    ?? choices.find((position) => position.id === result.position_id)?.id ?? choices[0]?.id ?? "");
  const [selected, setSelected] = useState(initialSelected);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [warning, setWarning] = useState(null);
  const [reason, setReason] = useState("");
  const dirty = Boolean(canLock && choices.length > 0 && (selected !== initialSelected || reason.trim()));

  async function lockPlacement(event, forceClose) {
    event.preventDefault();
    if (!selected || busy || (warning && !reason.trim())) return;
    setBusy(true);
    setError("");
    try {
      const override = warning ? { confirmation: warning.confirmation, override_reason: reason.trim() } : undefined;
      await savePlacementLock(program, result.application_id, Number(selected), i18n.language, override);
      onLockChange();
      forceClose();
    } catch (failure) {
      const problem = failure.response?.data?.data;
      if (problem?.reason === "override_required") {
        setWarning(problem);
        setReason("");
      } else {
        setError(matchingError(t, failure));
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <GuardedFormModal
      title={t("detail.title", { applicant })}
      isDirty={dirty}
      isSubmitting={busy}
      onClose={onClose}
      onDiscard={() => setSelected(initialSelected)}
    >
      {({ forceClose }) => (
        <div className={styles.detail}>
          <div className={styles.sectionHeader}>
            <strong dir="auto">
              {result.position_id == null
                ? t([`unassigned.${result.unassigned_reason}`, "unassigned.generic"])
                : positionName(result.position_id, result.position_title)}
            </strong>
            {result.score != null && <Badge tone="blue">{formatScore(result.score, i18n.language)}</Badge>}
          </div>
          {best && <div className={styles.banner}>
            <strong>{t("ranking.best")} · <bdi>{best.title}</bdi> · <bdi>{formatScore(best.score, i18n.language)}</bdi></strong>
            <p>{t(`ranking.${best.reason}`)}</p>
          </div>}
          {result.score_breakdown && (
            <section>
              <h4>{t("detail.scoreBreakdown")}</h4>
              <ScoreBreakdown values={result.score_breakdown} />
            </section>
          )}
          {result.alternatives?.length > 0 && (
            <section>
              <h4>{t("detail.alternatives")}</h4>
              <ul className={styles.alternatives}>
                {result.alternatives.map((alternative) => (
                  <li key={alternative.position_id}>
                    <details>
                      <summary>
                        <bdi>{positionName(alternative.position_id, alternative.position_title)}</bdi>
                        <bdi>{formatScore(alternative.score, i18n.language)}</bdi>
                      </summary>
                      {alternative.score_breakdown && <ScoreBreakdown values={alternative.score_breakdown} />}
                    </details>
                  </li>
                ))}
              </ul>
            </section>
          )}
          {exception && (
            <div className={styles.banner}>
              <strong>{t("gate.exception", { actor: exception.actor, date: formatDate(exception.confirmed_at, i18n.language) })}</strong>
              <bdi>{exception.reason}</bdi>
              {exception.score < run.scoring_configuration.min_match_threshold && <span>{t("unassigned.below_threshold")}</span>}
            </div>
          )}
          {result.eligibility && (
            <section>
              <h4>{t("detail.eligibilityChecks")}</h4>
              {Object.entries(result.eligibility).map(([id, pair]) => (
                <details key={id} open={String(result.position_id) === id || (result.position_id == null && pair.state === "ineligible")}>
                  <summary><bdi>{positionName(id)}</bdi> · {t(`gate.${pair.state}`)}</summary>
                  {!pair.rules.length && <p className={styles.muted}>{t("gate.noRules")}</p>}
                  <ul className={styles.detailList}>
                    {pair.rules.map((rule) => (
                      <li key={rule.rule + rule.keyword_index}>
                        {t(`positions.${rule.rule}`)} · {rule.resolution ? t(`queue.${rule.resolution}`) : t(`gate.${rule.state}`)}
                        {rule.match_method === "position_exception" && <> · {t("terms.policy")}</>}
                        {rule.concept_id && <> · <bdi>{rule.concept_id}</bdi></>}
                        <div>{t(`queue.sourceLabels.${rule.evidence_source}`)} · <EvidenceValue value={rule.declared} /></div>
                        <div>{t("queue.required")} · <EvidenceValue value={rule.required} /></div>
                      </li>
                    ))}
                  </ul>
                </details>
              ))}
            </section>
          )}
          <EvidenceList heading={t("detail.evidence")} entries={localize(result.explanation?.supporting_evidence)} />
          <EvidenceList heading={t("detail.missingRequirements")} entries={localize(result.explanation?.missing_requirements)} />
          <EvidenceList heading={t("detail.reviewReasons")} entries={localize(result.review_reasons)} />
          {result.explanation?.uncertainty && (
            <section>
              <h4>{t("detail.uncertainty")}</h4>
              <p dir="auto">{result.explanation.uncertainty}</p>
            </section>
          )}
          {!result.eligibility && Object.keys(result.disqualification_summary ?? {}).length > 0 && (
            <details>
              <summary>{t("detail.eligibilityChecks")}</summary>
              {Object.entries(result.disqualification_summary).map(([id, reasons]) => (
                <EvidenceList key={id} heading={<bdi>{positionName(id)}</bdi>} entries={reasons} />
              ))}
            </details>
          )}
          {canLock && choices.length > 0 && (
            <form className={styles.lockForm} onSubmit={(event) => lockPlacement(event, forceClose)}>
              {locked && <p className={styles.muted}>{t("locks.currentTarget", { title: positionName(locked.position_id, locked.position_title) })}</p>}
              <Field label={t("locks.nextPosition")}>
                <Select value={selected} onChange={(event) => {
                  setSelected(event.target.value);
                  setWarning(null);
                  setReason("");
                  setError("");
                }} disabled={busy}>
                  {choices.map((position) => <option key={position.id} value={position.id}>{position.title}</option>)}
                </Select>
              </Field>
              {warning && (
                <>
                  <div role="alert" className={styles.error}>
                    <strong>{t("locks.warning")}</strong>
                    {warning.failed_rules.map((rule, index) => <p key={index}>{t("locks.unmet", { rule: t(`positions.${rule}`) })}</p>)}
                    {warning.score < warning.threshold && (
                      <p>{t("locks.lowScore", {
                        score: new Intl.NumberFormat(i18n.language, {
                          style: "percent", maximumFractionDigits: 2, roundingMode: "floor",
                        }).format(warning.score),
                        threshold: formatScore(warning.threshold, i18n.language),
                      })}</p>
                    )}
                  </div>
                  <Field label={t("locks.reason")} help={t("queue.privacy")}>
                    <Textarea required maxLength={500} value={reason} disabled={busy} onChange={(event) => setReason(event.target.value)} />
                  </Field>
                </>
              )}
              <Button type="submit" icon={LockKeyhole} loading={busy}
                disabled={(!reviewed && String(locked?.position_id) === selected) || Boolean(warning && !reason.trim())}>
                {t(warning ? "locks.confirm" : "locks.save")}
              </Button>
              {error && <p role="alert" className={styles.error}>{error}</p>}
            </form>
          )}
        </div>
      )}
    </GuardedFormModal>
  );
}

function PlacementResults({ run, program, positions, locks, reviewed, canLock, onLockChange, onPage, sort, onSort }) {
  const { t, i18n } = useTranslation("matching");
  const [detail, setDetail] = useState(null);
  const number = new Intl.NumberFormat(i18n.language);

  const columns = [
    { key: "applicant", header: t("applicant"), render: (row) => <bdi>{row.application_name ?? t("applicationById", { id: row.application_id })}</bdi> },
    {
      key: "position", header: t("suggestedPosition"), render: (row) => row.position_id == null
        ? <span className={styles.muted}>{t([`unassigned.${row.unassigned_reason}`, "unassigned.generic"])}</span>
        : <bdi>{row.position_title ?? t("positionById", { id: row.position_id })}</bdi>,
    },
    { key: "score", compact: true, header: t("score"), render: (row) => <bdi>{formatScore(row.score, i18n.language)}</bdi> },
    {
      key: "flags", align: "center", compact: true, header: t("review"), render: (row) => (
        <div className={styles.controls}>
          {row.uncertainty_flag && <Badge tone="amber">{t("needsReview")}</Badge>}
          {row.is_locked && <Badge tone="blue">{t("lockedInRun")}</Badge>}
          {!row.uncertainty_flag && !row.is_locked && "—"}
        </div>
      ),
    },
    {
      key: "detail", align: "center", compact: true, header: t("actions"), render: (row) => (
        <TableActionButton icon={Eye} label={t("detail.openFor", { applicant: row.application_name ?? t("applicationById", { id: row.application_id }) })}
          onClick={() => setDetail(row)} />
      ),
    },
  ];

  return (
    <>
      <div className={styles.metrics}>
        {["applications", "assigned", "unassigned", "needs_review"].map((key) => (
          <div key={key}>
            <strong>{number.format(run.counts?.[key] ?? 0)}</strong>
            <span>{t(`counts.${key}`)}</span>
          </div>
        ))}
      </div>
      <Table page={run.results_pagination?.current_page} pageSize={run.results_pagination?.per_page ?? 50} sort={sort} onSort={onSort}
        columns={columns} rows={run.results ?? []} rowKey="application_id" emptyText={t("noResults")} />
      <Pagination currentPage={run.results_pagination?.current_page ?? 1} totalPages={run.results_pagination?.last_page ?? 1} onPageChange={onPage} />
      {run.unfilled_positions?.length > 0 && (
        <section className={styles.subsection}>
          <h3>{t("unfilledSeats")}</h3>
          <PaginatedTable key={run.id}
            columns={[
              { key: "position_title", sortValue: row => row.position_title ?? row.position_id, header: t("positions.title"), render: (row) => <bdi>{row.position_title ?? t("positionById", { id: row.position_id })}</bdi> },
              ...["min_seats", "max_seats", "assigned_count", "deficit"].map((key) => ({ key, compact: true, header: t(`positions.${key}`), render: (row) => number.format(row[key]) })),
            ]}
            rows={run.unfilled_positions}
            rowKey="position_id" defaultSortKey="position_id"
          />
        </section>
      )}
      {detail && <ResultDetails result={detail} run={run} program={program} positions={positions} locks={locks} reviewed={reviewed} canLock={canLock} onLockChange={onLockChange} onClose={() => setDetail(null)} />}
    </>
  );
}

export function MatchingRunDetails({ program, id, positions, locks, reviewed, canLock, onLockChange }) {
  const { t, i18n } = useTranslation("matching");
  const [page, setPage] = useState(1);
  const { params, sort, onSort } = usePageSort(setPage);
  const loadRun = useCallback((signal) => getMatchingRun(program, id, page, signal, params), [program, id, page, params]);
  const query = useMatchingQuery(loadRun, activeRun);
  const run = query.data;

  return (
    <div className={styles.subsection}>
      {query.error && <MatchingLoadError retry={query.refresh} />}
      {query.loading && <p role="status" className={styles.muted}>{t("loading")}</p>}
      {run && (
        <>
          <div className={styles.sectionHeader}>
            <h3>{t("runNumber", { id: run.id })}</h3>
            <span role="status"><MatchingStatus status={run.status} /></span>
          </div>
          {activeRun(run) && <p className={styles.muted}>{t("runPending")}</p>}
          {run.status === "failed" && <p role="alert" className={styles.error}>{t([`errors.${run.error}`, "errors.run_failed"])}</p>}
          {run.status === "completed" && (
            <>
              {run.stale && <p role="status" className={styles.banner}>{t("ranking.stale")}</p>}
              {run.scoring_configuration?.persisted_scores === false && <p className={styles.banner}>{t("ranking.live")}</p>}
              <dl className={styles.runMeta}>
                <div><dt>{t("finishedAt")}</dt><dd>{formatDate(run.finished_at, i18n.language)}</dd></div>
                <div><dt>{t("solverStatus")}</dt><dd>{t([`solver.${run.solver_status}`, "statusUnknown"])}</dd></div>
                {run.model_version && <div><dt>{t("modelVersion")}</dt><dd><bdi>{run.model_version}</bdi></dd></div>}
                {run.review_snapshot && <div>
                  <dt>{t("gate.snapshot")}</dt>
                  <dd><bdi>{run.review_snapshot.policy_version} · {run.review_snapshot.registry_version} · {run.review_snapshot.snapshot_version.slice(0, 12)}</bdi></dd>
                </div>}
                {run.weights_version && <div><dt>{t("weightsVersion")}</dt><dd><bdi>{run.weights_version}</bdi></dd></div>}
              </dl>
              <PlacementResults run={run} program={program} positions={positions} locks={locks} reviewed={reviewed} canLock={canLock} onLockChange={onLockChange} onPage={setPage} sort={sort} onSort={onSort} />
            </>
          )}
        </>
      )}
    </div>
  );
}

export function MatchingLocks({ program, locks, canEdit, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState("");

  async function remove(application) {
    setBusy(application);
    setError("");
    try {
      await removePlacementLock(program, application, i18n.language);
      onChange();
    } catch (failure) {
      setError(matchingError(t, failure));
    } finally {
      setBusy(null);
    }
  }

  const columns = [
    { key: "application_name", sortValue: row => row.application_name ?? row.application_id, header: t("applicant"), render: (row) => <bdi>{row.application_name ?? t("applicationById", { id: row.application_id })}</bdi> },
    { key: "position_title", sortValue: row => row.position_title ?? row.position_id, header: t("positions.title"), render: (row) => <bdi>{row.position_title ?? t("positionById", { id: row.position_id })}</bdi> },
  ];

  if (locks.some((lock) => lock.override_reason)) columns.push({
    key: "override_reason", header: t("locks.reason"), render: (row) => <bdi>{row.override_reason || "—"}</bdi>,
  });

  if (canEdit) columns.push({
    key: "action", align: "center", compact: true, header: t("actions"), render: (row) => (
      <TableActionButton icon={LockKeyholeOpen} variant="danger" label={t("locks.remove")}
          disabled={busy !== null} loading={busy === row.application_id} onClick={() => remove(row.application_id)} />
    ),
  });

  return (
    <Card className={styles.section}>
      <h2>{t("locks.heading")}</h2>
      <p className={styles.muted}>{t("locks.hint")}</p>
      {error && <p className={styles.error} role="alert">{error}</p>}
      {locks.length > 0 ? <PaginatedTable key={program} columns={columns} rows={locks} rowKey="application_id" /> : <p className={styles.muted}>{t("locks.empty")}</p>}
    </Card>
  );
}
