<?php

namespace App\Console\Commands;

use App\Enums\EvaluationRequestStatus;
use App\Models\ReevaluationRequest;
use App\Models\TrainingProgram;
use App\Services\Evaluation\EvaluationLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireReevaluationRequests extends Command
{
    protected $signature = 'evaluations:expire-requests';

    protected $description = 'Expire overdue pending re-evaluation requests';

    public function handle(): int
    {
        $completionCutoff = EvaluationLifecycle::today()->subDays(EvaluationLifecycle::GRACE_DAYS)->toDateString();

        TrainingProgram::visible()
            ->where(fn ($query) => $query->whereDate('completed_on', '<=', $completionCutoff)
                ->orWhere(fn ($fallback) => $fallback->whereNull('completed_on')->where('end_date', '<', $completionCutoff)))
            ->whereHas('applications.trainee.reevaluationRequest', fn ($query) => $query->where('status', EvaluationRequestStatus::PENDING))
            ->select('id')->eachById(function (TrainingProgram $candidate) {
                DB::transaction(function () use ($candidate) {
                    $program = TrainingProgram::lockForUpdate()->find($candidate->id);
                    if ($program?->isVisible() && EvaluationLifecycle::historical($program)) {
                        ReevaluationRequest::where('status', EvaluationRequestStatus::PENDING)
                            ->whereHas('trainee.application', fn ($query) => $query->where('training_program_id', $program->id))
                            ->toBase()->update(['status' => EvaluationRequestStatus::EXPIRED->value]);
                    }
                }, 3);
            });

        return self::SUCCESS;
    }
}
