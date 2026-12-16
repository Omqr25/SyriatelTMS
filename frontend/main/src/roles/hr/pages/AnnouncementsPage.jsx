import Pagination from "../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../hooks/useCardPage";
import { useSearchParams } from "react-router-dom";
import { Clock, Eye, Megaphone, Pencil, Trash2 } from "lucide-react";
import { useEffect, useId, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Input, Select, Textarea } from "../../../components/ui/Field";
import form from "../../../components/ui/Form.module.css";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import Modal from "../../../components/ui/Modal";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import Loading from "../../../components/ui/Loading";
import useAnnouncements from "../../../hooks/useAnnouncements";
import { getDepartmentsApi } from "../../../Api/HrApi/departmentsApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import { isHistoricalProgram, programPhase } from "../workspace/programPresentation";
import {
  deleteAnnouncementApi, getAllAnnouncementsApi, sendAnnouncementsApi, updateAnnouncementApi,
} from "../../../Api/HrApi/hrApi";
import styles from "./AnnouncementsPage.module.css";

function AnnouncementFormModal({
  editing,
  programs,
  departments,
  departmentsError,
  allTrainees,
  loadingCreate,
  onClose,
  onSave,
}) {
  const { t } = useTranslation("hr");
  const initialValues = useMemo(() => ({
    title: editing?.title ?? "",
    details: editing?.description ?? "",
    department_id: editing?.department_id != null ? String(editing.department_id) : "",
    programId: !editing && programs.length === 1 ? String(programs[0].id) : "",
  }), [editing, programs]);
  const [values, setValues] = useState(initialValues);
  const [validationError, setValidationError] = useState(false);
  const formId = useId();

  const updateField = (key, value) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  async function handleSubmit(event, forceClose) {
    event.preventDefault();
    const title = values.title.trim();
    const description = values.details.trim();
    if (!title || !description) {
      setValidationError(true);
      return;
    }
    setValidationError(false);
    const body = {
      title,
      description,
      department_id: values.department_id ? Number(values.department_id) : null,
    };
    if (!editing && !values.programId) return;
    const saved = await onSave(editing ? body : { ...body, training_program_id: values.programId });
    if (saved) forceClose();
  }

  return (
    <GuardedFormModal
      title={t(editing ? "announcements.edit" : "announcements.send")}
      initialValues={initialValues}
      currentValues={values}
      isSubmitting={loadingCreate}
      onClose={onClose}
      onDiscard={() => setValues(initialValues)}
      footer={({ requestClose }) => (
        <>
          <Button variant="secondary" onClick={requestClose} disabled={loadingCreate}>{t("common:action.cancel")}</Button>
          <Button type="submit" form={formId} loading={loadingCreate}>
            {t(editing ? "announcements.saveChanges" : "announcements.send")}
          </Button>
        </>
      )}
    >
      {({ forceClose }) => (
        <form id={formId} className={form.form} onSubmit={(event) => handleSubmit(event, forceClose)}>
          {!editing && (
            <Field label={t("workspace.program")} localizeValidation>
              <Select name="training_program_id" value={values.programId} required disabled={loadingCreate}
                onChange={(event) => updateField("programId", event.target.value)}>
                <option value="">{t("workspace.choose")}</option>
                {programs.map((program) => <option key={program.id} value={program.id}>{program.name}</option>)}
              </Select>
            </Field>
          )}
          <Field label={t("announcements.title")} localizeValidation
            error={validationError && !values.title.trim() ? t("common:formValidation.required") : undefined}>
            <Input
              name="title"
              value={values.title}
              onChange={(event) => updateField("title", event.target.value)}
              required
              maxLength={100}
              disabled={loadingCreate}
            />
          </Field>
          <Field label={t("announcements.details")} localizeValidation
            error={validationError && !values.details.trim() ? t("common:formValidation.required") : undefined}>
            <Textarea
              name="details"
              value={values.details}
              onChange={(event) => updateField("details", event.target.value)}
              required
              maxLength={2000}
              disabled={loadingCreate}
            />
          </Field>
          <Field label={t("announcements.target")}>
            <Select
              name="department_id"
              value={values.department_id}
              onChange={(event) => updateField("department_id", event.target.value)}
              disabled={loadingCreate}
            >
              <option value="">{allTrainees}</option>
              {editing?.department_id && !departments.some(({ id }) => id === editing.department_id) && (
                <option value={editing.department_id}>{editing.department_name}</option>
              )}
              {departments.map((department) => (
                <option key={department.id} value={department.id}>{department.name}</option>
              ))}
            </Select>
          </Field>
          {departmentsError && <p role="alert" className={styles.error}>{t("announcements.departmentsError")}</p>}
        </form>
      )}
    </GuardedFormModal>
  );
}

