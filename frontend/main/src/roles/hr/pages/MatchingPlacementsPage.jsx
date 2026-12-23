import { useCallback, useEffect, useRef, useState } from "react";
import { RefreshCw, Workflow } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { generatePlacements, getMatchingPositions, getMatchingRuns } from "../../../Api/HrApi/matchingApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import TabBar from "../../../components/ui/TabBar";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Select } from "../../../components/ui/Field";
import { MatchingLoadError, matchingError } from "../components/matching/MatchingFeedback";
import MatchingTerminology, { TerminologyProvider } from "../components/matching/MatchingTerminology";
import MatchingReviewQueue from "../components/matching/MatchingReviewQueue";
import MatchingPositions from "../components/matching/MatchingPositions";
import { MatchingLocks, MatchingRunDetails, activeRun } from "../components/matching/MatchingResults";
import useMatchingQuery from "../components/matching/useMatchingQuery";
import styles from "../components/matching/MatchingPlacements.module.css";
import { isHistoricalProgram, isRecruitingProgram } from "../workspace/programPresentation";

const pendingOverview = (overview) => Boolean(overview) && (
  overview.readiness.assessment?.status === "queued" || Boolean(overview.active_run_id) || overview.runs?.some(activeRun)
  || (overview.enabled && (overview.readiness.applications.pending > 0 || overview.readiness.positions.pending > 0))
);

function currentAssessment(value) {
  return value?.status === "completed" && /^[a-f0-9]{64}$/.test(value.snapshot_version)
    && [value.affected_applicants, value.unresolved, value.open_rules].every((n) => Number.isInteger(n) && n >= 0)
    && value.affected_applicants <= value.unresolved && value.unresolved <= value.open_rules
    && Boolean(value.affected_applicants) === Boolean(value.open_rules);
}

function Readiness({ readiness, showAssessment }) {
  const { t, i18n } = useTranslation("matching");
  const format = new Intl.NumberFormat(i18n.language);
  const applicationStates = [
    ["completed", "green"], ["pending", "blue"], ["needs_ocr", "amber"], ["failed", "red"], ["without_cv", "neutral"],
  ];

  return (
    <Card className={styles.readiness} aria-label={t("readiness.heading")}>
      <div>
        <h2>{t("readiness.cvHeading")}</h2>
        <div className={styles.controls}>
          {applicationStates.map(([key, tone]) => (
            <Badge key={key} tone={tone}>{t(`readiness.cv.${key}`, { value: format.format(readiness.applications[key]) })}</Badge>
          ))}
        </div>
      </div>
      <div>
        <h2>{t("readiness.positionsHeading")}</h2>
        <div className={styles.controls}>
          <Badge tone="green">{t("readiness.positionsReady", { ready: format.format(readiness.positions.ready), total: format.format(readiness.positions.total) })}</Badge>
          {readiness.positions.failed > 0 && <Badge tone="red">{t("readiness.positionsFailed", { value: format.format(readiness.positions.failed) })}</Badge>}
          {readiness.positions.pending > 0 && <Badge tone="blue">{t("readiness.positionsPending", { value: format.format(readiness.positions.pending) })}</Badge>}
        </div>
      </div>
      {showAssessment && readiness.assessment && (
        <div role="status">
          <h2>{t("queue.heading")}</h2>
          {currentAssessment(readiness.assessment) ? (
            <div className={styles.controls}>
              <Badge tone={readiness.assessment.unresolved ? "amber" : "green"}>
                {t("gate.totals", { applicants: format.format(readiness.assessment.affected_applicants),
                  pairs: format.format(readiness.assessment.unresolved), rules: format.format(readiness.assessment.open_rules) })}
              </Badge>
              <small>{t("gate.snapshot")} <bdi>{readiness.assessment.snapshot_version.slice(0, 12)}</bdi></small>
            </div>
          ) : <p>{t([`errors.${readiness.assessment.block}`, "errors.assessment_failed"])}</p>}
        </div>
      )}
    </Card>
  );
}

function RunPicker({ runs, run, onSelect }) {
  const { t, i18n } = useTranslation("matching");
  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeStyle: "short" });
  return (
    <Field label={t("history")}>
      <Select value={run ?? ""} onChange={(event) => onSelect(event.target.value)}>
        {!run && <option value="">{t("chooseRun")}</option>}
        {run && !runs.some((entry) => String(entry.id) === String(run)) && (
          <option value={run}>{t("runNumber", { id: run })}</option>
        )}
        {runs.map((entry) => (
          <option key={entry.id} value={entry.id}>
            {t("runOption", {
              id: entry.id,
              date: entry.created_at ? date.format(new Date(entry.created_at)) : "—",
              status: t([`runStatus.${entry.status}`, "statusUnknown"]),
            })}
          </option>
        ))}
      </Select>
    </Field>
  );
}

