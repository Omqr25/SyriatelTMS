import { useEffect } from "react";
import { useTranslation } from "react-i18next";
import EvaluationResult from "../../../../features/evaluation/EvaluationResult";
import BlocArea from "../../../../components/ui/Bloc_Area.jsx";
import Button from "../../../../components/ui/Button.jsx";
import GuardedFormModal from "../../../../components/ui/GuardedFormModal.jsx";
import { Field, Input } from "../../../../components/ui/Field.jsx";
import Loading from "../../../../components/ui/Loading";
import evaluationHooks from "../../../../hooks/TraineeHooks/evaluationHooks.js";
import styles from "./EvaluationPage.module.css";

export default function EvaluationPage() {
  const { t } = useTranslation("trainee");
  const {
    reEvaluationForm,
    loadingAction,
    reEvaluationState,
    reEvaluationAvaliability,
    reEvaluationReason,
    evaluation,
    hasEvaluation,
    requestStatus,
    unavailableReason,
    fetchEvaluation,
    reEvaluationFunction,
    setRevaluationForm,
    setReEvaluationReason,
    closeTheForm,
  } = evaluationHooks();

  useEffect(() => {
    fetchEvaluation();
  }, []);

  if (loadingAction) return <div data-page-scroll=""><Loading /></div>;

  if (!hasEvaluation) {
    return (
      <div className={styles.evaluation} data-page-scroll="">
        <section className={styles.finalEvaluation}>
          <div className={styles.blocArea}>
            <BlocArea title={t("evaluation.generalEvaluation")}>
              <p className={styles.feedback}>{t("evaluation.noEvaluationYet")}</p>
            </BlocArea>
          </div>
        </section>
      </div>
    );
  }

  return (
    <div className={styles.evaluation} data-page-scroll="">
      {evaluation && <EvaluationResult evaluation={evaluation} />}
      {reEvaluationAvaliability ? (
        <div className={styles.actions}>
          <Button
            className={styles.reEvaluateRequest}
            onClick={() => setRevaluationForm(true)}
          >
            {t("evaluation.reEvaluate")}
          </Button>
        </div>
      ) : (
        <p role="status">
          {requestStatus
            ? `${t("evaluation:requestStatusLabel")} ${t(`evaluation:${requestStatus}Request`)}`
            : unavailableReason ?? t("evaluation.requestAlreadyUsed")}
        </p>
      )}
      {reEvaluationForm && (
        <GuardedFormModal
          title={t("evaluation.reEvaluationRequest")}
          isDirty={reEvaluationReason !== ""}
          isSubmitting={reEvaluationState}
          onClose={closeTheForm}
        >
          <form className={styles.modalContent} onSubmit={reEvaluationFunction}>
            <Field label={t("evaluation.reason")}>
              <Input
                required
                minLength={10}
                maxLength={100}
                disabled={reEvaluationState}
                value={reEvaluationReason}
                onChange={(event) => setReEvaluationReason(event.target.value)}
              />
            </Field>
            <Button type="submit" loading={reEvaluationState} disabled={reEvaluationState}>
              {t("evaluation.send")}
            </Button>
          </form>
        </GuardedFormModal>
      )}
    </div>
  );
}
