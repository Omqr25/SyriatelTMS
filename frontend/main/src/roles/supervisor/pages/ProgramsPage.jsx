import { useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowRight, CalendarDays, ChevronDown, Layers3, Plus, SquarePen, Trash2 } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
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

export default function ProgramsPage() {
  const { t, i18n } = useTranslation("milestoneWorkspace");
  const { programId } = useParams();
  const [params, setParams] = useSearchParams();
  const [dialog, setDialog] = useState(null);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState("");
  const programs = useProgramQuery(listPrograms, "owned");
  const list = programs.data?.list ?? [];
  const current = list.filter(item => !item.historical);
  const historical = list.filter(item => item.historical);
  const requested = params.get("program") || programId;
  const selected = list.find((item) => String(item.id) === requested) ?? current[0];
  const details = useProgramQuery(getProgramApi, selected?.id ?? null);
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
      programs.reload();
      details.reload();
    } catch (error) {
      const response = error.response?.data;
      setDeleteError(response?.errors?.program?.length
        ? t("hr:program.removeWithTasksError")
        : response?.message || t("loadError"));
    } finally {
      setDeleting(false);
    }
  }

  const AddProgram = programId ? Button : FloatingActionButton;
  const addProgram = programs.data?.canCreate && (
    <AddProgram icon={Plus} onClick={() => setDialog("create")}>{t("hr:program.add")}</AddProgram>
  );

  const programDetails = details.error ? (
    <div className={styles.empty} role="alert">
      <p>{t("loadError")}</p>
      <Button onClick={details.reload}>{t("taskWorkspace:retry")}</Button>
    </div>
  ) : details.loading ? <Loading /> : program && (
    <>
      <section className={styles.hero}>
        <span className={styles.heroIcon}><Layers3 size={26} aria-hidden="true" /></span>
        <div className={styles.heroBody}>
          <h2>{program.title}</h2>
          {program.description && <p>{program.description}</p>}
          {i18nDate && <span className={styles.meta}><CalendarDays size={16} aria-hidden="true" />{t("deadline", { date: i18nDate })}</span>}
          {program.historical && <p>{t("historicalReadOnly")}</p>}
        </div>
        {(program.can_update || program.can_delete) && (
          <div className={styles.actions}>
            {program.can_update && <Button variant="secondary" size="sm" icon={SquarePen} onClick={() => setDialog("edit")}>{t("editProgram")}</Button>}
            {program.can_delete && <Button variant="soft" size="sm" icon={Trash2} onClick={() => { setDeleteError(""); setDialog("delete"); }}>{t("deleteProgram")}</Button>}
          </div>
        )}
      </section>

      <section aria-labelledby="milestone-list-title">
        <h2 id="milestone-list-title" className={styles.sectionTitle}>{t("milestones")}</h2>
        {program.phases?.length ? (
          <ul className={styles.milestoneGrid}>
            {program.phases.map(phase => {
              const assigned = (phase.tasks ?? []).filter(task => task.trainee);
              const completed = assigned.filter(task => task.status === "completed").length;
              return (
                <li key={phase.id}>
                  <Link className={styles.milestoneCard} to={"/supervisor/programs/" + program.id + "/milestones/" + phase.id}>
                    <span className={styles.tileIcon}><Layers3 size={20} aria-hidden="true" /></span>
                    <div>
                      <h3>{phase.name}</h3>
                      <p>{assigned.length ? t("progressText", { completed, total: assigned.length }) : t("noAssignments")}</p>
                    </div>
                    <ArrowRight className={styles.directional} size={18} aria-hidden="true" />
                  </Link>
                </li>
              );
            })}
          </ul>
        ) : <div className={styles.empty}><p>{t("noMilestones")}</p></div>}
      </section>
    </>
  );

  return (
    <div className={`${styles.page} ${layout.stack} ${layout.sections}`} data-page-scroll="">
      {programId ? <header className={styles.pageHeading}>
        <h1>{t("programs")}</h1>
        {addProgram}
      </header> : addProgram}

      {programs.error ? (
        <div className={styles.empty} role="alert">
          <p>{t("loadError")}</p>
          <Button onClick={programs.reload}>{t("taskWorkspace:retry")}</Button>
        </div>
      ) : programs.loading ? <Loading /> : (
        <>
          {!current.length ? (
            <div className={styles.empty}><Layers3 aria-hidden="true" /><p>{t(programs.data?.canCreate ? "noPrograms" : "noCurrentPrograms")}</p></div>
          ) : current.length > 1 || selected?.historical ? (
            <Field label={t("chooseProgram")}>
              <Select value={selected?.historical ? "" : selected?.id} onChange={event => setParams({ program: event.target.value })}>
                {selected?.historical && <option value="" disabled>{t("chooseCurrentProgram")}</option>}
                {current.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
              </Select>
            </Field>
          ) : null}
          {!selected?.historical && programDetails}
          {historical.length > 0 && (
            <details className={styles.disclosure} open={selected?.historical || undefined}>
              <summary>
                <strong>{t("historicalPrograms")}</strong>
                <ChevronDown className={styles.chevron} size={18} aria-hidden="true" />
              </summary>
              <ul className={styles.groupMembers}>
                {historical.map(item => (
                  <li key={item.id}>
                    <Link className={styles.memberLink} to={`?program=${item.id}`} aria-current={item.id === selected?.id ? "page" : undefined}>
                      {item.title}
                      <ArrowRight className={styles.directional} size={16} aria-hidden="true" />
                    </Link>
                  </li>
                ))}
              </ul>
              {selected?.historical && <div className={styles.page}>{programDetails}</div>}
            </details>
          )}
        </>
      )}

      {dialog === "create" && programs.data?.canCreate && (
        <CreateProgramModal onClose={() => setDialog(null)} onSuccess={(created) => {
          if (created?.id) setParams({ program: created.id });
          programs.reload();
        }} />
      )}
      {dialog === "edit" && program?.can_update && (
        <CreateProgramModal program2={program} onClose={() => setDialog(null)} onSuccess={() => { programs.reload(); details.reload(); }} />
      )}
      {dialog === "delete" && program?.can_delete && (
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
    </div>
  );
}
