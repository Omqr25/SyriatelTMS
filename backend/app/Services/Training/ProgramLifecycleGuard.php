<?php

namespace App\Services\Training;

use App\Enums\TrainingProgramOperation as Operation;
use App\Enums\TrainingProgramPhase as Phase;
use App\Exceptions\ProgramLifecycleConflict;
use App\Models\TrainingProgram;

final class ProgramLifecycleGuard
{
    /**
     * Call after role/ownership authorization. For writes, pass the owning program
     * reloaded under a lock in the same transaction as the write.
     */
    public function ensureAllowed(
        TrainingProgram $program,
        Operation $operation,
        ?int $expectedProgramId = null,
    ): void {
        if ($denial = $this->denial($program, $operation, $expectedProgramId)) {
            throw new ProgramLifecycleConflict($denial);
        }
    }

    public function denial(TrainingProgram $program, Operation $operation, ?int $expectedProgramId = null): ?string
    {
        if ($expectedProgramId !== null && $expectedProgramId !== (int) $program->id) {
            return 'PROGRAM_CONTEXT_MISMATCH';
        }

        $phase = $program->lifecyclePhase();
        if ($phase === Phase::Completed) {
            return 'PROGRAM_COMPLETED';
        }

        // HR may revise an uncompleted archived calendar in preparation for restore.
        if ($operation === Operation::EditCalendar) {
            return null;
        }

        if ($program->archived_at !== null) {
            return 'PROGRAM_ARCHIVED';
        }
        if ($program->isDraft()) {
            return $operation === Operation::Prepare ? null : 'INVALID_PROGRAM_PHASE';
        }

        $allowed = match ($operation) {
            Operation::Prepare => $phase === Phase::Upcoming,
            Operation::Apply => $phase === Phase::RegistrationOpen,
            Operation::Recruit => in_array($phase, [Phase::RegistrationOpen, Phase::RegistrationClosed, Phase::InProgress], true),
            Operation::Train => $phase === Phase::InProgress,
        };

        return $allowed ? null : 'INVALID_PROGRAM_PHASE';
    }
}
