import TabBar from "../../../components/ui/TabBar";
import usePlanDay from "../../../hooks/usePlanDay";
import Pagination from "../../../components/ui/Pagination";
import { cardPage, cardPageSizes } from "../../../hooks/useCardPage";
import { useCallback, useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowRight, CalendarDays, Layers3, Plus, SquarePen, Trash2 } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import BackLink from "../../../components/ui/BackLink";
import Card from "../../../components/ui/Card";
import Button from "../../../components/ui/Button";
import { Field, Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import CreateProgramModal from "../components/createProgramModel";
import {
  deleteProgramApi,
  getMyProgramApi,
  getProgramApi,
} from "../../../Api/SupervisorApi/supervisorApi";
import useProgramQuery from "./useProgramQuery";
import styles from "./ProgramsPage.module.css";

async function listPrograms(key, config) {
  const { data, can_create, cycles = [], cycle_id, cycle } = await getMyProgramApi({
    ...config, params: Object.fromEntries(new URLSearchParams(key)),
  });
  return { data: { list: data, canCreate: can_create, cycles, cycle: cycle ?? cycles.find(c => c.id === cycle_id) } };
}

function ProgramCard({ item, cycle, reloadPrograms }) {
  const { t, i18n } = useTranslation("milestoneWorkspace");
  const [dialog, setDialog] = useState(null);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState("");
  const loadPlan = useCallback((id, config) => getProgramApi(id, {
    ...config, params: { training_program_id: cycle?.id },
  }), [cycle?.id]);
  const details = useProgramQuery(loadPlan, item.id);
  const program = details.data;
  const format = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "UTC" });
  const dates = [program?.start_date, program?.deadline].filter(Boolean)
    .map(value => format.format(new Date(value.slice(0, 10) + "T00:00:00Z"))).join(" – ");

  async function deleteProgram() {
    setDeleting(true);
    setDeleteError("");
    try {
      await deleteProgramApi(program.id, cycle?.id);
      toast.success(t("programDeleted"));
      setDialog(null);
      reloadPrograms();

    } catch (error) {
      const response = error.response?.data;
      const message = response?.errors?.program?.length
        ? t("hr:program.removeWithTasksError")
        : response?.message || t("loadError");
      setDeleteError(message);
      toast.error(message);
    } finally {
      setDeleting(false);
    }
  }

  if (details.error) return (
    <div className={styles.empty} role="alert">
      <p>{t("loadError")}</p>
      <Button onClick={details.reload}>{t("taskWorkspace:retry")}</Button>
    </div>
  );

  if (details.loading) return <Loading />;
  if (!program) return null;

  const readOnly = item.historical || program.historical;
  return (
    <Card className={styles.programCard} aria-labelledby={`program-title-${item.id}`}>
      <div className={styles.programHeader}>
        <span className={styles.heroIcon}><Layers3 size={26} aria-hidden="true" /></span>
        <div className={styles.heroBody}>
          <h2 id={`program-title-${item.id}`}><bdi>{program.title}</bdi></h2>
          {program.description && <p dir="auto">{program.description}</p>}
          {dates && <span className={styles.meta}><CalendarDays size={16} aria-hidden="true" />{dates}</span>}
          {readOnly && <p>{t("historicalReadOnly")}</p>}
        </div>
        {!readOnly && (program.can_update || program.can_delete) && (
          <div className={styles.actions}>
            {program.can_update && <Button variant="secondary" size="sm" icon={SquarePen} onClick={() => setDialog("edit")}>{t("editProgram")}</Button>}
            {program.can_delete && <Button variant="soft" size="sm" icon={Trash2} onClick={() => { setDeleteError(""); setDialog("delete"); }}>{t("deleteProgram")}</Button>}
          </div>
        )}
      </div>

      <section aria-labelledby={`milestone-list-${item.id}`}>
        <h3 id={`milestone-list-${item.id}`} className={styles.sectionTitle}>{t("milestones")}</h3>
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
      {!readOnly && dialog === "edit" && program?.can_update && (
        <CreateProgramModal cycle={cycle} program2={program} onClose={() => setDialog(null)} onSuccess={() => { reloadPrograms(); details.reload(); }} />
      )}
      {!readOnly && dialog === "delete" && program?.can_delete && (
        <Modal size="small" title={t("deleteProgram")} onClose={() => { if (!deleting) setDialog(null); }}
          footer={
            <>
              <Button variant="secondary" disabled={deleting} onClick={() => setDialog(null)}>{t("common:action.cancel")}</Button>
              <Button loading={deleting} onClick={deleteProgram}>{t("deleteProgram")}</Button>
            </>
          }
        >
          <p>{t("confirmDeleteProgram", { name: program.title })}</p>
          {deleteError && <p className={styles.error} role="alert">{deleteError}</p>}
        </Modal>
      )}
    </Card>
  );
}

