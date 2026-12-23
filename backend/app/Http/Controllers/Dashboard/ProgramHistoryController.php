<?php

namespace App\Http\Controllers\Dashboard;

use App\Services\TableSort;
use App\Enums\VacationRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\Absence;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\VacationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProgramHistoryController extends Controller
{
    public function index(Request $request, TrainingProgram $program, string $kind): JsonResponse
    {
        $filter = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $ids = $program->applications()->select('id');
        $trainees = Trainee::whereIn('application_id', $ids);
        $traineeIds = (clone $trainees)->select('id');
        $search = trim($filter['search'] ?? '');
        $pattern = '%'.addcslashes($search, '\\%_').'%';
        [$query, $name, $date, $status, $searchColumn, $searchRelation] = match ($kind) {
            'applicants' => [
                Application::where('training_program_id', $program->id),
                fn ($row) => $row->full_name, fn ($row) => $row->created_at, fn ($row) => $row->status->value, 'full_name', null,
            ],
            'interviews' => [
                Interview::whereIn('application_id', $ids)->with('application:id,full_name'),
                fn ($row) => $row->application?->full_name, fn ($row) => $row->time,
                fn ($row) => $row->cancelled_at ? 'cancelled' : ($row->evaluation === null ? 'scheduled' : 'conducted'),
                'full_name', 'application',
            ],
            'trainees' => [
                $trainees->with('user:id,name'),
                fn ($row) => $row->user?->name, fn ($row) => $row->created_at, fn ($row) => $row->status->value, 'name', 'user',
            ],
            'evaluations' => [
                Evaluation::whereIn('trainee_id', $traineeIds)->with('trainee.user:id,name'),
                fn ($row) => $row->trainee?->user?->name, fn ($row) => $row->created_at, fn ($row) => $row->score, 'name', 'trainee.user',
            ],
            'attendance' => [
                Absence::whereIn('trainee_id', $traineeIds)->with('trainee.user:id,name'),
                fn ($row) => $row->trainee?->user?->name, fn ($row) => $row->date, fn () => 'absent', 'name', 'trainee.user',
            ],
            'leave' => [
                VacationRequest::whereIn('trainee_id', $traineeIds)
                    ->where('status', VacationRequestStatus::ACCEPTED)->with('trainee.user:id,name'),
                fn ($row) => $row->trainee?->user?->name, fn ($row) => $row->start_date, fn ($row) => $row->status->value, 'name', 'trainee.user',
            ],
            'announcements' => [
                Announcement::where('training_program_id', $program->id)->withCount('audiences'),
                fn ($row) => $row->title, fn ($row) => $row->created_at, fn () => 'published', 'title', null,
            ],
            'surveys' => [
                Survey::where('training_program_id', $program->id),
                fn ($row) => $row->title, fn ($row) => $row->published_at, fn ($row) => $row->status->value, 'title', null,
            ],
            'certificates' => [
                Certificate::where('training_program_id', $program->id)->with('trainee.user:id,name'),
                fn ($row) => $row->trainee?->user?->name, fn ($row) => $row->published_at, fn ($row) => $row->state->value, 'name', 'trainee.user',
            ],
            default => abort(404),
        };
        if ($search !== '') {
            if ($searchRelation) {
                $query->whereHas($searchRelation, fn ($related) => $related->where($searchColumn, 'like', $pattern));
            } else {
                $query->where($searchColumn, 'like', $pattern);
            }
        }

        [$nameField, $dateField, $statusField] = match ($kind) {
            'applicants' => ['full_name', 'created_at', 'status'],
            'interviews' => ['applicant', 'time', 'interview_status'],
            'trainees' => ['user_name', 'created_at', 'status'],
            'evaluations' => ['trainee_name', 'created_at', 'score'],
            'attendance' => ['trainee_name', 'date', 'date'],
            'leave' => ['trainee_name', 'start_date', 'status'],
            'announcements' => ['title', 'created_at', 'created_at'],
            'surveys' => ['title', 'published_at', 'status'],
            'certificates' => ['trainee_name', 'published_at', 'state'],
        };
        $fields = ['name' => $nameField, 'status' => $statusField, 'date' => $dateField];

        return response()->json(TableSort::apply($request, $query, $fields, $dateField)->paginate(20)
            ->through(fn ($row) => [
                'id' => $row->id,
                'name' => $name($row),
                'date' => $date($row)?->toIso8601String(),
                'status' => $status($row),
                'details' => match ($kind) {
                    'announcements' => ['description' => $row->description, 'audience_count' => $row->audiences_count],
                    'interviews' => ['location' => $row->location, 'evaluation' => $row->evaluation],
                    'leave' => ['end_date' => $row->end_date?->toDateString()],
                    default => null,
                },
            ]));
    }
}
