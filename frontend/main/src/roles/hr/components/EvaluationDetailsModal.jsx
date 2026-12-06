import { useTranslation } from "react-i18next";
import Modal from "../../../components/ui/Modal";
import EvaluationResult from "../../../features/evaluation/EvaluationResult";

export default function EvaluationDetailsModal({ isOpen = true, onClose, evaluation }) {
  const { t } = useTranslation("evaluation");
  if (!isOpen) return null;

  return (
    <Modal size="large" title={t("savedTitle")} onClose={onClose}>
      {evaluation ? <EvaluationResult evaluation={evaluation} showHiring /> : <p>{t("empty")}</p>}
    </Modal>
  );
}