function MatchingProgram({ program, section, requestedRun, onSelectRun, onSelectSection }) {
  const { t, i18n } = useTranslation("matching");
  const loadOverview = useCallback((signal) => getMatchingRuns(program.id, signal), [program.id, section]);
  const overview = useMatchingQuery(loadOverview, pendingOverview);
  const enabled = overview.data?.enabled === true;
  const loadPositions = useCallback((signal) => getMatchingPositions(program.id, signal), [program.id]);
  const pendingPositions = useCallback((positions) => enabled && positions?.some((position) => position.embedding_status === "pending"), [enabled]);
  const positions = useMatchingQuery(loadPositions, pendingPositions);
  const archived = isHistoricalProgram(program);
  const canRecruit = isRecruitingProgram(program);
  const reviews = canRecruit && overview.data?.review_queue === true && !overview.error;
  const [revision, setRevision] = useState(0);
  const mounted = useRef(false);
  const [generating, setGenerating] = useState(false);
  const [submittedRun, setSubmittedRun] = useState(null);
  const [error, setError] = useState("");
  const runs = overview.data?.runs ?? [];
  const unlistedRun = submittedRun && !runs.some((entry) => entry.id === submittedRun) ? submittedRun : null;
  const active = overview.data?.active_run_id ?? runs.find(activeRun)?.id ?? unlistedRun;
  const selectedRun = requestedRun ?? active ?? runs[0]?.id;
  const run = selectedRun == null ? null : String(selectedRun);
  const locks = overview.data?.locks ?? [];
  const readiness = overview.data?.readiness;

  useEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);

  const assessment = readiness?.assessment;
  let assessmentBlock = assessment?.block;
  if (!assessmentBlock && (assessment || reviews)) {
    if (!currentAssessment(assessment)) assessmentBlock = "assessment_failed";
    else if (assessment.unresolved) assessmentBlock = "reviews_pending";
  }
  let generationBlock = "";
  if (readiness) {
    if (active) generationBlock = "run_in_progress";
    else if (readiness.applications.pending > 0) generationBlock = "applications_pending";
    else if (!readiness.applications.completed) generationBlock = "no_completed_applications";
    else if (!readiness.positions.total) generationBlock = "no_positions";
    else if (readiness.positions.ready < readiness.positions.total) generationBlock = "positions_not_ready";
    else generationBlock = assessmentBlock || readiness.recommendation_block;
  }

  const participating = (positions.data ?? []).filter((row) => row.enabled !== false);

  function refresh() {
    overview.refresh();
    positions.refresh();
    setRevision((value) => value + 1);
  }

  async function generate() {
    setGenerating(true);
    setError("");
    try {
      const created = await generatePlacements(program.id, i18n.language);
      if (mounted.current) {
        setSubmittedRun(created.id);
        onSelectRun(created.id);
      }
    } catch (failure) {
      if (mounted.current) {
        const message = matchingError(t, failure);
        setError(message);
        toast.error(message);
      }
    } finally {
      if (mounted.current) {
        setGenerating(false);
        overview.refresh();
      }
    }
  }

  return (
    <TerminologyProvider program={reviews && section !== "runs" ? program.id : null} onChange={refresh}>
      {overview.error && <MatchingLoadError retry={overview.refresh} />}
      {overview.loading && <p role="status" className={styles.muted}>{t("loading")}</p>}
      {overview.data && !enabled && <p role="status" className={styles.banner}>{t("errors.matching_disabled")}</p>}
      {archived && <p className={styles.banner}>{t("archivedNotice")}</p>}
      <div className={styles.sectionHeader}>
        <TabBar label={t("sectionNavigation")} prefix="matching" panelId="matching-panel"
          tabs={[{ id: "positions", text: t("catalog.program") }, { id: "runs", text: t("catalog.allocation") }]}
          selected={section === "positions" ? "positions" : "runs"}
          select={(id) => { onSelectSection(id); return true; }} />
        <Button className={styles.refresh} variant="secondary" size="sm" icon={RefreshCw} onClick={refresh}>{t("refresh")}</Button>
      </div>
      <div className={styles.page} role="tabpanel" id="matching-panel"
        aria-labelledby={section === "positions" ? "matching-tab-positions" : "matching-tab-runs"}>
      {canRecruit && participating.some((row) => row.definition && !row.definition.archived_at
        && row.definition.revision > row.definition_revision) && <p className={styles.banner}>{t("ranking.sync")}</p>}
      {canRecruit && section === "positions" && participating.some((row) => row.embedding_status !== "completed")
        && <p className={styles.banner}>{t("errors.positions_not_ready")}</p>}
      {section !== "positions" && readiness && !overview.error && <Readiness readiness={readiness} showAssessment={section !== "reviews"} />}
      {section === "reviews" && <div className={styles.controls}>
        <Button variant="secondary" onClick={() => onSelectSection("runs")}>{t("catalog.return")}</Button>
      </div>}
      {reviews && section === "reviews" && <MatchingTerminology />}
      {section === "reviews" ? (
        reviews ? <MatchingReviewQueue program={program} positions={{ ...positions, data: participating }} revision={revision} onLocks={() => onSelectSection("runs")} />
          : !overview.loading && !overview.error && <p role="alert" className={styles.banner}>{t("queue.disabled")}</p>
      ) : section === "positions" ? (
        <MatchingPositions program={program.id} query={positions} enabled={enabled} canRecruit={canRecruit} readOnly={archived} onChange={refresh} />
      ) : (
        <>
          <Card className={styles.section}>
            <div className={styles.sectionHeader}>
              <h2>{t("runs")}</h2>
              <Button icon={Workflow} loading={generating} disabled={!enabled || !readiness || Boolean(generationBlock) || !canRecruit || overview.error} onClick={generate}>
                {t("generate")}
              </Button>
            </div>
            <p className={styles.muted}>{t("ranking.globalHint")}</p>
            {reviews && <div className={styles.controls}>
              <Button variant="secondary" size="sm" onClick={() => onSelectSection("reviews")}>{t("gate.review")}</Button>
            </div>}
            {error && <p role="alert" className={styles.error}>{error}</p>}
            {enabled && !archived && generationBlock && !overview.error && (
              <div className={styles.controls}>
                {(!assessment || currentAssessment(assessment) || assessmentBlock !== generationBlock)
                  && <p className={styles.muted}>{t([`errors.${generationBlock}`, "errors.assessment_failed"])}</p>}
              </div>
            )}
            {!run && !overview.loading && !overview.error && <p className={styles.muted}>{t("noRuns")}</p>}
            {Boolean(runs.length || run) && <RunPicker runs={runs} run={run} onSelect={onSelectRun} />}
            {run && (
              <MatchingRunDetails
                key={run + "-" + revision} program={program.id} id={run} locks={locks} positions={participating}
                reviewed={Boolean(assessment)}
                canLock={enabled && canRecruit && !active && !overview.error
                  && (!assessmentBlock || ["lock_stale", "invalid_locks"].includes(assessmentBlock))} onLockChange={overview.refresh}
              />
            )}
          </Card>
          {overview.data && <MatchingLocks program={program.id} locks={locks} canEdit={enabled && canRecruit && !active} onChange={overview.refresh} />}
        </>
      )}
      </div>
    </TerminologyProvider>
  );
}

