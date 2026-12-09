<?php

namespace App\Services\Evaluation;

use App\Enums\EvaluationRequestStatus;
use App\Enums\TraineeStatus;
use App\Models\ReevaluationRequest;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use Illuminate\Support\Carbon;

class EvaluationLifecycle
{
    public const GRACE_DAYS = 7;

    public static function today(): Carbon
    {
        return today(TrainingProgram::TIMEZONE);
    }

    public static function historical(?TrainingProgram $program): bool
    {
        return $program?->end_date !== null
            && ! $program->isDraft()
            && $program->end_date->toDateString() < self::expirationThreshold();
    }

    public static function expirationThreshold(): string
    {
        return self::today()->subDays(self::GRACE_DAYS)->toDateString();
    }

    public static function status(ReevaluationRequest $request): EvaluationRequestStatus
    {
        return $request->status === EvaluationRequestStatus::PENDING
            && self::historical($request->trainee?->application?->trainingProgram)
            ? EvaluationRequestStatus::EXPIRED
            : $request->status;
    }

    public static function denial(Trainee $trainee, string $operation): ?string
    {
        $program = $trainee->application?->trainingProgram;
        if (! $program || ! $program->start_date || ! $program->end_date || $program->end_date->lt($program->start_date)) {
            return 'evaluation.invalid_enrollment';
        }
        if (! $program->isVisible()) {
            return 'evaluation.archived_program';
        }
        if (! in_array($trainee->status, [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED], true)) {
            return 'evaluation.ineligible_trainee';
        }

        $today = self::today();
        if ($today->lt($program->start_date)) {
            return 'evaluation.training_not_started';
        }
        if ($operation === 'request') {
            return $program->hasEnded() ? 'evaluation.request_window_closed' : null;
        }
        if (self::historical($program)) {
            return 'evaluation.evaluation_window_closed';
        }
        if ($operation === 'initial' && $today->lt($program->end_date->copy()->subDays(self::GRACE_DAYS))) {
            return 'evaluation.evaluation_window_not_open';
        }

        return null;
    }
}
