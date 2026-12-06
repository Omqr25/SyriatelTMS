import { useState } from 'react'
import { useTranslation } from "react-i18next";
import { getTraineeEvaluation, requestReEvaluation } from "../../Api/Trainee/evaluationApi.js"
import { toast } from "react-toastify";

// Prefer the backend's message (e.g. validation errors) over Axios's generic text.
const getErrorMessage = (error) =>
    error.response?.data?.message || error.message;

export default function evaluationHooks() {
    const { t } = useTranslation("evaluation");
    const [reEvaluationForm, setRevaluationForm] = useState(false);
    const [loadingAction, setLoadingAction] = useState(true);
    const [reEvaluationState, setReEvaluationState] = useState(false);
    const [reEvaluationAvaliability, setReEvaluationAvaliability] = useState(false);
    const [reEvaluationReason, setReEvaluationReason] = useState("");
    const [evaluation, setEvaluation] = useState(null);
    const [requestStatus, setRequestStatus] = useState(null);
    const [unavailableReason, setUnavailableReason] = useState(null);
    const [hasEvaluation, setHasEvaluation] = useState(true);

    const fetchEvaluation = async () => {
        try {
            setLoadingAction(true);
            const response = await getTraineeEvaluation();
            const evaluationData = response.data;
            setEvaluation(evaluationData?.evaluation ?? null);
            // `reevaluation` is true when a request ALREADY exists,
            // so the button is only available when it is false.
            setReEvaluationAvaliability(evaluationData?.can_request_reevaluation === true);
            setRequestStatus(evaluationData?.reevaluation_status ?? null);
            setUnavailableReason(evaluationData?.reevaluation_unavailable_reason ?? null);
            setHasEvaluation(true);
        } catch (error) {
            // 404 = the supervisor has not evaluated this trainee yet.
            if (error.response?.status === 404) {
                setHasEvaluation(false);
                setEvaluation(null);
                setReEvaluationAvaliability(false);
                return;
            }
            toast.error(getErrorMessage(error))
            console.error("Failed to fetch evaluation:", error);
        } finally {
            setLoadingAction(false);
        }
    };
    const reEvaluationFunction = async (e) => {
        e.preventDefault();
        if (reEvaluationState || !reEvaluationAvaliability) return;
        try {
            setReEvaluationState(true)
            const response = await requestReEvaluation({ reason: reEvaluationReason.trim() })
            setRevaluationForm(false)
            setReEvaluationReason("")
            // Only one re-evaluation request is allowed, so hide the button.
            setReEvaluationAvaliability(false)
            setRequestStatus(response.data?.status ?? "pending");
            toast.success(t("requestSent"));
        } catch (error) {
            toast.error(getErrorMessage(error))
            console.error("Failed to send re-evaluation request:", error);
        } finally {
            setReEvaluationState(false)
        }
    }

    const closeTheForm = () => {
        if (reEvaluationState) return;
        setRevaluationForm(false)
        setReEvaluationReason("")
    }

    return {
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
        setRevaluationForm,
        setReEvaluationReason,
        reEvaluationFunction,
        closeTheForm,
    }
}
