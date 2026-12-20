import Pagination from "../../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../../hooks/useCardPage";
import Button from "../../../../components/ui/Button";
import { useTranslation } from "react-i18next";
import { ClipboardList, CalendarDays } from "lucide-react";
import styles from "./TrainingProgram.module.css";
import Loading from "../../../../components/ui/Loading";
import TrainingProgramTaskCard from "./TrainingProgramTaskCard";
import TrainingProgramHooks from "../../../../hooks/TraineeHooks/trainingProgramHooks";
export default function TrainingProgram() {
  const { t } = useTranslation("common");
  const { t: tw } = useTranslation("taskWorkspace");

  const {
    loadingAction,
    trainingProgram,
    trainingProgramPhases,
    notFoundMessage,
    getTrainingProgramInfo,
    error,
  } = TrainingProgramHooks();

  if (loadingAction) {
    return <div data-page-scroll=""><Loading /></div>;
  }

  if (error)
    return (
      <section className={styles.page} data-page-scroll="">
        <p role="alert">{error}</p>
        <Button variant="secondary" onClick={getTrainingProgramInfo}>{tw("retry")}</Button>
      </section>
    );

  if (notFoundMessage) {
    return (
      <section className={styles.page} data-page-scroll="">
        <header className={styles.programHeader}>
          <div className={styles.programIcon}>
            <ClipboardList size={24} aria-hidden="true" />
          </div>
          <div className={styles.programInfo}>
            <h1>{t("program.noProgram")}</h1>
            <p>{t("program.noProgramYet")}</p>
          </div>
        </header>
      </section>
    );
  }

  return (
    <section className={styles.page} data-page-scroll="">
      <TrainingPlanSection historical={trainingProgram.historical}>
        <header className={styles.programHeader}>
          <div className={styles.programIcon}>
            <ClipboardList size={24} aria-hidden="true" />
          </div>
          <div className={styles.programInfo}>
            <h1 dir="auto">{trainingProgram.title}</h1>
            {trainingProgram.description && <p dir="auto">{trainingProgram.description}</p>}
          </div>
          {trainingProgram.deadline && (
            <div className={styles.deadline}>
              <CalendarDays size={16} aria-hidden="true" />
              <span>{t("program.deadline")}: <bdi>{trainingProgram.deadline}</bdi></span>
            </div>
          )}
        </header>
        <section className={styles.phases}>
          <div className={styles.sectionHeader}>
            <div className={styles.sectionTitle}>
              <h2>{t("program.phasesTitle")}</h2>
              <span className={styles.count}>{trainingProgramPhases.length}</span>
            </div>
            <p>{trainingProgram.historical ? tw("milestoneWorkspace:historicalReadOnly") : tw("programHint")}</p>
          </div>
          {trainingProgramPhases.length === 0 ? (
            <div className={styles.empty}>{t("program.noPhases")}</div>
          ) : (
            trainingProgramPhases.map((phase, index) => {
              const tasks = (phase.tasks || []).filter((task) => task.is_mine);
              const completed = tasks.filter(
                (task) => task.status === "completed",
              ).length;
              return (
                <details
                  open
                  className={styles.phase}
                  key={phase._id || phase.id || index}
                >
                  <summary className={styles.phaseHeader}>
                    <div className={styles.phaseInfo}>
                      <span className={styles.phaseNumber}>{index + 1}</span>
                      <div>
                        <h3 dir="auto">{phase.name}</h3>
                        {phase.description && <p dir="auto">{phase.description}</p>}
                      </div>
                    </div>
                    <span className={styles.phaseProgress}>
                      {tw("phaseProgress", { completed, total: tasks.length })}
                      <progress
                        aria-label={tw("progress")}
                        value={completed}
                        max={tasks.length || 1}
                      />
                    </span>
                  </summary>
                  <PhaseTasks tasks={tasks} label={phase.name} />
                </details>
              );
            })
          )}
        </section>
      </TrainingPlanSection>
    </section>
  );
}

function TrainingPlanSection({ historical, children }) {
  const { t } = useTranslation("milestoneWorkspace");
  if (!historical) return children;
  return (
    <details className={styles.phase}>
      <summary>{t("historicalPrograms")}</summary>
      <div className={styles.historicalPlan}>{children}</div>
    </details>
  );
}

function PhaseTasks({ tasks, label }) {
  const { t } = useTranslation("common");
  const cards = useCardPage(tasks, cardPageSizes.tasks);
  return <>
    <div className={styles.tasks}>
      {tasks.length === 0 ? <p className={styles.noTasks}>{t("task.noTasks")}</p> :
        cards.items.map(task => <TrainingProgramTaskCard task={task} key={task.id} available={true} />)}
    </div>
    <Pagination {...cards.pagination} label={label} />
  </>;
}
