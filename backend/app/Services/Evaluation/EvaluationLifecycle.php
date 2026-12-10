<?php

namespace App\Services\Evaluation;

use App\Enums\EvaluationRequestStatus;
use App\Enums\TraineeStatus;
use App\Models\ReevaluationRequest;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use Carbon\CarbonImmutable;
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
        return $program !== null
            && ! $program->isDraft()
            && self::today()->gte(self::closesAt($program));
    }

    public static function closesAt(TrainingProgram $program): CarbonImmutable
    {
        return $program->completionAt()->addDays(self::GRACE_DAYS);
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
        if (! $program) {
            return 'evaluation.invalid_enrollment';
        }
        $completion = $program->completionAt();
        $lastTrainingDay = $completion->subDay();
        $startDate = $program->start_date->toDateString();
        if ($lastTrainingDay->toDateString() < $startDate) {
            return 'evaluation.invalid_enrollment';
        }
        if (! $program->isVisible()) {
            return 'evaluation.archived_program';
        }
        if (! in_array($trainee->status, [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED], true)) {
            return 'evaluation.ineligible_trainee';
        }

        $today = self::today();
        if ($today->toDateString() < $startDate) {
            return 'evaluation.training_not_started';
        }
        if ($operation === 'request' && $today->gte($completion)) {
            return 'evaluation.request_window_closed';
        }
        if (self::historical($program)) {
            return 'evaluation.evaluation_window_closed';
        }
        if ($operation !== 'process' && $today->lt($lastTrainingDay->subDays(self::GRACE_DAYS))) {
            return 'evaluation.evaluation_window_not_open';
        }

        return null;
    }
}
