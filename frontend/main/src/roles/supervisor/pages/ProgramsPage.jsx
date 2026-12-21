import Pagination from "../../../components/ui/Pagination";
import { cardPage, cardPageSizes } from "../../../hooks/useCardPage";
import { useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowRight, CalendarDays, ChevronDown, Layers3, Plus, SquarePen, Trash2 } from "lucide-react";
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

async function listPrograms(_, config) {
  const { data, can_create } = await getMyProgramApi(config);
  return { data: { list: data, canCreate: can_create } };
}

function ProgramCard({ item, reloadPrograms }) {
  const { t, i18n } = useTranslation("milestoneWorkspace");
  const [dialog, setDialog] = useState(null);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState("");
  const details = useProgramQuery(getProgramApi, item.id);
  const program = details.data;
  const i18nDate = program?.deadline
    ? new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "UTC" })
      .format(new Date(program.deadline.slice(0, 10) + "T00:00:00Z"))
    : null;

  async function deleteProgram() {
    setDeleting(true);
    setDeleteError("");
    try {
      await deleteProgramApi(program.id);
      toast.success(t("programDeleted"));
      setDialog(null);
      reloadPrograms();
      details.reload();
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
          {i18nDate && <span className={styles.meta}><CalendarDays size={16} aria-hidden="true" />{t("deadline", { date: i18nDate })}</span>}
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
        <CreateProgramModal program2={program} onClose={() => setDialog(null)} onSuccess={() => { reloadPrograms(); details.reload(); }} />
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
  const programs = useProgramQuery(listPrograms, "owned");
  const list = programs.data?.list ?? [];
  const current = list.filter(item => !item.historical);
  const historical = list.filter(item => item.historical);
  const requested = params.get("program") || programId;
  const selected = list.find(item => String(item.id) === requested) ?? current[0];
  const selectedHistorical = Boolean(selected?.historical);
  const visibleCurrent = programId ? current.filter(item => item.id === selected?.id) : current;

  const size = cardPageSizes.supervisorPrograms;
  const selectedPage = Math.floor(visibleCurrent.indexOf(selected) / size) + 1;
  const cards = cardPage(visibleCurrent, size, selectedPage, page => {
    const next = new URLSearchParams(params);
    next.set("program", visibleCurrent[(page - 1) * size].id);
    setParams(next);
  });

  useEffect(() => {
    if (!programId && requested && selected && !selectedHistorical) {
      document.getElementById(`program-card-${selected.id}`)?.scrollIntoView?.({ block: "nearest" });
    }
  }, [programId, requested, selected, selectedHistorical]);

  const AddProgram = programId ? Button : FloatingActionButton;

  return (
    <div className={`${styles.page} ${layout.stack} ${layout.sections}`} data-page-scroll="">
      {programId && <div className={styles.breadcrumbs}>
        <BackLink to={`/supervisor/programs?program=${selected?.id ?? programId}`}>{t("programs")}</BackLink>
      </div>}
      {programs.data?.canCreate && <AddProgram icon={Plus} onClick={() => setCreating(true)}>{t("hr:program.add")}</AddProgram>}

      {programs.error ? (
        <div className={styles.empty} role="alert">
          <p>{t("loadError")}</p>
          <Button onClick={programs.reload}>{t("taskWorkspace:retry")}</Button>
        </div>
      ) : programs.loading ? <Loading /> : (
        <>
          {!current.length ? (
            <div className={styles.empty}><Layers3 aria-hidden="true" /><p>{t(programs.data?.canCreate ? "noPrograms" : "noCurrentPrograms")}</p></div>
          ) : current.length > 1 || selectedHistorical ? (
            <Field label={t("chooseProgram")}>
              <Select value={selectedHistorical ? "" : selected?.id} onChange={event => setParams({ program: event.target.value })}>
                {selectedHistorical && <option value="" disabled>{t("chooseCurrentProgram")}</option>}
                {current.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
              </Select>
            </Field>
          ) : null}
          {cards.items.map(item => <div key={item.id} id={`program-card-${item.id}`}>
            <ProgramCard item={item} reloadPrograms={programs.reload} />
          </div>)}
          <Pagination {...cards.pagination} />
          {historical.length > 0 && (
            <details className={styles.disclosure} open={selectedHistorical || undefined}>
              <summary>
                <strong>{t("historicalPrograms")}</strong>
                <ChevronDown className={styles.chevron} size={18} aria-hidden="true" />
              </summary>
              <ul className={styles.groupMembers}>
                {historical.map(item => (
                  <li key={item.id}>
                    <Link className={styles.memberLink} to={`?program=${item.id}`}
                      aria-current={item.id === selected?.id ? "page" : undefined}>
                      {item.title}
                      <ArrowRight className={styles.directional} size={16} aria-hidden="true" />
                    </Link>
                  </li>
                ))}
              </ul>
              {selectedHistorical && <div className={styles.page}>
                <ProgramCard key={selected.id} item={selected} reloadPrograms={programs.reload} />
              </div>}
            </details>
          )}
        </>
      )}

      {creating && programs.data?.canCreate && (
        <CreateProgramModal onClose={() => setCreating(false)} onSuccess={(created) => {
          if (created?.id) setParams({ program: created.id });
          programs.reload();
        }} />
      )}
    </div>
  );
}
