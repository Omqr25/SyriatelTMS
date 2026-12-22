<?php

namespace App\Services\Attendance;

use App\Services\Audit\AccessDenial;
use App\Enums\TraineeStatus;
use App\Enums\VacationRequestStatus;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AttendanceLists
{
    public const SUPERVISOR_PAGE_SIZE = 10;

    public static function filters(Request $request, array $sorts, array $fields = [], bool $current = false): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'trainee_id' => ['nullable', 'integer', 'min:1'],
            ...($current ? [] : ['program_id' => ['nullable', 'integer', 'min:1']]),
            'supervisor_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in($sorts)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ] + $fields);
    }

    public static function filterTrainees(Builder $query, User $user, array $filters): Builder
    {
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search) {
                $query->whereHas('user', fn (Builder $person) => $person
                    ->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
                if (ctype_digit($search) && strlen($search) <= 18) {
                    $query->orWhere('trainees.id', $search);
                }
            });
        }

        return $query
            ->when($filters['trainee_id'] ?? null, fn (Builder $q, $id) => $q->where('trainees.id', $id))
            ->when($filters['program_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('application', fn (Builder $a) => $a->where('training_program_id', $id)))
            ->when(AttendanceAccess::isHr($user) ? ($filters['supervisor_id'] ?? null) : null,
                fn (Builder $q, $id) => $q->where('trainees.trainer_id', $id));
    }

    public static function sort(Builder $query, array $filters, string $defaultSort, string $defaultDirection = 'desc'): Builder
    {
        $key = $filters['sort'] ?? $defaultSort;
        $direction = $filters['direction'] ?? $defaultDirection;
        if ($key === 'name') {
            if ($query->getModel() instanceof Trainee) {
                $name = User::select('name')->whereColumn('users.id', 'trainees.user_id');
            } else {
                $name = Trainee::select('users.name')->join('users', 'users.id', '=', 'trainees.user_id')
                    ->whereColumn('trainees.id', $query->getModel()->qualifyColumn('trainee_id'));
            }
            $query->orderBy($name, $direction);
        } else {
            $query->orderBy($key, $direction);
        }

        return $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);
    }

    public static function withCounts(Builder $query): Builder
    {
        return $query->withCount([
            'absences as total_absences',
            'absences as excused_absences' => fn (Builder $q) => $q->classification(true),
            'absences as unexcused_absences' => fn (Builder $q) => $q->classification(false),
        ]);
    }

    public function records(Request $request)
    {
        $user = $request->user('api');
        $filters = self::filters($request, ['name', 'total_absences', 'excused_absences', 'unexcused_absences'], [
            'recorded' => ['nullable', Rule::in(['with', 'without', 'unexcused'])],
        ]);
        $query = self::filterTrainees(AttendanceAccess::trainees($user), $user, $filters)
            ->where('trainees.status', TraineeStatus::ACTIVE)
            ->with('user:id,name,email');
        match ($filters['recorded'] ?? null) {
            'with' => $query->has('absences'),
            'without' => $query->doesntHave('absences'),
            'unexcused' => $query->whereHas('absences', fn (Builder $q) => $q->classification(false)),
            default => null,
        };

        $pageSize = AttendanceAccess::supervisorId($user) !== null ? self::SUPERVISOR_PAGE_SIZE : 25;

        return self::sort(self::withCounts($query), $filters, 'name', 'asc')->paginate($pageSize)->withQueryString();
    }

    public function summary(Request $request, bool $current = false)
    {
        $user = $request->user('api');
        $filters = self::filters($request, ['name', 'total_absences', 'excused_absences', 'unexcused_absences', 'approved_leaves'], [
            'recorded' => ['nullable', Rule::in(['with', 'without', 'unexcused'])],
            'record_type' => ['nullable', Rule::in(['absence', 'leave'])],
            'classification' => ['nullable', Rule::in(['excused', 'unexcused'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ], $current);

        $approved = fn (Builder $query) => $query->where('status', VacationRequestStatus::ACCEPTED);
        $date = $filters['date'] ?? null;
        $classification = $filters['classification'] ?? null;
        $matchingAbsence = fn (Builder $query) => $query
            ->when($date, fn (Builder $q) => $q->whereDate('date', $date))
            ->when($classification, fn (Builder $q) => $q->classification($classification === 'excused'));
        $matchingLeave = fn (Builder $query) => $approved($query)
            ->when($date, fn (Builder $q) => $q->overlapping($date, $date));

        // Include inactive trainees with records within the selected scope.
        $query = self::filterTrainees(AttendanceAccess::trainees($user, $current), $user, $filters)
            ->with('user:id,name,email')
            ->where(fn (Builder $q) => $q->where('trainees.status', TraineeStatus::ACTIVE)
                ->orWhereHas('absences')->orWhereHas('vacationRequests', $approved));

        match ($filters['record_type'] ?? null) {
            'absence' => $query->whereHas('absences', $matchingAbsence),
            'leave' => $query->whereHas('vacationRequests', $matchingLeave),
            default => $classification
                ? $query->whereHas('absences', $matchingAbsence)
                : $query->when($date, fn (Builder $q) => $q->where(fn (Builder $records) => $records
                    ->whereHas('absences', $matchingAbsence)->orWhereHas('vacationRequests', $matchingLeave))),
        };

        match ($filters['recorded'] ?? null) {
            'with' => $query->has('absences'),
            'without' => $query->doesntHave('absences'),
            'unexcused' => $query->whereHas('absences', fn (Builder $q) => $q->classification(false)),
            default => null,
        };

        return self::sort(self::withCounts($query)->withCount(['vacationRequests as approved_leaves' => $approved]),
            $filters, 'name', 'asc')->paginate(25)->withQueryString();
    }

    public function record(User $user, int $id, bool $current = false): Trainee
    {
        return AccessDenial::scopedLookup('attendance_record', fn () => self::withCounts(AttendanceAccess::trainees($user, $current))
            ->with(['user:id,name,email', 'trainer.user:id,name', 'department:id,name', 'application.trainingProgram:id,name'])
            ->findOrFail($id));
    }

    public static function counts(Trainee $trainee): array
    {
        return [
            'total_absences' => (int) $trainee->total_absences,
            'excused_absences' => (int) $trainee->excused_absences,
            'unexcused_absences' => (int) $trainee->unexcused_absences,
        ];
    }

    public function options(User $user, bool $current = false): array
    {
        $trainees = AttendanceAccess::trainees($user, $current);
        $programs = $current ? [] : TrainingProgram::whereHas('applications', fn (Builder $q) => $q
            ->whereIn('applications.id', $trainees->whereNotNull('trainees.application_id')->select('trainees.application_id')))
            ->orderBy('name')->get(['id', 'name']);
        $supervisors = AttendanceAccess::isHr($user)
            ? Trainer::query()->when($current,
                fn (Builder $q) => $q->whereIn('id', $trainees->select('trainees.trainer_id')),
                fn (Builder $q) => $q->has('trainees'))
                ->with('user:id,name')->orderBy('id')->get(['id', 'user_id'])
                ->map(fn (Trainer $trainer) => ['id' => $trainer->id, 'name' => $trainer->user?->name])
            : [];

        return ['programs' => $programs, 'supervisors' => $supervisors];
    }
}
