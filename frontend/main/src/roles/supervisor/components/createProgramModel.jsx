import usePlanDay, { shiftDay } from "../../../hooks/usePlanDay";
import { useId, useState } from "react";
import { useTranslation } from "react-i18next";
import {
  GraduationCap,
  Layers3,
  Plus,
  Trash2,
  CalendarDays,
  Save,
} from "lucide-react";

import Modal from "../../../components/ui/Modal";
import Button from "../../../components/ui/Button";
import DiscardChangesDialog from "../../../components/ui/DiscardChangesDialog";
import { Field, Input, Textarea } from "../../../components/ui/Field";
import { createProgramApi ,updateProgramApi} from "../../../Api/SupervisorApi/supervisorApi";
import useModalCloseGuard from "../../../hooks/useModalCloseGuard";
import { isFormDirty } from "../../../utils/formEquality";
import styles from "./CreateProgramModal.module.css";
import { toast } from "react-toastify";
import CreateTaskModal from "./CreateTaskModal";

const MAX_STAGED_TASKS = 50;

const createPhase = () => ({
  id: `${Date.now()}-${Math.random()}`,
  name: "",
  description: "",
});
  
export default function CreateProgramModal({
  onClose,
  cycle,
  program2,
  onSuccess,
}) {
  const { t } = useTranslation("hr");
  const formId = useId();
  const today = usePlanDay();
  const lastDay = cycle?.end_date && shiftDay(cycle.end_date, -1);
  const [initialSnapshot] = useState(() => ({
    program: {
      name: program2?.title || "",
      description: program2?.description || "",
      startDate: program2?.start_date || "",
      endDate: program2?.deadline?.slice(0, 10) || "",
    },
    phases: program2?.phases || [createPhase()],
  }));
  const [program, setProgram] = useState(initialSnapshot.program);
  const [phases, setPhases] = useState(initialSnapshot.phases);
  const [taskPhase, setTaskPhase] = useState(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  const dirty = isFormDirty(initialSnapshot, { program, phases });
  const guard = useModalCloseGuard({
    isOpen: true,
    isDirty: dirty,
    isSubmitting: loading,
    onClose,
    onDiscard: () => {
      setProgram(initialSnapshot.program);
      setPhases(initialSnapshot.phases);
    },
  });


  // تحديث بيانات البرنامج
  const handleProgramChange = (e) => {
    const { name, value } = e.target;

    setProgram((prev) => ({
      ...prev,
      [name]: value,
    }));
  };

  // تحديث بيانات مرحلة محددة
  const handlePhaseChange = (id, field, value) => {
    setPhases((prev) =>
      prev.map((phase) =>
        phase.id === id ? { ...phase, [field]: value } : phase,
      ),
    );
  };

  // إضافة مرحلة جديدة
  const addPhase = () => {
    setPhases((prev) => [...prev, createPhase()]);
  };

  // حذف مرحلة
  const removePhase = (id) => {
    setPhases((prev) => {
      if (prev.length <= 1) return prev;

      return prev.filter((phase) => phase.id !== id);
    });
  };

  // إرسال البيانات إلى المكون الأب
  const handleSubmit = async (e, update = program2?true:false, id = program2?.id) => {
    e.preventDefault();
    if (loading) return;
    setError("");
    setLoading(true);
    const payload = {
      ...program,
      cycleId: cycle?.id,
      startDate: program.startDate === program2?.start_date ? undefined : program.startDate,
      endDate: program.endDate === program2?.deadline?.slice(0, 10) ? undefined : program.endDate,
      phases: phases.map(({ id, name, description, tasks }) => ({
        ...(program2 && typeof id === "number" ? { id } : {}),
        ...(!program2 && tasks ? { tasks } : {}),
        name: name.trim(),
        description: (description || "").trim(),
      })),
    };

    try {
      const result = update
        ? await updateProgramApi(id, payload)
        : await createProgramApi(payload);
      toast.success(t(update ? "milestoneWorkspace:programUpdated" : "milestoneWorkspace:programCreated"));
      guard.markSubmitted();
      await onSuccess?.(result.data);
      guard.forceClose();
    } catch (err) {
      const errors = err.response?.data?.errors;
      const blockedRemoval = ["en", "ar"].some(lng =>
        errors?.phases?.includes(t("program.removeWithTasksError", { lng }))
      );
      const message = blockedRemoval ? t("program.removeWithTasksError") :
        Object.values(errors || {}).flat().join(" ") || err.response?.data?.message || err.message || t("program.saveError");
      toast.error(message);
      setError(Array.isArray(message) ? message.join("، ") : message);
    } finally {
      setLoading(false);

    }
  };

  if (taskPhase !== null) {
    return <CreateTaskModal cycleId={cycle?.id} onClose={() => setTaskPhase(null)} onStage={payload => {
      setPhases(previous => previous.map(phase => phase.id === taskPhase && (phase.tasks?.length ?? 0) < MAX_STAGED_TASKS
        ? { ...phase, tasks: [...(phase.tasks || []), payload] }
        : phase));
    }} />;
  }

  return (
    <>
      <Modal size="large" title={t("program.createTitle")} {...guard.modalProps}
        footer={
          <>
            <Button
              type="button"
              variant="secondary"
              onClick={guard.handleCloseRequest}
              disabled={loading}
            >
              {t("action.cancel", { ns: "common" })}
            </Button>

            <Button
              type="submit" form={formId}
              icon={loading ? undefined : Save}
              loading={loading}
            >
              {program2
                ? t("action.update", { ns: "common" })
                : t("action.save", { ns: "common" })}
            </Button>
          </>
        }
      >
      <form id={formId} className={styles.form} onSubmit={handleSubmit} dir="auto">
        {/* بيانات البرنامج الأساسية */}
        <div className={styles.programFields}>
          <div className={styles.fullWidth}>
            <Field localizeValidation label={t("program.name")}>
              <Input
                name="name"
                value={program.name}
                onChange={handleProgramChange}
                placeholder={"SU-G4"}
                maxLength={100}
                required
              />
            </Field>
          </div>

          <div className={styles.dateField}>
            <Field localizeValidation label={t("milestoneWorkspace:startDate")}>
              <Input type="date" name="startDate" value={program.startDate}
                onChange={handleProgramChange}
                min={program2 ? cycle?.start_date : (cycle?.start_date > today ? cycle.start_date : today)}
                max={lastDay} required />
            </Field>
          </div>
          <div className={styles.dateField}>
            <Field localizeValidation label={t("program.endDate")}>
              <Input
                type="date"
                name="endDate"
                value={program.endDate}
                onChange={handleProgramChange}
                min={program2 && program.endDate === program2.deadline ? program.startDate :
                  (program.startDate > today ? program.startDate : shiftDay(today, 1))}
                max={lastDay}
                required
              />
            </Field>
          </div>

          <div className={styles.fullWidth}>
            <Field localizeValidation label={t("program.description")}>
              <Textarea
                name="description"
                value={program.description}
                onChange={handleProgramChange}
                placeholder={""}
                maxLength={1000}
                required
              />
            </Field>
          </div>
        </div>

        {/* المراحل التدريبية */}
        <section className={styles.phasesSection}>
          <div className={styles.phasesHeader}>
            <div className={styles.sectionTitle}>
              <div className={styles.sectionIcon}>
                <Layers3 size={21} />
              </div>

              <div>
                <h4>{t("program.phasesTitle")}</h4>
                <p>{t("program.phasesDescription")}</p>
              </div>
            </div>

            <Button type="button" size="sm" icon={Plus} onClick={addPhase}>
              {t("program.addPhase")}
            </Button>
          </div>

          <div className={styles.phasesList}>
            {phases.map((phase, index) => (
              <div className={styles.phaseCard} key={phase.id}>
                <div className={styles.phaseNumber}>{index + 1}</div>

                <div className={styles.phaseFields}>
                  <Field localizeValidation label={t("program.phaseName")}>
                    <Input
                      name={`phase-${phase.id}-name`}
                      value={phase.name}
                      onChange={(e) =>
                        handlePhaseChange(phase.id, "name", e.target.value)
                      }
                      placeholder={""}
                      maxLength={100}
                      required
                    />
                  </Field>

                  <Field localizeValidation label={t("program.phasesDescription")}>
                    <Textarea
                      name={`phase-${phase.id}-description`}
                      value={phase.description}
                      onChange={(e) =>
                        handlePhaseChange(
                          phase.id,
                          "description",
                          e.target.value,
                        )
                      }
                      maxLength={1000}
                      required
                    />
                  </Field>
                </div>

                {!program2 && <div className={styles.fullWidth}>
                  <Button size="sm" type="button" icon={Plus} variant="secondary"
                    disabled={loading || phase.tasks?.length >= MAX_STAGED_TASKS}
                    onClick={() => setTaskPhase(phase.id)}>
                    {t("task.add", { ns: "common" })}
                  </Button>
                  {phase.tasks?.length >= MAX_STAGED_TASKS && (
                    <p role="status">{t("stagingLimit", { ns: "supervisorTask", limit: MAX_STAGED_TASKS })}</p>
                  )}
                  {!!phase.tasks?.length && <ul>
                    {phase.tasks.map((task, index) => <li key={index}>
                      {task.name}{" "}
                      <Button size="sm" type="button" variant="secondary" onClick={() =>
                        handlePhaseChange(phase.id, "tasks", phase.tasks.filter((_, item) => item !== index))}>
                        {t("removeStaged", { ns: "supervisorTask" })}
                      </Button>
                    </li>)}
                  </ul>}
                </div>}

                <Button size="sm" variant="danger" icon={Trash2}
                  className={styles.deleteButton}
                  onClick={() => removePhase(phase.id)}
                  disabled={phases.length === 1 || loading || Boolean(program2 && phase.tasks?.length)}
                  title={t("program.removePhase")}
                  aria-label={t("program.removePhase")}
                />
              </div>
            ))}
          </div>
        </section>

        {/* رسائل الخطأ */}
        {error && (
          <p className={styles.error} role="alert">
            {error}
          </p>
        )}

      </form>
      </Modal>
      <DiscardChangesDialog {...guard.dialogProps} />
    </>
  );
}
