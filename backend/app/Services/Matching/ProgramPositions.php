<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Models\AllocationRun;
use App\Models\PositionDefinition;
use App\Models\TrainingProgram;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Support\Facades\DB;

final class ProgramPositions
{
    public function populateAll(): void
    {
        TrainingProgram::whereNull('archived_at')->whereNull('completed_on')
            ->where('end_date', '>=', today(TrainingProgram::TIMEZONE)->toDateString())
            ->select('id')->eachById(fn ($program) => $this->populate($program->id));
    }

    public function populate(int $id): void
    {
        DB::transaction(function () use ($id) {
            $program = TrainingProgram::lockForUpdate()->find($id);
            if (! $program || $program->completed_on || $program->end_date->toDateString() < today(TrainingProgram::TIMEZONE)->toDateString()
                || app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Setup)
                || AllocationRun::forProgram($id)->inProgress()->exists()) {
                return;
            }

            // Serialize with setup and allocation writes. Never update a linked or legacy row.
            $linked = $program->positions()->whereNotNull('position_definition_id')->select('position_definition_id');
            PositionDefinition::whereNull('archived_at')->whereNotIn('id', $linked)
                ->sharedLock()->eachById(function (PositionDefinition $definition) use ($program) {
                    $position = $program->positions()->make();
                    $position->copyDefinition($definition);
                    $position->save();
                });
        }, 3);
    }
}
