import { useEffect, useMemo, useRef, useState } from "react";
import { ClipboardPaste, Copy } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { getApplicationForm, getProgramsApi, publishApplicationForm, saveApplicationForm } from "../../../Api/HrApi/registrationApi";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import DiscardChangesDialog from "../../../components/ui/DiscardChangesDialog";
import { Field, Input, Select } from "../../../components/ui/Field";
import Modal from "../../../components/ui/Modal";
import useModalCloseGuard from "../../../hooks/useModalCloseGuard";
import { isFormDirty } from "../../../utils/formEquality";
import { programPhase } from "../workspace/programPresentation";
import styles from "./ApplicationFormEditor.module.css";

const types = ["text", "number", "single_choice", "multiple_choice"];
const isChoice = (type) => type === "single_choice" || type === "multiple_choice";
const COPIED_QUESTIONS_KEY = "syriatel-tms:copied-application-questions";

function normalizeQuestions(questions) {
  return questions.map(({ type, prompt, required, min_value, max_value, options }) => ({
    type,
    prompt,
    required: Boolean(required),
    min_value: min_value ?? "",
    max_value: max_value ?? "",
    options: (options ?? []).map((option) => typeof option === "string" ? option : option.label ?? ""),
  }));
}

function readCopiedQuestions() {
  try {
    const raw = sessionStorage.getItem(COPIED_QUESTIONS_KEY);
    const parsed = raw ? JSON.parse(raw) : [];
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

function formatQuestionBounds(question, t) {
  const parts = [];
  if (question.min_value != null && question.min_value !== "") parts.push(t("applicationForm.rangeMin", { value: question.min_value }));
  if (question.max_value != null && question.max_value !== "") parts.push(t("applicationForm.rangeMax", { value: question.max_value }));
  return parts.join(" · ");
}

function formatQuestionsText(questions, t) {
  return questions.map((question, index) => {
    const lines = [
      `${index + 1}. ${question.prompt} (${t(`applicationForm.types.${question.type}`)}, ${t(question.required ? "applicationForm.required" : "applicationForm.optional")})`,
    ];
    const bounds = question.type === "number" ? formatQuestionBounds(question, t) : "";
    if (bounds) lines.push(`   ${bounds}`);
    if (isChoice(question.type)) {
      for (const option of question.options ?? []) {
        lines.push(`   - ${typeof option === "string" ? option : option.label}`);
      }
    }
    return lines.join("\n");
  }).join("\n\n");
}

function copyQuestions(questions, t, single = false) {
  const normalized = normalizeQuestions(questions);
  try {
    sessionStorage.setItem(COPIED_QUESTIONS_KEY, JSON.stringify(normalized));
  } catch { /* Clipboard copy still works if storage is unavailable. */ }
  navigator.clipboard?.writeText?.(formatQuestionsText(questions, t)).catch(() => {});
  toast.success(t(single ? "applicationForm.copiedOne" : "applicationForm.copiedAll"));
}

function move(items, index, offset) {
  const reordered = [...items];
  [reordered[index], reordered[index + offset]] = [reordered[index + offset], reordered[index]];
  return reordered;
}

function OrderButtons({ index, count, onMove, t }) {
  return (
    <>
      <Button type="button" size="sm" variant="secondary" disabled={index === 0} onClick={() => onMove(-1)}>
        {t("applicationForm.moveUp")}
      </Button>
      <Button type="button" size="sm" variant="secondary" disabled={index === count - 1} onClick={() => onMove(1)}>
        {t("applicationForm.moveDown")}
      </Button>
    </>
  );
}

/** Displays read-only application questions with copy or import actions. */
export function ApplicationQuestionsPreview({ questions, allActionLabel, itemActionLabel, onAction }) {
  const { t } = useTranslation("hr");
  if (!questions.length) return <p>{t("applicationForm.empty")}</p>;

  const trigger = (items, single = false) => {
    if (onAction) onAction(items);
    else copyQuestions(items, t, single);
  };

  return (
    <div className={styles.previewList}>
      <div className={styles.actions}>
        <Button type="button" size="sm" variant="secondary" icon={Copy} onClick={() => trigger(questions, false)}>
          {allActionLabel ?? t("applicationForm.copyAll")}
        </Button>
      </div>
      {questions.map((question, index) => {
        const bounds = question.type === "number" ? formatQuestionBounds(question, t) : "";
        return (
          <article className={styles.question} key={question.key ?? question.id ?? index}>
            <div className={styles.questionHeader}>
              <div className={styles.badges}>
                <strong>{t("applicationForm.question", { number: index + 1 })}</strong>
                <Badge tone={question.required ? "red" : "neutral"}>
                  {t(question.required ? "applicationForm.required" : "applicationForm.optional")}
                </Badge>
                <Badge tone="neutral">{t(`applicationForm.types.${question.type}`)}</Badge>
              </div>
              <Button type="button" size="sm" variant="secondary" icon={Copy} onClick={() => trigger([question], true)}>
                {itemActionLabel ?? t("applicationForm.copyQuestion")}
              </Button>
            </div>
            <p className={styles.prompt} dir="auto">{question.prompt}</p>
            {bounds && <p className={styles.meta} dir="ltr">{bounds}</p>}
            {isChoice(question.type) && (question.options ?? []).length > 0 && (
              <ul className={styles.optionList}>
                {question.options.map((option, optionIndex) => (
                  <li key={option.key ?? option.id ?? optionIndex} dir="auto">
                    {typeof option === "string" ? option : option.label}
                  </li>
                ))}
              </ul>
            )}
          </article>
        );
      })}
    </div>
  );
}

function ProgramQuestionPicker({ currentProgramId, initialPrograms, onCopy, t }) {
  const [programs, setPrograms] = useState(initialPrograms ?? null);
  const [programsError, setProgramsError] = useState(false);
  const [sourceId, setSourceId] = useState("");
  const [sourceQuestions, setSourceQuestions] = useState(null);
  const [loadingSource, setLoadingSource] = useState(false);
  const [sourceError, setSourceError] = useState(false);

  useEffect(() => {
    if (initialPrograms) {
      setPrograms(initialPrograms);
      return undefined;
    }
    const controller = new AbortController();
    getProgramsApi(controller.signal)
      .then(({ programs: rows }) => {
        if (!controller.signal.aborted) setPrograms(rows);
      })
      .catch(() => {
        if (!controller.signal.aborted) setProgramsError(true);
      });
    return () => controller.abort();
  }, [initialPrograms]);

  useEffect(() => {
    if (!sourceId) {
      setSourceQuestions(null);
      setSourceError(false);
      return undefined;
    }
    const controller = new AbortController();
    setLoadingSource(true);
    setSourceError(false);
    getApplicationForm(Number(sourceId), controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setSourceQuestions(data.form?.questions ?? []);
      })
      .catch(() => {
        if (!controller.signal.aborted) setSourceError(true);
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoadingSource(false);
      });
    return () => controller.abort();
  }, [sourceId]);

  const otherPrograms = (programs ?? []).filter((item) => item.id !== currentProgramId);

  return (
    <div className={styles.copyPanel}>
      <Field label={t("applicationForm.sourceProgram")}>
        <Select value={sourceId} disabled={!programs} onChange={(event) => setSourceId(event.target.value)}>
          <option value="">{t("applicationForm.selectSourceProgram")}</option>
          {otherPrograms.map((item) => {
            const phase = item.archived_at && !item.is_draft ? "archived" : programPhase(item);
            return (
              <option key={item.id} value={item.id}>
                {item.name} ({t(`registration.phases.${phase}`)})
              </option>
            );
          })}
        </Select>
      </Field>
      {programsError && <p role="alert">{t("registration.loadFailed")}</p>}
      {loadingSource && <p role="status">{t("applicationForm.loading")}</p>}
      {sourceError && <p role="alert">{t("applicationForm.loadFailed")}</p>}
      {!loadingSource && !sourceError && sourceQuestions && (
        <ApplicationQuestionsPreview
          questions={sourceQuestions}
          allActionLabel={t("applicationForm.copyAllToForm")}
          itemActionLabel={t("applicationForm.addToForm")}
          onAction={onCopy}
        />
      )}
    </div>
  );
}

export default function ApplicationFormEditor({ program, programs, onClose, onPublished }) {
  const { t, i18n } = useTranslation("hr");
  const [info, setInfo] = useState(null);
  const [questions, setQuestions] = useState([]);
  const [baseline, setBaseline] = useState([]);
  const [failure, setFailure] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [confirmedUnopened, setConfirmedUnopened] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [showCopyFrom, setShowCopyFrom] = useState(false);
  const [copiedQuestions] = useState(() => readCopiedQuestions());
  const [reload, setReload] = useState(0);
  const nextKey = useRef(0);
  const submitting = useRef(false);

  function cloneQuestion(question) {
    const type = types.includes(question.type) ? question.type : "text";
    return {
      key: nextKey.current++,
      prompt: question.prompt ?? "",
      type,
      required: Boolean(question.required),
      min_value: type === "number" && question.min_value != null ? String(question.min_value) : "",
      max_value: type === "number" && question.max_value != null ? String(question.max_value) : "",
      options: isChoice(type)
        ? (question.options ?? []).map((option) => ({
            key: nextKey.current++,
            label: typeof option === "string" ? option : option.label ?? "",
          }))
        : [],
    };
  }

  function applyResponse(data) {
    setInfo(data);
    const mapped = (data.form?.questions ?? []).map((question) => ({
      ...question,
      key: nextKey.current++,
      options: question.options.map((option) => ({ ...option, key: nextKey.current++ })),
    }));
    setQuestions(mapped);
    setBaseline(normalizeQuestions(mapped));
  }

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setFailure(null);
    getApplicationForm(program.id, controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) applyResponse(data);
      })
      .catch(() => {
        if (!controller.signal.aborted) setFailure({ load: true });
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
    return () => controller.abort();
  }, [program.id, reload]);

  function update(nextQuestions) {
    setQuestions(nextQuestions);
    setFailure(null);
    setConfirming(false);
  }

  function appendQuestions(sourceList) {
    update([...questions, ...sourceList.map(cloneQuestion)]);
  }

  function updateQuestion(index, change) {
    update(questions.map((question, position) => position === index ? { ...question, ...change } : question));
  }

  const errorMessages = Object.values(failure?.errors ?? {}).flat();
  const canEdit = info?.can_edit;
  const dirty = useMemo(
    () => Boolean(info && canEdit && isFormDirty(baseline, normalizeQuestions(questions))),
    [info, canEdit, baseline, questions],
  );

  const guard = useModalCloseGuard({
    isOpen: true,
    isDirty: dirty,
    isSubmitting: busy,
    onClose,
  });

  async function persist(publish = false) {
    if (submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setFailure(null);

    try {
      const locale = i18n.resolvedLanguage;
      const data = publish
        ? await publishApplicationForm(program.id, { expected_revision: info.revision, confirm_unopened: confirmedUnopened }, locale)
        : await saveApplicationForm(program.id, {
          expected_revision: info.revision,
          questions: questions.map(({ type, prompt, required, min_value, max_value, options }) => ({
            type, prompt, required,
            min_value: type === "number" && min_value !== "" && min_value != null ? String(min_value) : null,
            max_value: type === "number" && max_value !== "" && max_value != null ? String(max_value) : null,
            options: isChoice(type) ? options.map(({ label }) => label) : [],
          })),
        }, locale);
      applyResponse(data);
      setConfirming(false);
      if (publish) {
        guard.markSubmitted();
        onPublished();
      }
    } catch (err) {
      const body = err.response?.data;
      setFailure({ stale: err.response?.status === 409, errors: body?.errors, message: body?.message });
    } finally {
      submitting.current = false;
      setBusy(false);
    }
  }

  return (
    <>
      <Modal title={t("applicationForm.title", { name: program.name })} {...guard.modalProps}>
      {loading && <p role="status">{t("applicationForm.loading")}</p>}
      {failure?.load && (
        <div role="alert">
          {t("applicationForm.loadFailed")} <Button onClick={() => setReload((count) => count + 1)}>{t("registration.retry")}</Button>
        </div>
      )}
      {!loading && !failure?.load && info && !canEdit && (
        <div className={styles.editor}>
          {info.published_at ? <p role="status">{t("applicationForm.published")}</p> : <p>{t("applicationForm.closed")}</p>}
          <ApplicationQuestionsPreview questions={questions} />
        </div>
      )}
      {!loading && !failure?.load && info && canEdit && (
        <form className={styles.editor} onSubmit={(event) => {
          event.preventDefault();
          if (dirty) persist();
        }}>
          <div className={styles.actions}>
            <Button type="button" variant="secondary" icon={Copy} disabled={busy}
              onClick={() => setShowCopyFrom((open) => !open)}>
              {t("applicationForm.copyFromProgram")}
            </Button>
            {copiedQuestions.length > 0 && (
              <Button type="button" variant="secondary" icon={ClipboardPaste} disabled={busy}
                onClick={() => appendQuestions(copiedQuestions)}>
                {t("applicationForm.pasteCopied", { count: copiedQuestions.length })}
              </Button>
            )}
          </div>
          {showCopyFrom && (
            <ProgramQuestionPicker
              currentProgramId={program.id}
              initialPrograms={programs}
              onCopy={(items) => {
                appendQuestions(items);
                if (items.length > 1) setShowCopyFrom(false);
              }}
              t={t}
            />
          )}
          {questions.map((question, index) => (
            <fieldset className={styles.question} key={question.key} disabled={busy}>
              <legend>{t("applicationForm.question", { number: index + 1 })}</legend>
              <Field label={t("applicationForm.prompt")}>
                <Input value={question.prompt} maxLength={255} required onChange={(event) => updateQuestion(index, { prompt: event.target.value })} />
              </Field>
              <Field label={t("applicationForm.type")}>
                <Select value={question.type} onChange={(event) => updateQuestion(index, { type: event.target.value })}>
                  {types.map((type) => <option key={type} value={type}>{t(`applicationForm.types.${type}`)}</option>)}
                </Select>
              </Field>
              <label className={styles.checkbox}>
                <input type="checkbox" checked={question.required} onChange={(event) => updateQuestion(index, { required: event.target.checked })} />
                {t("applicationForm.required")}
              </label>
              {question.type === "number" && (
                <div className={styles.bounds}>
                  {["min_value", "max_value"].map((bound) => (
                    <Field key={bound} label={t(`applicationForm.${bound}`)}>
                      <Input dir="ltr" inputMode="decimal" value={question[bound] ?? ""} onChange={(event) => updateQuestion(index, { [bound]: event.target.value })} />
                    </Field>
                  ))}
                </div>
              )}
              {isChoice(question.type) && (
                <div className={styles.options}>
                  {question.options.map((option, optionIndex) => (
                    <div key={option.key} className={styles.option}>
                      <Field label={t("applicationForm.option", { number: optionIndex + 1 })}>
                        <Input value={option.label} maxLength={255} required onChange={(event) => updateQuestion(index, {
                          options: question.options.map((item) => item.key === option.key ? { ...item, label: event.target.value } : item),
                        })} />
                      </Field>
                      <div className={styles.actions}>
                        <OrderButtons index={optionIndex} count={question.options.length} t={t}
                          onMove={(offset) => updateQuestion(index, { options: move(question.options, optionIndex, offset) })} />
                        <Button type="button" size="sm" variant="secondary" onClick={() => updateQuestion(index, {
                          options: question.options.filter((item) => item.key !== option.key),
                        })}>{t("applicationForm.removeOption")}</Button>
                      </div>
                    </div>
                  ))}
                  <Button type="button" size="sm" variant="secondary" onClick={() => updateQuestion(index, {
                    options: [...question.options, { key: nextKey.current++, label: "" }],
                  })}>{t("applicationForm.addOption")}</Button>
                </div>
              )}
              <div className={styles.actions}>
                <OrderButtons index={index} count={questions.length} t={t} onMove={(offset) => update(move(questions, index, offset))} />
                <Button type="button" size="sm" variant="secondary" onClick={() => update(questions.filter((item) => item.key !== question.key))}>
                  {t("applicationForm.removeQuestion")}
                </Button>
              </div>
            </fieldset>
          ))}
          {failure && (
            <div role="alert">
              {errorMessages.length > 0
                ? <ul>{errorMessages.map((message, index) => <li key={index}>{message}</li>)}</ul>
                : <p>{failure.message || t("applicationForm.saveFailed")}</p>}
              {failure.stale && <Button type="button" onClick={() => setReload((count) => count + 1)}>{t("applicationForm.reload")}</Button>}
            </div>
          )}
          <div className={styles.actions}>
            <Button type="button" variant="secondary" disabled={busy} onClick={() => update([
              ...questions, { key: nextKey.current++, type: "text", prompt: "", required: false, options: [] },
            ])}>{t("applicationForm.addQuestion")}</Button>
            <Button type="submit" disabled={busy || !dirty}>{t("applicationForm.saveDraft")}</Button>
            <Button type="button" variant="dark" disabled={busy || dirty || info.revision === 0 || questions.length === 0}
              onClick={() => setConfirming(true)}>{t("applicationForm.publish")}</Button>
          </div>
          {confirming && (
            <div className={styles.confirmation}>
              <p>{t("applicationForm.confirmPublish")}</p>
              {info.requires_history_confirmation && (
                <label className={styles.checkbox}>
                  <input type="checkbox" checked={confirmedUnopened} disabled={busy}
                    onChange={(event) => setConfirmedUnopened(event.target.checked)} />
                  {t("applicationForm.confirmUnopened")}
                </label>
              )}
              <Button type="button" variant="dark" disabled={busy || (info.requires_history_confirmation && !confirmedUnopened)}
                onClick={() => persist(true)}>{t("applicationForm.confirmButton")}</Button>
            </div>
          )}
        </form>
      )}
      </Modal>
      <DiscardChangesDialog {...guard.dialogProps} />
    </>
  );
}
