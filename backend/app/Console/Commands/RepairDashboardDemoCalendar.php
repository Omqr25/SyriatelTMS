<?php

namespace App\Console\Commands;

use App\Enums\TrainingProgramPhase;
use App\Models\TrainingProgram;
use App\Services\Training\TrainingProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RepairDashboardDemoCalendar extends Command
{
    protected $signature = 'training-programs:repair-demo-calendar {--dry-run : Preview proposed dates}';

    protected $description = 'Reschedule overlapping programs created by the local HR dashboard demo seeder';

    private const DEMO_NAMES = [
        '[Demo] Network Engineering',
        '[Demo] Software Engineering',
        '[Demo] Telecom Operations',
        '[Demo] Customer Experience',
        '[Demo] Data Analytics',
        '[Demo] Cloud Infrastructure',
    ];

    public function handle(TrainingProgramService $calendar): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('The demo calendar can only be repaired in local and testing environments.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        try {
            [$changes, $running] = DB::transaction(fn () => $this->repair($dryRun, $calendar->latestStartDate()), 3);
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($changes === []) {
            $this->info('No overlapping demo training dates needed repair.');
        } else {
            $this->table(['Demo program', 'Previous start', 'Previous end', 'New start', 'New end'], $changes);
        }

        if (! $dryRun) {
            $this->info('Training in progress: '.($running->isEmpty() ? 'none' : $running->join(', ')));
        }

        return self::SUCCESS;
    }

    private function repair(bool $dryRun, string $latestStart): array
    {
        if (! $dryRun) {
            // Match the lock order used for calendar edits.
            DB::table('training_program_calendar')->where('id', 1)->increment('revision');
        }

        $programs = TrainingProgram::visible()->orderBy('start_date')->orderBy('id')
            ->when(! $dryRun, fn ($query) => $query->lockForUpdate())->get();
        [$demo, $fixed] = $programs->partition(fn (TrainingProgram $program) => ! $program->hasEnded()
            && in_array($program->name, self::DEMO_NAMES, true)
            && $program->description === 'Fictional data for the local HR dashboard.');
        $today = CarbonImmutable::today(TrainingProgram::TIMEZONE);
        $previousEnd = null;
        $changes = [];

        foreach ($demo as $program) {
            $oldStart = CarbonImmutable::parse($program->start_date->toDateString(), TrainingProgram::TIMEZONE);
            $oldEnd = CarbonImmutable::parse($program->end_date->toDateString(), TrainingProgram::TIMEZONE);
            $duration = (int) $oldStart->diffInDays($oldEnd);
            $start = $previousEnd && $oldStart->lte($previousEnd) ? $previousEnd->addDay()->max($today) : $oldStart;
            $end = $start->addDays($duration);

            foreach ($fixed as $slot) {
                if ($end->toDateString() < $slot->start_date->toDateString()) {
                    break;
                }
                if ($start->toDateString() <= $slot->end_date->toDateString()) {
                    $start = CarbonImmutable::parse($slot->end_date->toDateString(), TrainingProgram::TIMEZONE)
                        ->addDay()->max($today);
                    $end = $start->addDays($duration);
                }
            }

            $previousEnd = $end;
            if ($start->eq($oldStart)) {
                continue;
            }
            if ($start->toDateString() > $latestStart) {
                throw ValidationException::withMessages([
                    'start_date' => "{$program->name} cannot be moved within the training planning horizon.",
                ]);
            }

            $changes[] = [$program->name, $oldStart->toDateString(), $oldEnd->toDateString(), $start->toDateString(), $end->toDateString()];
            $program->start_date = $start->toDateString();
            $program->end_date = $end->toDateString();
        }

        $this->validateProjectedTrainingDates($programs);
        if (! $dryRun) {
            foreach ($demo->filter(fn (TrainingProgram $program) => $program->isDirty(['start_date', 'end_date'])) as $program) {
                $program->revision++;
                if (! $program->save()) {
                    throw new RuntimeException("Could not save the repaired schedule for program {$program->id}.");
                }
            }
        }

        $running = $programs->filter(fn (TrainingProgram $program) => $program->lifecyclePhase() === TrainingProgramPhase::InProgress)
            ->pluck('name');

        return [$changes, $running];
    }

    private function validateProjectedTrainingDates(Collection $programs): void
    {
        $previous = null;
        $scheduled = $programs->reject(fn (TrainingProgram $program) => $program->hasEnded())
            ->sortBy(fn (TrainingProgram $program) => $program->start_date->toDateString());

        foreach ($scheduled as $program) {
            if ($program->end_date->lt($program->start_date)) {
                throw ValidationException::withMessages([
                    'end_date' => "{$program->name} ends before its training start date.",
                ]);
            }
            if ($previous && $program->start_date->lte($previous->end_date)) {
                throw ValidationException::withMessages([
                    'start_date' => "Training dates still overlap between {$previous->name} (#{$previous->id}) and {$program->name} (#{$program->id}).",
                ]);
            }
            $previous = $program;
        }
    }
}