export default function ProgramsPage() {
  const { t } = useTranslation("milestoneWorkspace");
  const { programId } = useParams();
  const [params, setParams] = useSearchParams();
  const [creating, setCreating] = useState(false);
  const today = usePlanDay();
  const cycleId = params.get("training_program_id");
  const requested = params.get("program") || (cycleId || params.has("tab") ? null : programId);
  const scope = cycleId ? `training_program_id=${cycleId}` : requested ? `program=${requested}` : "";
  const programs = useProgramQuery(listPrograms, scope);
  const { list = [], cycles = [], cycle, canCreate } = programs.data ?? {};
  const [lastSelection, setLastSelection] = useState({});
  const isPrevious = plan => plan.deadline ? plan.deadline < today : plan.historical;
  const previous = list.filter(isPrevious).sort((a, b) => (b.deadline ?? "").localeCompare(a.deadline ?? ""));
  const current = list.filter(plan => !isPrevious(plan))
    .sort((a, b) => (a.start_date ?? "9999").localeCompare(b.start_date ?? "9999"));
  const active = current.some(plan => plan.start_date && plan.start_date <= today && today <= plan.deadline);
  const linked = list.find(plan => String(plan.id) === requested);
  const tab = linked ? (isPrevious(linked) ? "previous" : "current") : params.get("tab") === "previous" ? "previous" : "current";
  const items = tab === "current" ? current : previous;
  const selected = linked ?? items[0];

  function select(id, target = tab) {
    const next = new URLSearchParams();
    if (cycle) next.set("training_program_id", cycle.id);
    if (target === "previous") next.set("tab", target);
    if (id) next.set("program", id);
    setParams(next);
  }

  function switchTab(target) {
    if (target !== tab) {
      setLastSelection({ ...lastSelection, [tab]: selected?.id });
      const group = target === "current" ? current : previous;
      select(group.find(plan => plan.id === lastSelection[target])?.id, target);
    }
    return true;
  }

  const size = cardPageSizes.supervisorPrograms;
  const selectedPage = Math.floor(items.indexOf(selected) / size) + 1;
  const cards = cardPage(programId ? (selected ? [selected] : []) : items, size, selectedPage,
    page => select(items[(page - 1) * size].id));

  useEffect(() => {
    if (!programId && requested && selected) {
      document.getElementById(`program-card-${selected.id}`)?.scrollIntoView?.({ block: "nearest" });
    }
  }, [programId, requested, selected]);

  const AddProgram = programId ? Button : FloatingActionButton;

  return (
    <div className={`${styles.page} ${layout.stack} ${layout.sections}`} data-page-scroll="">
      {programId && <div className={styles.breadcrumbs}>
        <BackLink to={`/supervisor/programs?program=${selected?.id ?? programId}`}>{t("programs")}</BackLink>
      </div>}
      {canCreate && <AddProgram icon={Plus} onClick={() => setCreating(true)}>{t("hr:program.add")}</AddProgram>}

      {programs.error ? (
        <div className={styles.empty} role="alert">
          <p>{t("loadError")}</p>
          <Button onClick={programs.reload}>{t("taskWorkspace:retry")}</Button>
        </div>
      ) : programs.loading ? <Loading /> : (
        <>
          <TabBar label={t("programs")} prefix="plans" panelId="plans-panel" selected={tab} select={switchTab}
            tabs={[{ id: "current", text: t("currentUpcoming") }, { id: "previous", text: t("previousPlans") }]} />
          {cycles.length > 1 && <Field label={t("cycle")}>
            <Select value={cycle?.id} onChange={event => {
              setLastSelection({});
              setParams({ training_program_id: event.target.value, tab });
            }}>
              {cycle && !cycles.some(item => item.id === cycle.id) &&
                <option value={cycle.id} hidden disabled>{cycle.name}</option>}
              {cycles.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
            </Select>
          </Field>}
          <section id="plans-panel" role="tabpanel" aria-labelledby={`plans-tab-${tab}`} className={layout.stack}>
            {tab === "current" && !active && (
              <div className={styles.empty}><Layers3 aria-hidden="true" /><p>{t("noActivePlan")}</p></div>
            )}
            {tab === "previous" && !items.length && <div className={styles.empty}>{t("noPreviousPlans")}</div>}
            {items.length > 1 && <Field label={t("chooseProgram")}>
              <Select value={selected.id} onChange={event => select(event.target.value)}>
                {items.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
              </Select>
            </Field>}
            {cards.items.map(item => <div key={item.id} id={`program-card-${item.id}`}>
              <ProgramCard item={item} cycle={cycle} reloadPrograms={programs.reload} />
            </div>)}
            <Pagination {...cards.pagination} />
          </section>
        </>
      )}

      {creating && canCreate && (
        <CreateProgramModal cycle={cycle} onClose={() => setCreating(false)} onSuccess={(created) => {
          select(created?.id, "current");
          programs.reload();
        }} />
      )}
    </div>
  );
}
