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
        TrainingProgram::whereDate('end_date', '<', EvaluationLifecycle::today()->subDays(EvaluationLifecycle::GRACE_DAYS))
            ->whereHas('applications.trainee.reevaluationRequest', fn ($query) => $query->where('status', EvaluationRequestStatus::PENDING))
            ->select('id')->eachById(function (TrainingProgram $candidate) {
                DB::transaction(function () use ($candidate) {
                    $program = TrainingProgram::lockForUpdate()->find($candidate->id);
                    if (EvaluationLifecycle::historical($program)) {
                        ReevaluationRequest::where('status', EvaluationRequestStatus::PENDING)
                            ->whereHas('trainee.application', fn ($query) => $query->where('training_program_id', $program->id))
                            ->toBase()->update(['status' => EvaluationRequestStatus::EXPIRED->value]);
                    }
                }, 3);
            });

        return self::SUCCESS;
    }
}
