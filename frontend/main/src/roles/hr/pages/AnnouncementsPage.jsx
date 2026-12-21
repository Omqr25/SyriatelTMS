import Pagination from "../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../hooks/useCardPage";
import { useSearchParams } from "react-router-dom";
import { Megaphone, Pencil, Trash2 } from "lucide-react";
import { useEffect, useId, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { AnnouncementCard, AnnouncementDetailsDialog } from "../../../components/listings/ListingCard";
import ProgramActions from "../components/ProgramActions";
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
import {
  deleteAnnouncementApi, getAllAnnouncementsApi, sendAnnouncementsApi, updateAnnouncementApi,
} from "../../../Api/HrApi/hrApi";
import styles from "./AnnouncementsPage.module.css";

const announcementDate = new Intl.DateTimeFormat("en-GB", {
  day: "2-digit", month: "2-digit", year: "numeric", timeZone: "Asia/Damascus",
});

function AnnouncementFormModal({
  editing,
  program,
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
  }), [editing]);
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
    if (!editing && !program) return;
    const saved = await onSave(editing ? body : { ...body, training_program_id: program.id });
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
          {!editing && program && <p>{t("workspace.program")} · <bdi>{program.name}</bdi></p>}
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
  const { announcements, sendingContext, loading, loadingCreate, sendAnnouncement, mutateAnnouncement } = useAnnouncements(
    getAllAnnouncementsApi, sendAnnouncementsApi,
  );
  const cards = useCardPage(announcements, cardPageSizes.announcements);
  const [dialog, setDialog] = useState(null);
  const [query, setQuery] = useSearchParams();
  const requested = announcements.find(({ id }) => String(id) === query.get("record"));
  const activeDialog = dialog ?? (requested ? { type: "details", announcement: requested } : null);
  const [departments, setDepartments] = useState([]);
  const [departmentsError, setDepartmentsError] = useState(false);
  const program = sendingContext?.program;
  const noActiveProgram = sendingContext?.blocked_reason === "no_active_program";
  const editing = activeDialog?.announcement;
  const allTrainees = t("common:audience.allTrainees");
  const timeFormat = new Intl.DateTimeFormat(i18n.language, {
    timeStyle: "short", timeZone: "Asia/Damascus",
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
      {noActiveProgram && <Card>
        <p>{t("announcements.noActiveProgram")}</p>
      </Card>}
      <FloatingActionButton
        icon={Megaphone}
        onClick={() => openDialog("create")}
        disabled={!program}
      >
        {t("announcements.send")}
      </FloatingActionButton>
      <div className={styles.list}>
        {announcements.length === 0 && !noActiveProgram && <Card><p>{t("announcements.empty")}</p></Card>}
        {cards.items.map((announcement) => {
          const canManage = !announcement.survey_id && !announcement.read_only
            && program?.id === announcement.training_program_id;
          const details = () => openDialog("details", announcement);
          return (
            <AnnouncementCard key={announcement.id} title={announcement.title} onOpen={details}
              menu={canManage && <ProgramActions inline label={t("common:label.actions")} actions={[
                { icon: Pencil, label: t("announcements.edit"), run: () => openDialog("edit", announcement) },
                { icon: Trash2, label: t("announcements.delete"), run: () => openDialog("delete", announcement), destructive: true },
              ]} />} />
          );
        })}
      </div>
      <Pagination {...cards.pagination} />

      {(dialog?.type === "create" || dialog?.type === "edit") && (
        <AnnouncementFormModal
          key={`${dialog.type}-${editing?.id ?? "new"}`}
          editing={editing}
          program={program}
          departments={departments}
          departmentsError={departmentsError}
          allTrainees={allTrainees}
          loadingCreate={loadingCreate}
          onClose={() => setDialog(null)}
          onSave={saveAnnouncement}
        />
      )}
      {activeDialog?.type === "details" && (
        <AnnouncementDetailsDialog
          announcement={editing}
          formatDateTime={(date) => `${announcementDate.format(date)}, ${timeFormat.format(date)}`}
          audience={editing.survey_id ? t("traineeSurvey:managedAnnouncement") : editing.department_name || allTrainees}
          onClose={closeDialog}
        />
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