export default function AnnouncementsPage() {
  const { t, i18n } = useTranslation("hr");
  const { announcements, loading, loadingCreate, sendAnnouncement, mutateAnnouncement } = useAnnouncements(
    getAllAnnouncementsApi, sendAnnouncementsApi,
  );
  const cards = useCardPage(announcements, cardPageSizes.announcements);
  const [dialog, setDialog] = useState(null);
  const [query, setQuery] = useSearchParams();
  const requested = announcements.find(({ id }) => String(id) === query.get("record"));
  const activeDialog = dialog ?? (requested ? { type: "details", announcement: requested } : null);
  const [departments, setDepartments] = useState([]);
  const [departmentsError, setDepartmentsError] = useState(false);
  const [programs, setPrograms] = useState([]);
  const [programsLoading, setProgramsLoading] = useState(true);
  const [programsError, setProgramsError] = useState(false);
  const trainingPrograms = useMemo(() => programs.filter((program) =>
    programPhase(program) === "in_progress" && !isHistoricalProgram(program)), [programs]);
  const editing = activeDialog?.announcement;
  const allTrainees = t("common:audience.allTrainees");
  const dateFormat = new Intl.DateTimeFormat(i18n.language, {
    dateStyle: "short", timeStyle: "short", timeZone: "Asia/Damascus",
  });

  useEffect(() => {
    let active = true;
    getDepartmentsApi().then(({ data }) => {
      if (active) setDepartments(data);
    }).catch(() => {
      if (active) setDepartmentsError(true);
    });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    getProgramsApi(controller.signal).then(({ programs }) => {
      if (!controller.signal.aborted) setPrograms(programs);
    }).catch(() => {
      if (!controller.signal.aborted) setProgramsError(true);
    }).finally(() => {
      if (!controller.signal.aborted) setProgramsLoading(false);
    });
    return () => controller.abort();
  }, []);

  function openDialog(type, announcement) {
    setDialog({ type, announcement });
  }

  function closeDialog() {
    if (loadingCreate) return;
    setDialog(null);
    if (query.has("record")) {
      const next = new URLSearchParams(query);
      next.delete("record");
      setQuery(next, { replace: true });
    }
  }

  async function saveAnnouncement(body) {
    if (editing) return mutateAnnouncement(
      () => updateAnnouncementApi(editing.id, body),
      (items, updated) => items.map((item) => item.id === updated.id ? updated : item),
      t("announcements.toast.updated"),
    );
    const sent = await sendAnnouncement(body);
    if (sent) cards.pagination.onPageChange(1);
    return sent;
  }

  async function confirmDelete() {
    const deleted = await mutateAnnouncement(
      () => deleteAnnouncementApi(editing.id),
      (items) => items.filter((item) => item.id !== editing.id),
      t("announcements.toast.deleted"),
    );
    if (deleted) setDialog(null);
  }

  if (loading) return <Loading />;

  return (
    <>
      {programsError && <p role="alert" className={styles.error}>{t("workspace.loadError")}</p>}
      <FloatingActionButton
        icon={Megaphone}
        onClick={() => openDialog("create")}
        disabled={programsLoading || trainingPrograms.length === 0}
      >
        {t("announcements.send")}
      </FloatingActionButton>
      <div className={styles.list}>
        {announcements.length === 0 && !programsLoading && (
          <Card>
            <p>{t(!programsError && trainingPrograms.length === 0 ? "announcements.noActiveProgram" : "announcements.empty")}</p>
          </Card>
        )}
        {cards.items.map((announcement) => (
          <Card key={announcement.id}>
            <div className={styles.top}>
              <h4>{announcement.title}</h4>
              <Badge>{announcement.survey_id ? t("traineeSurvey:managedAnnouncement") : announcement.department_name || allTrainees}</Badge>
            </div>
            <p className={`${styles.details} ${styles.preview}`}>{announcement.description}</p>
            <div className={styles.footer}>
              <div className={styles.dates}>
                <span className={styles.date}>
                  <Clock size={14} aria-hidden="true" /> {t("announcements.published")}
                  <time dateTime={announcement.created_at}>
                    {announcement.created_at ? dateFormat.format(new Date(announcement.created_at)) : announcement.announced_at}
                  </time>
                </span>
                {announcement.updated_at && announcement.updated_at !== announcement.created_at && (
                  <span className={styles.date}>
                    {t("announcements.updated")}
                    <time dateTime={announcement.updated_at}>{dateFormat.format(new Date(announcement.updated_at))}</time>
                  </span>
                )}
              </div>
              <div className={styles.actions}>
                <Button size="sm" variant="secondary" icon={Eye}
                  onClick={() => openDialog("details", announcement)}>{t("workspace.details")}</Button>
                {!announcement.survey_id && !announcement.read_only
                  && trainingPrograms.some(({ id }) => id === announcement.training_program_id) && <>
                  <Button size="sm" variant="secondary" icon={Pencil}
                    onClick={() => openDialog("edit", announcement)}>{t("announcements.edit")}</Button>
                  <Button size="sm" variant="soft" icon={Trash2}
                    onClick={() => openDialog("delete", announcement)}>{t("announcements.delete")}</Button>
                </>}
              </div>
            </div>
          </Card>
        ))}
      </div>
      <Pagination {...cards.pagination} />

      {(dialog?.type === "create" || dialog?.type === "edit") && (
        <AnnouncementFormModal
          key={`${dialog.type}-${editing?.id ?? "new"}`}
          editing={editing}
          programs={trainingPrograms}
          departments={departments}
          departmentsError={departmentsError}
          allTrainees={allTrainees}
          loadingCreate={loadingCreate}
          onClose={() => setDialog(null)}
          onSave={saveAnnouncement}
        />
      )}
      {activeDialog?.type === "details" && (
        <Modal title={editing.title} onClose={closeDialog}>
          <p className={styles.details}>{editing.description}</p>
        </Modal>
      )}
      {dialog?.type === "delete" && (
        <Modal size="small" title={t("announcements.delete")} onClose={closeDialog} footer={
          <>
            <Button variant="secondary" onClick={closeDialog} disabled={loadingCreate}>{t("common:action.cancel")}</Button>
            <Button icon={Trash2} loading={loadingCreate} onClick={confirmDelete}>{t("announcements.confirmDelete")}</Button>
          </>
        }>
          <p>{t("announcements.deleteWarning", { title: editing.title })}</p>
        </Modal>
      )}
    </>
  );
}
