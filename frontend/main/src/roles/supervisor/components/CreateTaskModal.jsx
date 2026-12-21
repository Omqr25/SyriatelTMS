import { useEffect, useId, useState } from "react";
import { Plus, Trash2 } from "lucide-react";
import { useTranslation } from "react-i18next";

import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import { Field, Input, Select, Textarea } from "../../../components/ui/Field";
import Button from "../../../components/ui/Button";

import styles from "./CreateTaskModal.module.css";
import {
  createTaskApi,
  getTaskCandidatesApi,
  updateTaskApi,
} from "../../../Api/SupervisorApi/supervisorApi";
import { toast } from "react-toastify";

function localDeadline(value) {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  date.setMinutes(date.getMinutes() - date.getTimezoneOffset());
  return date.toISOString().slice(0, 16);
}

const initialForm = {
  name: "",
  description: "",
  deadline: "",
  trainee_id: "",
  trainee_ids: [],
  instructions: "",
  attachments: [""],
  subtasks: [],
  priority: "2",
};

function buildInitialForm(task, recipients) {
  return {
    ...initialForm,
    trainee_ids: recipients?.map(person => person.id) ?? [],
    ...(task
      ? {
          name: task.name ?? "",
          description: task.description ?? "",

          deadline: localDeadline(task.deadline_iso),

          trainee_id: String(task.trainee?.id ?? ""),

          instructions: task.instructions ?? "",
          subtasks: task.subtasks ?? [],

          attachments: task.attachments?.length
            ? task.attachments.map((attachment) =>
                typeof attachment === "string"
                  ? attachment
                  : (attachment.path ?? ""),
              )
            : [""],

          priority: String(task.priority ?? 2),
        }
      : {}),
  };
}

