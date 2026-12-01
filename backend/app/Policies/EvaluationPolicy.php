<?php

namespace App\Policies;

use App\Enums\EvaluationRequestStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Evaluation;
use App\Models\ReevaluationRequest;
use App\Models\Trainee;
use App\Models\User;
use App\Services\Evaluation\EvaluationLifecycle;
use Illuminate\Auth\Access\Response;

class EvaluationPolicy
{
    public function requestReevaluation(User $user, Evaluation $evaluation, ?Trainee $trainee = null): Response
    {
        $trainee ??= $user->trainee;
        if (! $trainee || (int) $trainee->user_id !== (int) $user->id || (int) $evaluation->trainee_id !== (int) $trainee->id) {
            return Response::deny(__('evaluation.unauthorized_view'));
        }
        // The write caller loads this relation with a current read after taking the trainee lock.
        if ($trainee->reevaluationRequest) {
            return Response::deny(__('evaluation.request_reevaluation_error'));
        }
        $eligibility = $this->lifecycle($trainee, 'request');
        if ($eligibility->denied()) {
            return $eligibility;
        }

        $reviewer = $trainee->trainer?->user;
        return $reviewer?->status === UserStatus::ACTIVE
            && $reviewer->roles->contains('role', UserRole::TRAINER)
            ? Response::allow()
            : Response::deny(__('evaluation.reviewer_unavailable'));
    }

    public function decideReevaluation(User $user, ReevaluationRequest $request): Response
    {
        $trainee = $request->trainee;
        if (! $this->assigned($user, $trainee)) {
            return Response::deny(__('evaluation.not_my_reevaluation'));
        }
        $status = EvaluationLifecycle::status($request);
        if ($status !== EvaluationRequestStatus::PENDING) {
            return Response::deny(__($status === EvaluationRequestStatus::EXPIRED
                ? 'evaluation.evaluation_window_closed' : 'evaluation.decided_reevaluation'));
        }
        if (! $request->evaluation || (int) $request->evaluation->trainee_id !== (int) $trainee->id) {
            return Response::deny(__('evaluation.no_evaluation_yet'));
        }

        return $this->lifecycle($trainee, 'process');
    }

    public function viewAny(User $user, int $traineeId): Response
    {
        $trainee = Trainee::find($traineeId);

        return $trainee && ($this->assigned($user, $trainee) || $user->roles()->where('role', UserRole::TRAINING_TEAM)->exists())
            ? Response::allow()
            : Response::deny(__('evaluation.evaluation_of_trainee_unauthorized'));
    }

    public function view(User $user, Evaluation $evaluation): Response
    {
        return (int) $evaluation->trainee_id === (int) $user->trainee?->id || $this->assigned($user, $evaluation->trainee)
            ? Response::allow()
            : Response::deny(__('evaluation.unauthorized_view'));
    }

    public function create(User $user, Trainee $trainee): Response
    {
        if (! $this->assigned($user, $trainee)) {
            return Response::deny(__('evaluation.not_my_trainee'));
        }
        if ($trainee->evaluation) {
            return Response::deny(__('evaluation.evaluation_already_submitted'));
        }

        return $this->lifecycle($trainee, 'initial');
    }

    private function assigned(User $user, ?Trainee $trainee): bool
    {
        return $trainee && $user->trainer && (int) $trainee->trainer_id === (int) $user->trainer->id;
    }

    private function lifecycle(Trainee $trainee, string $operation): Response
    {
        $denial = EvaluationLifecycle::denial($trainee, $operation);

        return $denial ? Response::deny(__($denial)) : Response::allow();
    }
}
