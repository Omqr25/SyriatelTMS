import EvaluationResult from "../../../../features/evaluation/EvaluationResult";
import BlocArea from "../../../../components/ui/Bloc_Area.jsx"
import Button from "../../../../components/ui/Button.jsx"
import Modal from "../../../../components/ui/Modal.jsx"
import {Field,Input} from "../../../../components/ui/Field.jsx"
import styles from "./EvaluationPage.module.css";
import { useEffect } from "react";
import Loading from "../../../../components/ui/Loading";
import { useTranslation } from 'react-i18next';
import evaluationHooks from "../../../../hooks/TraineeHooks/evaluationHooks.js"
export default function EvaluationPage(){
    const {t}=useTranslation('trainee')
    
    const {reEvaluationForm,
        loadingAction,
        reEvaluationState,
        reEvaluationAvaliability,
        reEvaluationReason,
        evaluation,
        hasEvaluation,
        fetchEvaluation,
        reEvaluationFunction,
        setRevaluationForm,
        setReEvaluationReason,
        closeTheForm,} = evaluationHooks()
    useEffect(() => {
    fetchEvaluation();
  }, []);

    const reEvaluationFormComponent = (
  <Modal
    title={t("evaluation.reEvaluationRequest")}
    onClose={() => closeTheForm()}
  >
    <form
      className={styles.modalContent}
      onSubmit={reEvaluationFunction}
    >
      <Field
        label={t("evaluation.reason")}
        children={
          <Input
            required
            minLength={10}
            maxLength={100}
            value={reEvaluationReason}
            onChange={(reason) => setReEvaluationReason(reason.target.value)}
          />
        }
      />
      <Button
        type="submit"
        loading={reEvaluationState}
        disabled={reEvaluationState}
      >
        {t("evaluation.send")}
      </Button>
    </form>
  </Modal>
);
    if(loadingAction) return <Loading />;
    if (!hasEvaluation) {
      return (
        <div className={styles.evaluation}>
          <section className={styles.finalEvaluation}>
            <div className={styles.blocArea}>
              <BlocArea
                title={t("evaluation.generalEvaluation")}
                children={
                  <p className={styles.feedback}>{t("evaluation.noEvaluationYet")}</p>
                }
              />
            </div>
          </section>
        </div>
      );
    }
    return (
            <>
            <div className={styles.evaluation}>
                {evaluation && <EvaluationResult evaluation={evaluation} />}
              {reEvaluationAvaliability && <div className={styles.actions}>
                <Button
                  className={styles.reEvaluateRequest}
                  onClick={() => setRevaluationForm(true)}
                >
                  {t("evaluation.reEvaluate")}
                </Button>
              </div>}
              {!reEvaluationAvaliability && <p role="status">{t("evaluation.requestAlreadyUsed")}</p>}
              {reEvaluationForm && 
              reEvaluationFormComponent 
        }
  </div>
  </>
);
}