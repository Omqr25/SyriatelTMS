
import { useId, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";

import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import Button from "../../../components/ui/Button";
import { Field, Textarea } from "../../../components/ui/Field";

import form from "../../../components/ui/Form.module.css";
import styles from "./TaskFeedbackModal.module.css";

export default function TaskFeedbackModal({
  action,
  onClose,
  onSubmit,
  loading = false,
}) {
  const { t } = useTranslation();
  const formId = useId();

  const [feedback, setFeedback] = useState("");
  const [error, setError] = useState("");

  const isEvaluation = action === "evaluate";

  const title = isEvaluation
    ? t("task.evaluate", "تقييم المهمة")
    : t("task.requestRevision", "طلب إصلاح المهمة");

  const handleSubmit = async (e, markSubmitted) => {
    e.preventDefault();
    setError("");

    const value = feedback.trim();

    if (!value) {
      const message = t("task.feedbackRequired", "يرجى كتابة الملاحظات أولاً");
      setError(message);
      toast.error(message);
      return;
    }

    try {
      const ok = await onSubmit(value);
      if (ok !== false) markSubmitted();
    } catch (err) {
      const message = err?.response?.data?.message ||
        err?.message ||
        t("task.feedbackError", "حدث خطأ، يرجى المحاولة مجدداً");
      setError(message);
      toast.error(message);
    }
  };

  return (
    <GuardedFormModal
      title={title}
      isDirty={feedback !== ""}
      isSubmitting={loading}
      onClose={onClose}
      onDiscard={() => setFeedback("")}
      footer={({ requestClose }) => (
        <>
          <Button
            variant="secondary"
            onClick={requestClose}
            disabled={loading}
          >
            {t("action.cancel", "إلغاء")}
          </Button>

          <Button
            type="submit" form={formId}
            variant="primary"
            loading={loading}
          >
            {isEvaluation
              ? t("task.confirmEvaluation", "تأكيد التقييم")
              : t("task.confirmRevision", "إرسال طلب الإصلاح")}
          </Button>
        </>
      )}
    >
      {({ markSubmitted }) => (
        <form id={formId} className={form.form} onSubmit={(e) => handleSubmit(e, markSubmitted)}>
          <Field localizeValidation label={t("task.feedback", "الملاحظات")}>
            <Textarea
              value={feedback}
              onChange={(e) => setFeedback(e.target.value)}
              placeholder={
                isEvaluation
                  ? t(
                      "task.evaluationPlaceholder",
                      "اكتب تقييمك وملاحظاتك حول أداء المتدرب..."
                    )
                  : t(
                      "task.revisionPlaceholder",
                      "حدد التعديلات المطلوبة من المتدرب..."
                    )
              }
              rows={5}
              maxLength={3000}
              required
              disabled={loading}
            />
          </Field>

          {error && (
            <p className={styles.error} role="alert">
              {Array.isArray(error) ? error.join(", ") : error}
            </p>
          )}
        </form>
      )}
    </GuardedFormModal>
  );
}
