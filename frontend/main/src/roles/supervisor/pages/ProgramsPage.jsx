import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowRight, CalendarDays, Layers3, Plus, SquarePen } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import Card from "../../../components/ui/Card";
import Button from "../../../components/ui/Button";
import Loading from "../../../components/ui/Loading";
import CreateProgramModal from "../components/createProgramModel";
import { getMyProgramApi, reviewPlanDatesApi } from "../../../Api/SupervisorApi/supervisorApi";
import styles from "./ProgramsPage.module.css";

function ProgramCard({ program, reload, dates }) {
  const { t, i18n } = useTranslation("milestoneWorkspace");
  const [editing, setEditing] = useState(false);
  return (
    <Card className={styles.programCard} aria-labelledby={`program-title-${program.id}`}>
      <div className={styles.programHeader}>
        <span className={styles.heroIcon}><Layers3 size={26} aria-hidden="true" /></span>
        <div className={styles.heroBody}>
          <h2 id={`program-title-${program.id}`}><bdi>{program.title}</bdi></h2>
          {program.description && <p dir="auto">{program.description}</p>}
          {dates}
        </div>
        {program.can_update && (
          <div className={styles.actions}>
            <Button variant="secondary" size="sm" icon={SquarePen} onClick={() => setEditing(true)}>{t("editProgram")}</Button>
          </div>
        )}
      </div>
      <section aria-labelledby={`milestone-list-${program.id}`}>
        <h3 id={`milestone-list-${program.id}`} className={styles.sectionTitle}>{t("milestones")}</h3>
        {program.phases?.length ? (
          <ul className={styles.milestoneGrid}>
            {program.phases.map(phase => {
              const assigned = (phase.tasks ?? []).filter(task => task.trainee);
              const completed = assigned.filter(task => task.status === "completed").length;
              const percent = assigned.length ? Math.floor(completed / assigned.length * 100) : 0;
              const formatted = new Intl.NumberFormat(i18n.language, { style: "percent" }).format(percent / 100);
              return (
                <li key={phase.id}>
                  <Card as={Link} padded={false} className={styles.milestoneCard}
                    to={`/supervisor/programs/${program.id}/milestones/${phase.id}`}>
                    <div className={styles.milestoneHeading}>
                      <span className={styles.tileIcon}><Layers3 size={20} aria-hidden="true" /></span>
                      <h4><bdi>{phase.name}</bdi></h4>
                      <ArrowRight className={styles.directional} size={18} aria-hidden="true" />
                    </div>
                    <div className={styles.milestoneStats}>
                      <p>{t("progressText", { completed, total: assigned.length })}</p>
                      <strong>{formatted}</strong>
                    </div>
                    <progress value={percent} max={100} aria-label={phase.name} />
                  </Card>
                </li>
              );
            })}
          </ul>
        ) : <div className={styles.empty}><p>{t("noMilestones")}</p></div>}
      </section>
      {editing && program.can_update && (
        <CreateProgramModal program2={program} onClose={() => setEditing(false)} onSuccess={reload} />
      )}
    </Card>
  );
}

function CurrentTraining({ workspace, reload, failed }) {
  const { t, i18n } = useTranslation("milestoneWorkspace");
  const [creating, setCreating] = useState(false);
  const [reviewing, setReviewing] = useState(null);
  const { training, reviews, can_create, data: [program] } = workspace;
  const formatter = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "UTC" });
  const date = value => formatter.format(new Date(value + "T00:00:00Z"));

  async function acknowledge(revision) {
    setReviewing(revision);
    try {
      await reviewPlanDatesApi(program.id, revision);
      reload();
    } catch {
      toast.error(t("reviewError"));
    } finally {
      setReviewing(null);
    }
  }

  const dates = (
    <span className={styles.meta}>
      <CalendarDays size={16} aria-hidden="true" />
      <span>
        {t("startDate")} <time dateTime={training.start_date}>{date(training.start_date)}</time>
        {" · "}{t("endDate")} <time dateTime={training.end_date}>{date(training.end_date)}</time>
      </span>
    </span>
  );

  return (
    <>
      {can_create && !failed && (
        <FloatingActionButton icon={Plus} onClick={() => setCreating(true)}>{t("createPlan")}</FloatingActionButton>
      )}
      <div className={styles.heroBody}>
        <h2><bdi>{training.name}</bdi></h2>
        {!program && dates}
      </div>
      {reviews.map(review => (
        <Card key={review.revision} className={styles.heroBody}>
          <h3>{t("datesChanged")}</h3>
          <p>{t("previousDates", { start: date(review.previous_start), end: date(review.previous_end) })}</p>
          <p>{t("newDates", { start: date(review.new_start), end: date(review.new_end) })}</p>
          <p>{t("reviewDeadlines")}</p>
          <Button size="sm" variant="secondary" loading={reviewing === review.revision}
            disabled={reviewing !== null} onClick={() => acknowledge(review.revision)}>{t("reviewed")}</Button>
        </Card>
      ))}
      {program && (
        <div id={`program-card-${program.id}`}>
          <ProgramCard key={program.id} program={program} reload={reload} dates={dates} />
        </div>
      )}
      {creating && can_create && (
        <CreateProgramModal cycleId={training.id} onClose={() => setCreating(false)} onSuccess={reload} />
      )}
    </>
  );
}

export default function ProgramsPage() {
  const { t } = useTranslation("milestoneWorkspace");
  const [workspace, setWorkspace] = useState(null);
  const [failed, setFailed] = useState(false);
  const [version, setVersion] = useState(0);
  const reload = useCallback(() => setVersion(value => value + 1), []);

  useEffect(() => {
    let controller;
    async function refresh() {
      if (document.hidden) return;
      controller?.abort();
      const request = new AbortController();
      controller = request;
      try {
        const result = await getMyProgramApi({ signal: request.signal });
        if (!request.signal.aborted) {
          setWorkspace(result);
          setFailed(false);
        }
      } catch {
        if (!request.signal.aborted) setFailed(true);
      }
    }
    refresh();
    // Align refreshes with the minute boundary, including midnight in Damascus.
    let timer;
    function schedule() {
      timer = setTimeout(() => {
        refresh();
        schedule();
      }, 60000 - Date.now() % 60000);
    }
    schedule();
    document.addEventListener("visibilitychange", refresh);
    window.addEventListener("focus", refresh);
    return () => {
      controller?.abort();
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", refresh);
      window.removeEventListener("focus", refresh);
    };
  }, [version]);

  return (
    <div className={`${styles.page} ${layout.stack} ${layout.sections}`} data-page-scroll="">
      {failed && <div role="alert" className={styles.empty}>
        <p>{t("loadError")}</p>
        <Button onClick={reload}>{t("taskWorkspace:retry")}</Button>
      </div>}
      {!workspace && !failed && <Loading />}
      {workspace?.training && <CurrentTraining key={workspace.training.id} workspace={workspace} reload={reload} failed={failed} />}
      {workspace && !workspace.training && !failed && (
        <div className={styles.empty}><Layers3 aria-hidden="true" /><p>{t("noTraining")}</p></div>
      )}
    </div>
  );
}