export default function MatchingPlacementsPage() {
  const { t } = useTranslation("matching");
  const [params, setParams] = useSearchParams();
  const query = useMatchingQuery(getProgramsApi);
  const programs = query.data?.programs ?? [];
  const eligible = programs.filter(isRecruitingProgram);
  const setupPrograms = programs.filter((entry) => !isHistoricalProgram(entry));
  const preferredProgram = eligible.find((entry) => entry.has_applicants) ?? eligible[0] ?? setupPrograms[0];
  const context = params.get("training_program_id");
  const requestedProgram = programs.find((entry) => String(entry.id) === (context ?? params.get("program")));
  const program = context ? requestedProgram : requestedProgram ?? preferredProgram;
  const run = requestedProgram && /^[1-9]\d*$/.test(params.get("run") ?? "") ? params.get("run") : null;
  const section = params.get("section") === "reviews" ? "reviews"
    : params.get("section") === "positions" || (!requestedProgram && !eligible.length) ? "positions" : "runs";
  const available = section === "positions" ? setupPrograms : eligible;
  const options = program && !available.includes(program) ? [...available, program] : available;

  function updateParams(changes) {
    setParams((previous) => {
      const next = new URLSearchParams(previous);
      for (const [key, value] of Object.entries(changes)) {
        if (value == null) next.delete(key);
        else next.set(key, value);
      }
      return next;
    });
  }

  return (
    <div className={styles.page}>
      <header className={styles.pageHeader}>
        <p className={styles.muted}>{t("description")}</p>
        {program && options.length > 1 ? (
          <Field label={t("program")}>
            <Select value={program.id} onChange={(event) => {
              updateParams({ program: event.target.value, training_program_id: null, run: null });
            }}>
              {options.map((entry) => (
                <option key={entry.id} value={entry.id}>
                  {isHistoricalProgram(entry) ? t("archivedProgram", { name: entry.name }) : entry.name}
                </option>
              ))}
            </Select>
          </Field>
        ) : program && <bdi>{program.name}</bdi>}
      </header>
      {query.loading && <p role="status" className={styles.muted}>{t("loading")}</p>}
      {query.error && <MatchingLoadError retry={query.refresh} />}
      {!query.loading && !query.error && !program && <Card>{t("noPrograms")}</Card>}
      {program && (
        <MatchingProgram
          key={program.id}
          program={program}
          section={section}
          requestedRun={run}
          onSelectRun={(id) => updateParams({ program: program.id, run: id })}
          onSelectSection={(value) => updateParams({ program: program.id, section: value === "runs" ? null : value })}
        />
      )}
    </div>
  );
}
