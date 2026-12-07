<?php

namespace App\Console\Commands;

use App\Jobs\MarkTaskAsOverdueJob;
use App\Models\TrainingProgram;
use App\Enums\TaskStatus;
use App\Models\Task;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:update-overdue-tasks')]
#[Description('Command description')]
class UpdateOverdueTasks extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        Task::query()
            ->whereHas('milestone.program.trainingProgram', fn ($query) => $query->operational()->where('start_date', '<=', today(TrainingProgram::TIMEZONE)->toDateString()))
            ->where('deadline', '<', now())
            ->whereIn('status', [TaskStatus::PENDING->value, TaskStatus::IN_PROGRESS->value, TaskStatus::NeedFix->value])
            ->eachById(fn (Task $task) => (new MarkTaskAsOverdueJob($task))->handle());

        $this->info('Overdue tasks updated.');

        return self::SUCCESS;
    }
}
