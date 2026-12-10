<?php

namespace App\Services\Attendance;

use App\Services\Training\ProgramWorkspace;
use App\Services\Training\CurrentProgramRecords;
use App\Enums\UserRole;
use App\Models\Trainee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class AttendanceAccess
{
    public static function isHr(User $user): bool
    {
        return $user->roles->pluck('role')->containsStrict(UserRole::TRAINING_TEAM);
    }

    public static function supervisorId(User $user): ?int
    {
        if (self::isHr($user) || ! $user->roles->pluck('role')->containsStrict(UserRole::TRAINER)) {
            return null;
        }

        return $user->trainer?->id;
    }

    public static function traineeId(User $user): ?int
    {
        if (self::isHr($user) || ! $user->roles->pluck('role')->containsStrict(UserRole::TRAINEE)) {
            return null;
        }

        return $user->trainee?->id;
    }

    public static function trainees(User $user, bool $current = false): Builder
    {
        return match (true) {
            $current && self::isHr($user) => Trainee::whereHas('application', fn ($application) => $application
                ->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id'))),
            self::isHr($user) => Trainee::query()->when(ProgramWorkspace::selected(), fn ($query, $program) => $query
                ->whereHas('application', fn ($application) => $application->where('training_program_id', $program->id))),
            ($supervisor = self::supervisorId($user)) !== null => Trainee::where('trainees.trainer_id', $supervisor),
            ($trainee = self::traineeId($user)) !== null => Trainee::whereKey($trainee),
            default => Trainee::whereRaw('1 = 0'),
        };
    }

    public static function supervises(User $user, Trainee $trainee): bool
    {
        $supervisor = self::supervisorId($user);

        return $supervisor !== null && $supervisor === $trainee->trainer_id;
    }
}
