<?php

namespace App\Services\Training;

use App\Models\TrainingProgram;
use Illuminate\Database\Eloquent\Builder;

final class CurrentProgramRecords
{
    public static function programs(): Builder
    {
        $today = today(TrainingProgram::TIMEZONE)->toDateString();

        return TrainingProgram::operational()->where(fn (Builder $query) => $query
            ->where('application_start_date', '<=', $today)
            ->orWhere('start_date', '<=', $today));
    }
}