export default function CreateTaskModal({
  onClose,
  phase,
  task = null,
  onUpdated,
  programId,
  cycleId,
  onStage,
  recipients,
}) {
  const isEditMode = Boolean(task);
  const fixedRecipients = !isEditMode && recipients !== undefined;
  const { t } = useTranslation("common");
  const formId = useId();

  const [myTrainees, setMyTrainees] = useState([]);
  const [candidateError, setCandidateError] = useState("");
  const [loadingCandidates, setLoadingCandidates] = useState(!fixedRecipients);
  const [candidateAttempt, setCandidateAttempt] = useState(0);
  const [initialValues] = useState(() => buildInitialForm(task, recipients));
  const [form, setForm] = useState(initialValues);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  const updateField = (name, value) => {
    setForm((prev) => ({
      ...prev,
      [name]: value,
    }));
  };

  // تحديث رابط محدد داخل مصفوفة المرفقات
  const updateAttachment = (index, value) => {
    setForm((prev) => ({
      ...prev,
      attachments: prev.attachments.map((url, i) =>
        i === index ? value : url,
      ),
    }));
  };

  // إضافة حقل رابط جديد
  const addAttachment = () => {
    setForm((prev) => ({
      ...prev,
      attachments: [...prev.attachments, ""],
    }));
  };

  // حذف حقل رابط
  const removeAttachment = (index) => {
    setForm((prev) => ({
      ...prev,
      attachments: prev.attachments.filter((_, i) => i !== index),
    }));
  };

  const handleSubmit = async (e, forceClose, markSubmitted) => {
    e.preventDefault();
    if (loading) return;
    setError("");
    setLoading(true);

    const payload = {
      name: form.name.trim(),
      description: form.description.trim(),
      deadline: form.deadline,
      ...(isEditMode
        ? { trainee_id: form.trainee_id ? Number(form.trainee_id) : null }
        : { trainee_ids: form.trainee_ids }),
      instructions: form.instructions.trim(),
      attachments: form.attachments.map((url) => url.trim()).filter(Boolean),
      priority: Number(form.priority),
      subtasks: form.subtasks.map((item) => ({
        ...item,
        title: item.title.trim(),
      })),
    };

    if (isEditMode) {
      const previous = {
        name: task.name,
        description: task.description || "",
        instructions: task.instructions || "",
        deadline: localDeadline(task.deadline_iso),
        priority: task.priority,
        trainee_id: task.trainee?.id ?? null,
        attachments: (task.attachments || []).map(item => item.path),
        subtasks: task.subtasks || [],
      };
      for (const key of Object.keys(payload)) {
        if (JSON.stringify(payload[key]) === JSON.stringify(previous[key])) delete payload[key];
      }
      if (Object.keys(payload).length === 0) {
        const message = t("noChanges", { ns: "supervisorTask" });
        setError(message);
        toast.error(message);
        setLoading(false);
        return;
      }
    }

    if (payload.deadline) payload.deadline = new Date(payload.deadline).toISOString();

    try {
      let result;
      if (onStage) {
        onStage(payload);
      } else if (isEditMode) {
        await updateTaskApi(task.id, payload);
        toast.success(t("taskWorkspace:saved"));
      } else {
        result = await createTaskApi(phase?.id, payload);
        if (!fixedRecipients) toast.success(t("supervisorTask:created"));
      }

      markSubmitted();
      await onUpdated?.(result);
      forceClose();
    } catch (err) {
      const message = Object.values(err?.response?.data?.errors || {}).flat().join(" ") ||
        err?.response?.data?.message ||
        err?.message ||
        "تعذر إنشاء المهمة، يرجى المحاولة مجدداً.";
      setError(message);
      toast.error(message);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (fixedRecipients || (isEditMode && !task.can_assign)) {
      setLoadingCandidates(false);
      return;
    }
    const controller = new AbortController();
    setLoadingCandidates(true);
    setCandidateError("");
    getTaskCandidatesApi(programId, { signal: controller.signal, params: { training_program_id: cycleId } })
      .then(({ data }) => setMyTrainees(data)).catch(() => {
      if (!controller.signal.aborted) setCandidateError(t("candidateError", { ns: "supervisorTask" }));
    }).finally(() => {
      if (!controller.signal.aborted) setLoadingCandidates(false);
    });
    return () => controller.abort();
  }, [programId, cycleId, candidateAttempt, isEditMode, task?.can_assign, fixedRecipients, t]);

  return (
    <GuardedFormModal
      title={t(isEditMode ? "task.edit" : "task.create", { ns: "common" })}
      initialValues={initialValues}
      currentValues={form}
      isSubmitting={loading}
      onClose={onClose}
      onDiscard={() => setForm(initialValues)}
      footer={({ requestClose }) => (
        <>
          <Button type="button" variant="secondary" onClick={requestClose} disabled={loading}>
            {t("action.cancel", { ns: "common" })}
          </Button>

          <Button type="submit" form={formId} disabled={loading || (!isEditMode && loadingCandidates)} loading={loading}>
            {isEditMode
              ? t("action.update", { ns: "common" })
              : t(form.trainee_ids.length ? "saveAssignment" : "saveDraft", { ns: "supervisorTask" })}
          </Button>
        </>
      )}
    >
      {({ forceClose, markSubmitted }) => (
        <form id={formId} className={styles.form} onSubmit={(e) => handleSubmit(e, forceClose, markSubmitted)}>
        {/* اسم المهمة */}
        <Field localizeValidation label={t("task.name", { ns: "common" })}>
          <Input
            name="name"
            value={form.name}
            onChange={(e) => updateField("name", e.target.value)}
            required
            maxLength={150}
          />
        </Field>

        {/* وصف المهمة */}
        <Field localizeValidation label={t("task.description")}>
          <Textarea
            name="description"
            value={form.description}
            onChange={(e) => updateField("description", e.target.value)}
            maxLength={2000}
          />
        </Field>

        {/* تاريخ الانتهاء */}
        <Field localizeValidation label={t("task.deadline")}>
          <Input
            type="datetime-local"
            name="deadline"
            value={form.deadline}
            onChange={(e) => updateField("deadline", e.target.value)}
            required
          />
        </Field>

        {isEditMode ? (
          <Field localizeValidation label={t("task.trainee")}>
            <Select
              name="trainee_id"
              value={form.trainee_id}
              disabled={!task.can_assign || loadingCandidates || Boolean(candidateError)}
              onChange={e => updateField("trainee_id", e.target.value)}
            >
              {!task.trainee && <option value="">{t("draft", { ns: "supervisorTask" })}</option>}
              {task.trainee && !myTrainees.some(item => item.id === task.trainee.id) &&
                <option value={task.trainee.id}>{task.trainee.name}</option>}
              {myTrainees.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
            </Select>
          </Field>
        ) : fixedRecipients ? (
          <section className={styles.subtasks} aria-label={t("supervisorTask:assignees")}>
            <strong>{recipients.length ? t("supervisorTask:assignees") : t("supervisorTask:draft")}</strong>
            {recipients.length > 0 && (
              <ul className={styles.recipientList}>{recipients.map(person => <li key={person.id}>{person.name}</li>)}</ul>
            )}
          </section>
        ) : (
          <fieldset className={styles.subtasks}>
            <legend>{t("assignees", { ns: "supervisorTask" })}</legend>
            <p>{t("draftHint", { ns: "supervisorTask" })}</p>
            {loadingCandidates && <p role="status">{t("loadingCandidates", { ns: "supervisorTask" })}</p>}
            {!loadingCandidates && !candidateError && myTrainees.length === 0 &&
              <p>{t("noCandidates", { ns: "supervisorTask" })}</p>}
            <div className={styles.assignees}>
              {myTrainees.map(item => (
                <label key={item.id}>
                  <input type="checkbox" checked={form.trainee_ids.includes(item.id)} onChange={event => {
                    updateField("trainee_ids", event.target.checked
                      ? [...form.trainee_ids, item.id]
                      : form.trainee_ids.filter(id => id !== item.id));
                  }} />
                  {item.name}
                </label>
              ))}
            </div>
          </fieldset>
        )}
        {candidateError && <p role="alert">{candidateError}{" "}
          <Button onClick={() => setCandidateAttempt(value => value + 1)} size="sm">{t("retry", { ns: "taskWorkspace" })}</Button>
        </p>}

        {/* المرفقات والروابط */}
        <div className={styles.attachmentsSection}>
          <div className={styles.sectionHeader}>
            <span>{t("task.attachments")}</span>

            <Button size="sm" variant="ghost" icon={Plus}
              aria-label={t("supervisorTask:addAttachmentLink")} onClick={addAttachment} />
          </div>

          {form.attachments.map((url, index) => (
            <div className={styles.attachmentRow} key={index}>
              <Input
                type="url"
                value={url}
                onChange={(e) => updateAttachment(index, e.target.value)}
                placeholder="https://example.com/resource"
                aria-label={t("supervisorTask:attachmentLink", { number: index + 1 })}
              />

              {form.attachments.length > 1 && (
                <Button size="sm" variant="danger" icon={Trash2} onClick={() => removeAttachment(index)}
                  aria-label={t("supervisorTask:removeAttachmentLink", { number: index + 1 })} />
              )}
            </div>
          ))}
        </div>

        {/* التعليمات */}
        <Field localizeValidation label={t("task.instructions")}>
          <Textarea
            name="instructions"
            value={form.instructions}
            onChange={(e) => updateField("instructions", e.target.value)}
            maxLength={5000}
          />
        </Field>

        <fieldset className={styles.subtasks}>
          <legend>{t("subtasks", { ns: "taskWorkspace" })}</legend>
          {form.subtasks.map((item, index) => (
            <div className={styles.attachmentRow} key={index}>
              <input
                type="checkbox"
                aria-label={t("subtaskDone", { ns: "taskWorkspace" })}
                checked={item.completed}
                onChange={(e) =>
                  updateField(
                    "subtasks",
                    form.subtasks.map((row, i) =>
                      i === index
                        ? { ...row, completed: e.target.checked }
                        : row,
                    ),
                  )
                }
              />
              <Input
                aria-label={t("subtaskTitle", { ns: "taskWorkspace" })}
                value={item.title}
                required
                maxLength={255}
                onChange={(e) =>
                  updateField(
                    "subtasks",
                    form.subtasks.map((row, i) =>
                      i === index ? { ...row, title: e.target.value } : row,
                    ),
                  )
                }
              />
              <Button
                type="button"
                variant="soft"
                onClick={() =>
                  updateField(
                    "subtasks",
                    form.subtasks.filter((_, i) => i !== index),
                  )
                }
              >
                {t("removeSubtask", { ns: "taskWorkspace" })}
              </Button>
            </div>
          ))}
          <Button
            type="button"
            variant="soft"
            disabled={form.subtasks.length >= 50}
            onClick={() =>
              updateField("subtasks", [
                ...form.subtasks,
                { title: "", completed: false },
              ])
            }
          >
            {t("addSubtask", { ns: "taskWorkspace" })}
          </Button>
        </fieldset>

        {/* الأولوية */}
        <Field localizeValidation label={t("task.priority")}>
          <Select
            name="priority"
            value={form.priority}
            onChange={(e) => updateField("priority", e.target.value)}
            required
          >
            {Number(form.priority) > 3 && <option value={form.priority}>{form.priority}</option>}
            <option value="1">- 1 - </option>
            <option value="2">- 2 - </option>
            <option value="3">- 3 - </option>
          </Select>
        </Field>

        {/* رسالة الخطأ */}
        {error && (
          <p className={styles.error} role="alert">
            {error}
          </p>
        )}

      </form>
      )}
    </GuardedFormModal>
  );
}
