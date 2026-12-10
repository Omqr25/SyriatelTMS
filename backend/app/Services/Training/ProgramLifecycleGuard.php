<?php

namespace App\Services\Training;

use App\Enums\TrainingProgramOperation as Operation;
use App\Enums\TrainingProgramPhase as Phase;
use App\Exceptions\ProgramLifecycleConflict;
use App\Models\TrainingProgram;

final class ProgramLifecycleGuard
{
    public function lock(int $id): TrainingProgram
    {
        return TrainingProgram::sharedLock()->findOrFail($id);
    }

    public function ensureNotArchived(TrainingProgram $program): void
    {
        if ($program->archived_at !== null) {
            throw new ProgramLifecycleConflict('PROGRAM_ARCHIVED');
        }
    }

    public function allows(?TrainingProgram $program, Operation $operation): bool
    {
        return $program !== null
            && $this->denial($program, $operation, ProgramWorkspace::requestedId()) === null;
    }

    /**
     * Call after role/ownership authorization. For writes, pass the owning program
     * reloaded under a lock in the same transaction as the write.
     */
    public function ensureAllowed(
        TrainingProgram $program,
        Operation $operation,
        ?int $expectedProgramId = null,
    ): void {
        ProgramWorkspace::verifyOwner((int) $program->id);
        $denial = $this->denial($program, $operation, $expectedProgramId);
        if ($denial !== null) {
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

        if ($program->archived_at !== null) {
            return 'PROGRAM_ARCHIVED';
        }

        if ($operation === Operation::EditCalendar) {
            return null;
        }
        if ($program->isDraft()) {
            return in_array($operation, [Operation::Prepare, Operation::Setup], true) ? null : 'INVALID_PROGRAM_PHASE';
        }

        $allowed = match ($operation) {
            Operation::Prepare => $phase === Phase::Upcoming,
            Operation::Setup => true,
            Operation::Apply => $phase === Phase::RegistrationOpen,
            Operation::Recruit => in_array($phase, [Phase::RegistrationOpen, Phase::RegistrationClosed, Phase::InProgress], true),
            Operation::Train => $phase === Phase::InProgress,
        };

        return $allowed ? null : 'INVALID_PROGRAM_PHASE';
    }
}
