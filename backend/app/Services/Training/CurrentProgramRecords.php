<?php

namespace App\Services\Training;

use App\Models\TrainingProgram;
use App\Services\Evaluation\EvaluationLifecycle;
use Illuminate\Database\Eloquent\Builder;

final class CurrentProgramRecords
{
    public static function programs(): Builder
    {
        $today = today(TrainingProgram::TIMEZONE)->toDateString();

        return TrainingProgram::operational()->where(fn (Builder $query) => $query
            ->whereDate('application_start_date', '<=', $today)
            ->orWhereDate('start_date', '<=', $today));
    }

    public static function evaluationProgramIds(): array
    {
        return TrainingProgram::visible()
            ->where('start_date', '<=', EvaluationLifecycle::today()->toDateString())
            ->get(['id', 'drafted_at', 'completed_on', 'end_date'])
            ->reject(EvaluationLifecycle::historical(...))
            ->modelKeys();
    }
}
