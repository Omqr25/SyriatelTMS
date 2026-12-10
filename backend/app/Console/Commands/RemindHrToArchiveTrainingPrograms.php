<?php

namespace App\Console\Commands;

use App\Enums\TrainingProgramPhase;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Notification;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Notification\InboxPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RemindHrToArchiveTrainingPrograms extends Command
{
    private const EVENT_TYPE = 'training_program_archive_reminder';

    protected $signature = 'training-programs:remind-hr-to-archive';

    protected $description = 'Notify active HR users when an unarchived training program has been completed for 30 days';

    public function handle(InboxPublisher $inbox): int
    {
        $today = CarbonImmutable::today(TrainingProgram::TIMEZONE);
        $hr = User::where('status', UserStatus::ACTIVE)
            ->whereHas('roles', fn (Builder $query) => $query->where('role', UserRole::TRAINING_TEAM))
            ->pluck('id');
        if ($hr->isEmpty()) {
            return self::SUCCESS;
        }

        $lastCompletion = $today->subDays(30);
        TrainingProgram::visible()->where(fn (Builder $query) => $query
            ->whereDate('completed_on', '<=', $lastCompletion->toDateString())
            ->orWhere(fn (Builder $scheduled) => $scheduled->whereNull('completed_on')
                ->whereDate('end_date', '<=', $lastCompletion->subDay()->toDateString())))
            ->select('id')->eachById(function (TrainingProgram $candidate) use ($inbox, $hr, $today) {
                DB::transaction(function () use ($candidate, $inbox, $hr, $today) {
                    $program = TrainingProgram::lockForUpdate()->find($candidate->id);
                    if (! $program?->isVisible() || $program->lifecyclePhase() !== TrainingProgramPhase::Completed) {
                        return;
                    }

                    $due = $program->completionAt()->addDays(30);
                    if ($due->gt($today)
                        || Notification::where('event_key', self::EVENT_TYPE.':'.$program->id)->exists()) {
                        return;
                    }

                    $inbox->publish(
                        null, $hr, self::EVENT_TYPE, (string) $program->id,
                        'Training program archive reminder',
                        "{$program->name} completed training at least 30 days ago and is still unarchived.",
                        ['training_program_id' => $program->id, 'record_type' => 'training_program', 'record_id' => $program->id],
                    );
                }, 3);
            });

        return self::SUCCESS;
    }
}
