<?php

namespace App\Services\Training;

use App\Models\TrainingProgram;
use App\Exceptions\ProgramLifecycleConflict;
use Illuminate\Validation\ValidationException;

final class ProgramWorkspace
{
    public static function requestedId(): ?int
    {
        $request = request();
        $value = $request->header('X-Training-Program') ?? $request->query('training_program_id');
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw ValidationException::withMessages(['training_program_id' => __('training_program.not_found')]);
        }

        return $id;
    }

    public static function verifyOwner(int $programId): void
    {
        $expected = self::requestedId();
        if ($expected !== null && $expected !== $programId) {
            throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
        }
    }

    public static function selected(): ?TrainingProgram
    {
        $id = self::requestedId();

        return $id === null ? null : TrainingProgram::findOrFail($id);
    }
}
