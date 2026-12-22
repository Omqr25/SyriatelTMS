<?php

namespace App\Console\Commands;

use App\Models\TrainingProgram;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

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

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('The demo calendar can only be repaired in local and testing environments.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $changes = DB::transaction(function () use ($dryRun) {
            if (! $dryRun) {
                // Use the same calendar lock as create, edit, and publish.
                DB::table('training_program_calendar')->where('id', 1)->increment('revision');
            }

            $programs = TrainingProgram::visible()->orderBy('start_date')->orderBy('id')->get();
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

                $changes[] = [$program->name, $oldStart->toDateString(), $oldEnd->toDateString(), $start->toDateString(), $end->toDateString()];
                if (! $dryRun) {
                    $program->start_date = $start->toDateString();
                    $program->end_date = $end->toDateString();
                    $program->revision++;
                    $program->save();
                }
            }

            return $changes;
        }, 3);

        if ($changes === []) {
            $this->info('No overlapping demo training dates needed repair.');
        } else {
            $this->table(['Demo program', 'Previous start', 'Previous end', 'New start', 'New end'], $changes);
        }

        if (! $dryRun) {
            $running = TrainingProgram::inProgress()->pluck('name');
            $this->info('Training in progress: '.($running->isEmpty() ? 'none' : $running->join(', ')));
            if ($running->count() > 1) {
                $this->error('Training dates still overlap on records outside the local demo schedule.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
