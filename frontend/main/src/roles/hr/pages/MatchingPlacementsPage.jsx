import { useCallback, useEffect, useRef, useState } from "react";
import { RefreshCw, Workflow } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { generatePlacements, getMatchingPositions, getMatchingRuns } from "../../../Api/HrApi/matchingApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Select } from "../../../components/ui/Field";
import { MatchingLoadError, matchingError } from "../components/matching/MatchingFeedback";
import MatchingReviewQueue from "../components/matching/MatchingReviewQueue";
import MatchingPositions from "../components/matching/MatchingPositions";
import { MatchingLocks, MatchingRunDetails, activeRun } from "../components/matching/MatchingResults";
import useMatchingQuery from "../components/matching/useMatchingQuery";
import styles from "../components/matching/MatchingPlacements.module.css";
import { isHistoricalProgram, isRecruitingProgram } from "../workspace/programPresentation";

const pendingOverview = (overview) => Boolean(overview) && (
  Boolean(overview.active_run_id) || overview.runs?.some(activeRun)
  || (overview.enabled && (overview.readiness.applications.pending > 0 || overview.readiness.positions.pending > 0))
);

function Readiness({ readiness }) {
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
  const loadOverview = useCallback((signal) => getMatchingRuns(program.id, signal), [program.id]);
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

  let generationBlock = "";
  if (readiness) {
    if (active) generationBlock = "run_in_progress";
    else if (readiness.applications.pending > 0) generationBlock = "applications_pending";
    else if (!readiness.applications.completed) generationBlock = "no_completed_applications";
    else if (!readiness.positions.total) generationBlock = "no_positions";
    else if (readiness.positions.ready < readiness.positions.total) generationBlock = "positions_not_ready";
  }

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
    <>
      {overview.error && <MatchingLoadError retry={overview.refresh} />}
      {overview.loading && <p role="status" className={styles.muted}>{t("loading")}</p>}
      {overview.data && !enabled && <p role="status" className={styles.banner}>{t("errors.matching_disabled")}</p>}
      {archived && <p className={styles.banner}>{t("archivedNotice")}</p>}
      {readiness && <Readiness readiness={readiness} />}
      <div className={styles.controls}>
        <Field label={t("sectionNavigation")}>
          <Select value={section} onChange={(event) => onSelectSection(event.target.value)}>
            <option value="runs">{t("runs")}</option>
            {(reviews || section === "reviews") && <option value="reviews">{t("queue.heading")}</option>}
            <option value="positions">{t("positions.heading")}</option>
          </Select>
        </Field>
        <Button className={styles.refresh} variant="secondary" size="sm" icon={RefreshCw} onClick={refresh}>{t("refresh")}</Button>
      </div>
      {section === "reviews" ? (
        reviews ? <MatchingReviewQueue program={program} positions={positions} revision={revision} onLocks={() => onSelectSection("runs")} />
          : !overview.loading && !overview.error && <p role="alert" className={styles.banner}>{t("queue.disabled")}</p>
      ) : section === "positions" ? (
        <MatchingPositions program={program.id} query={positions} enabled={enabled} readOnly={archived} onChange={refresh} />
      ) : (
        <>
          <Card className={styles.section}>
            <div className={styles.sectionHeader}>
              <h2>{t("runs")}</h2>
              <Button icon={Workflow} loading={generating} disabled={!enabled || !readiness || Boolean(generationBlock) || !canRecruit || overview.error} onClick={generate}>
                {t("generate")}
              </Button>
            </div>
            {error && <p role="alert" className={styles.error}>{error}</p>}
            {enabled && !archived && generationBlock && <p className={styles.muted}>{t(`errors.${generationBlock}`)}</p>}
            {!run && !overview.loading && !overview.error && <p className={styles.muted}>{t("noRuns")}</p>}
            {Boolean(runs.length || run) && <RunPicker runs={runs} run={run} onSelect={onSelectRun} />}
            {run && (
              <MatchingRunDetails
                key={run} program={program.id} id={run} locks={locks} positions={positions.data ?? []}
                canLock={enabled && canRecruit && !active} onLockChange={overview.refresh}
              />
            )}
          </Card>
          {overview.data && <MatchingLocks program={program.id} locks={locks} canEdit={enabled && canRecruit && !active} onChange={overview.refresh} />}
        </>
      )}
    </>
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
