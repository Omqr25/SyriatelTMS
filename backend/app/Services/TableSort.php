<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Department;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TableSort
{
    // Only the fields exposed by the current list may be used for ordering.
    public static function apply(Request $request, Builder $query, array $fields, string $default): Builder
    {
        $options = $request->validate([
            'sort' => ['nullable', 'string', Rule::in(array_keys($fields))],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);
        $field = $fields[$options['sort'] ?? null] ?? $default;
        $direction = $options['direction'] ?? 'desc';

        if (in_array($field, ['gpa', 'english_test_score', 'previous_score', 'score', 'overall_rating', 'evaluation'], true)) {
            $query->orderByRaw("CASE WHEN $field IS NULL THEN 1 ELSE 0 END");
        }
        $column = match ($field) {
            'user_name', 'user_email' => User::select($field === 'user_name' ? 'name' : 'email')
                ->whereColumn('users.id', 'trainees.user_id'),
            'department' => Department::select('name')->whereColumn('departments.id', 'trainees.department_id'),
            'supervisor' => Trainer::select('users.name')->join('users', 'users.id', '=', 'trainers.user_id')
                ->whereColumn('trainers.id', 'trainees.trainer_id'),
            'publisher' => User::select('name')->whereColumn('users.id', 'announcements.publisher_id'),
            'applicant' => Application::select('full_name')->whereColumn('applications.id', 'interviews.application_id'),
            'interview_status' => DB::raw("CASE WHEN cancelled_at IS NOT NULL THEN 'cancelled'
                WHEN evaluation IS NULL THEN 'scheduled' ELSE 'conducted' END"),
            'trainee_name', 'certificate_name' => self::traineeName($query, $field === 'certificate_name'),
            'applied' => DB::raw('COALESCE('.$query->getQuery()->getGrammar()->wrap('summary->counts->applied').', 0) + 0'),
            'row_status' => DB::raw('COALESCE(reason, status)'),
            default => $field,
        };
        $query->orderBy($column, $direction);
        if ($field === 'uncertainty_flag') {
            $query->orderBy('is_locked', $direction);
        }

        return $field === 'id' ? $query : $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);
    }

    private static function traineeName(Builder $query, bool $snapshot): Builder
    {
        $name = Trainee::join('users', 'users.id', '=', 'trainees.user_id')
            ->whereColumn('trainees.id', $query->qualifyColumn('trainee_id'));
        if ($snapshot) {
            $frozen = $query->getQuery()->getGrammar()->wrap('certificates.snapshot->trainee_name');

            return $name->selectRaw("COALESCE($frozen, users.name)");
        }

        return $name->select('users.name');
    }

    public const TRAINEES = [
        'name' => 'user_name', 'email' => 'user_email', 'status' => 'status',
        'department' => 'department', 'supervisor' => 'supervisor',
    ];
}
