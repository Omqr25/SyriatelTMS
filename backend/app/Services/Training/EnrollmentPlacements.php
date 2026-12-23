<?php

namespace App\Services\Training;

use App\Enums\ApplicationStatus;
use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Models\AllocationLock;
use App\Models\Application;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class EnrollmentPlacements
{
    public static function current(int $program): Builder
    {
        return DB::table('enrollment_placements as e')->where('e.program_id', $program)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('enrollment_placements as newer')
                ->whereColumn('newer.application_id', 'e.application_id')->whereColumn('newer.version', '>', 'e.version'));
    }

    public static function reserved(int $program): array
    {
        return self::current($program)->whereNotNull('reserved_position_id')->groupBy('reserved_position_id')
            ->selectRaw('reserved_position_id, COUNT(*) AS seats')->pluck('seats', 'reserved_position_id')->all();
    }

    public static function locked(int $program, ?int $exceptApplicant = null): array
    {
        return AllocationLock::where('program_id', $program)
            ->when($exceptApplicant, fn ($query) => $query->where('application_id', '<>', $exceptApplicant))
            ->whereHas('application', fn ($query) => $query->eligibleForMatching())
            ->groupBy('position_id')->selectRaw('position_id, COUNT(*) AS seats')->pluck('seats', 'position_id')->all();
    }

    public static function inUse(int $program, int $position): bool
    {
        return self::current($program)->where(fn ($q) => $q->where('position_id', $position)
            ->orWhere('reserved_position_id', $position))->exists();
    }

    public function options(Application $application): array
    {
        app(ProgramLifecycleGuard::class)->ensureAllowed($application->trainingProgram, TrainingProgramOperation::Recruit);
        abort_unless(in_array($application->status, [ApplicationStatus::ACCEPTED, ApplicationStatus::ACTIVE], true), 409);
        $program = $application->trainingProgram;
        $current = self::current($program->id)->where('application_id', $application->id)->first();
        $reserved = self::reserved($program->id);
        $locked = self::locked($program->id, $application->id);

        return [
            'version' => $current?->version ?? 0,
            'position_id' => $current?->position_id,
            'reserved_position_id' => $current?->reserved_position_id,
            'positions' => $program->positions()->where('enabled', true)->orderBy('title')->orderBy('id')
                ->get(['id', 'title', 'max_seats'])->map(fn ($p) => [
                    'id' => $p->id, 'title' => $p->title, 'remaining' => $p->max_seats - ($reserved[$p->id] ?? 0) - ($locked[$p->id] ?? 0),
                ]),
        ];
    }

    public function save(int $id, array $data, bool $activate): Application
    {
        $programId = Application::findOrFail($id, ['training_program_id'])->training_program_id;

        return DB::transaction(function () use ($id, $data, $activate, $programId) {
            // Serialize with capacity edits and other activations before the first consistent read.
            $program = TrainingProgram::lockForUpdate()->findOrFail($programId);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            $applicant = $program->applications()->lockForUpdate()->findOrFail($id);
            if ($activate) {
                $applicant = app(ApplicationService::class)->activateTrainee($id);
            }
            abort_unless($applicant->status === ApplicationStatus::ACTIVE && $applicant->trainee()->exists(), 409);

            $current = self::current($programId)->where('application_id', $id)->first();
            $position = isset($data['position_id']) ? (int) $data['position_id'] : null;
            $seat = isset($data['reserved_position_id']) ? (int) $data['reserved_position_id'] : null;
            if ($current?->position_id === $position && $current?->reserved_position_id === $seat) {
                return $applicant;
            }
            $version = $current?->version ?? 0;
            abort_if((int) ($data['version'] ?? 0) !== $version, 409, __('matching_positions.placement_stale'));
            $ids = array_unique(array_filter([$position, $seat]));
            $titles = $program->positions()->where('enabled', true)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->pluck('title', 'id');
            abort_if(count($ids) !== $titles->count(), 409, __('matching_positions.placement_stale'));
            if ($seat && $current?->reserved_position_id !== $seat) {
                $capacity = $program->positions()->whereKey($seat)->value('max_seats');
                $locked = self::locked($programId)[$seat] ?? 0;
                abort_if($locked + self::current($programId)->where('reserved_position_id', $seat)->count() >= $capacity,
                    409, __('matching_positions.full'));
            }
            $event = DB::table('enrollment_placements')->insertGetId([
                'program_id' => $programId, 'application_id' => $id, 'version' => $version + 1,
                'position_id' => $position, 'position_title' => $titles[$position] ?? null,
                'reserved_position_id' => $seat, 'reserved_position_title' => $titles[$seat] ?? null,
                'created_by' => auth('api')->id(), 'created_at' => now(),
            ]);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'create', 'enrollment_placement',
                $event, $programId, ['application_id' => $id, 'revision' => $version + 1]);

            return $applicant;
        }, 3);
    }
}
