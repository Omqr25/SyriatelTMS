<?php

namespace App\Http\Controllers\Training;

use App\Services\TableSort;
use App\Services\Audit\AccessDenial;
use App\Services\Audit\SecurityAudit;
use App\Enums\ApplicationAttachmentTypes;
use App\Enums\VacationRequestStatus;
use App\Http\Controllers\Certificate\CertificateController;
use App\Http\Controllers\Controller;
use App\Http\Resources\Attendance\AbsenceResource;
use App\Http\Resources\Attendance\VacationRequestResource;
use App\Http\Resources\Evaluation\EvaluationResource;
use App\Http\Resources\Training\ApplicationAnswerResource;
use App\Http\Resources\Training\ApplicationFormResource;
use App\Http\Resources\Training\ApplicationResource;
use App\Http\Resources\Training\TrainingProgramResource;
use App\Models\Absence;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\VacationRequest;
use App\Services\Attendance\AttendanceLists;
use App\Services\Certificate\CertificateIssuanceRoster;
use App\Services\Training\ApplicationService;
use App\Services\Training\EnglishScoreWorkbook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class HistoricalRecordsController extends Controller
{
    public function overview(Request $request, TrainingProgram $program, CertificateIssuanceRoster $roster): JsonResponse
    {
        $this->ensureHistorical($program);

        return $this->response([
            'program' => TrainingProgramResource::make($program)->resolve($request),
            'survey_count' => $this->records($program, 'surveys')->count(),
            'application_questions_count' => $program->applicationForm()->withCount('questions')->first()?->questions_count ?? 0,
            'can_issue_certificates' => Gate::forUser($request->user())->allows('manage', Certificate::class)
                && $roster->hasIssuanceActions($program),
            'applicants' => $program->applications()->count(),
            'trainees' => $program->enrollments()->count(),
            'english_recorded' => $program->applications()->whereNotNull('english_test_score')->count(),
            'english_missing' => $program->applications()->whereNull('english_test_score')->count(),
        ]);
    }

    public function applicationForm(Request $request, TrainingProgram $program): JsonResponse
    {
        $this->ensureHistorical($program);
        $form = $program->applicationForm()->with('questions.options')->first();

        return $this->response([
            'form' => $form ? ApplicationFormResource::make($form)->resolve($request) : null,
            'published_at' => $form?->published_at?->toIso8601String(),
        ]);
    }

    public function index(Request $request, TrainingProgram $program, string $kind): JsonResponse
    {
        $this->ensureHistorical($program);
        $filter = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:32'],
            'page' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'gpa_eligibility' => ['nullable', 'in:eligible,not_eligible'],
            'employability' => ['nullable', 'in:all,yes,no,unspecified'],
            'english_eligibility' => ['nullable', 'in:eligible,not_eligible,pending'],
            'city' => ['nullable', 'string', 'max:100'],
            'field_of_study' => ['nullable', 'string', 'max:100'],
            'year_of_study' => ['nullable', 'string', 'max:100'],
        ]);
        $query = $this->records($program, $kind);
        if (($search = trim($filter['search'] ?? '')) !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
            $this->search($query, $kind, $like);
        }
        if (isset($filter['status'])) {
            $this->filterStatus($query, $kind, $filter['status']);
        }

        if ($kind === 'evaluations') {
            $query->employability($filter['employability'] ?? null);
        }
        if ($kind === 'applicants') {
            $query->filter(collect($filter)->only(['gpa_eligibility', 'english_eligibility', 'city', 'field_of_study', 'year_of_study'])->all());
        }
        if (isset($filter['date'])) {
            if ($kind === 'absences') {
                $query->whereDate('date', $filter['date']);
            } elseif ($kind === 'leave') {
                $query->whereDate('start_date', '<=', $filter['date'])->whereDate('end_date', '>=', $filter['date']);
            }
        }

        $dateColumn = match ($kind) {
            'interviews' => 'time',
            'absences' => 'date',
            'leave' => 'start_date',
            'certificates' => 'issue_date',
            default => 'created_at',
        };

        $fields = match ($kind) {
            'applicants' => ['name' => 'full_name', 'email' => 'email', 'status' => 'status',
                'gpa' => 'gpa', 'english_test_score' => 'english_test_score'],
            'trainees' => TableSort::TRAINEES,
            'attendance' => ['name' => 'user_name', 'status' => 'status', 'total_absences' => 'total_absences',
                'excused_absences' => 'excused_absences', 'unexcused_absences' => 'unexcused_absences', 'approved_leaves' => 'approved_leaves'],
            'interviews' => ['name' => 'applicant', 'status' => 'interview_status', 'evaluation' => 'evaluation', 'location' => 'location'],
            'absences' => ['trainee_name' => 'trainee_name', 'classification' => 'is_excused', 'reason' => 'reason'],
            'leave' => ['trainee' => 'trainee_name', 'status' => 'status', 'end_date' => 'end_date', 'reason' => 'reason'],
            'evaluations' => ['name' => 'trainee_name', 'score' => 'score', 'overall_rating' => 'overall_rating',
                'potential_for_hiring' => 'potential_for_hiring'],
            'announcements' => ['name' => 'title', 'publisher' => 'publisher', 'audience_count' => 'audiences_count'],
            'surveys' => ['name' => 'title', 'status' => 'status'],
            'certificates' => ['name' => 'certificate_name', 'number' => 'number', 'status' => 'state'],
            'certificate-events' => ['trainee_id' => 'trainee_id', 'certificate_id' => 'certificate_id', 'status' => 'action', 'reason' => 'reason'],
        };

        return $this->response(TableSort::apply($request, $query, ['date' => $dateColumn] + $fields, $dateColumn)
            ->paginate(20)->through(fn (Model $row) => $this->summary($request, $kind, $row)));
    }

    public function show(Request $request, TrainingProgram $program, string $kind, int $record): JsonResponse
    {
        $this->ensureHistorical($program);
        $row = AccessDenial::scopedLookup('historical_record', fn () => $this->records($program, $kind)->findOrFail($record));

        $details = match ($kind) {
            'applicants' => $this->application($request, $row),
            'trainees', 'attendance' => [
                'email' => $row->user?->email,
                'phone_number' => $row->user?->phone_number,
                'department' => $row->department?->name,
                'supervisor' => $row->trainer?->user?->name,
                'application_id' => $row->application_id,
            ],
            'interviews' => [
                'feedback' => $row->evaluation_feedback,
                'interview_note' => $row->interview_note,
                'participants' => $row->evaluationContext(),
                'map_url' => $row->googleMapsUrl(),
                'duration_minutes' => $row->durationMinutes(),
            ],
            'evaluations' => EvaluationResource::make($row->load([
                'criteria', 'trainer.user.roles', 'trainer.department', 'trainee.user.roles',
                'trainee.department', 'trainee.application.trainingProgram', 'latestAcceptedReevaluation',
            ]))->resolve($request),
            'announcements' => ['description' => $row->description],
            'certificates' => [
                'batch_id' => $row->certificate_batch_id,
                'attempts' => $row->generation_attempts,
                'failure' => $row->failure_code,
            ],
            default => [],
        };

        $type = match ($kind) {
            'applicants' => 'application', 'trainees' => 'trainee', 'attendance' => 'attendance_record',
            'interviews' => 'interview', 'evaluations' => 'evaluation', 'absences' => 'absence',
            'leave' => 'leave_request', default => null,
        };
        if ($type !== null) {
            app(SecurityAudit::class)->access('view', $type, $row->id, $program->id);
        }

        return $this->response(['data' => $this->summary($request, $kind, $row) + ['details' => $details]]);
    }

    public function attachment(Request $request, TrainingProgram $program, int $record, ApplicationAttachmentTypes $type, ApplicationService $applications): Response
    {
        $this->ensureHistorical($program);
        AccessDenial::scopedLookup('attachment', fn () => $program->applications()->findOrFail($record));

        return $applications->downloadApplicationAttachment($record, $type, $request->query('format') === 'json');
    }

    public function certificateFile(Request $request, TrainingProgram $program, int $record, string $action, CertificateController $files): Response
    {
        $this->ensureHistorical($program);
        $certificate = AccessDenial::scopedLookup('certificate', fn () => $program->certificates()->issued()->findOrFail($record));

        return $action === 'download' ? $files->download($request, $certificate) : $files->preview($request, $certificate);
    }

    public function englishScoreImports(Request $request, TrainingProgram $program, EnglishScoreImportController $imports): JsonResponse
    {
        $this->ensureHistorical($program);

        return $imports->index($request, historicalProgramId: $program->id);
    }

    public function englishScoreRows(Request $request, TrainingProgram $program, int $record, EnglishScoreImportController $imports): JsonResponse
    {
        $this->ensureHistorical($program);

        return $imports->rows($request, $record, $program->id);
    }

    public function englishScoreExceptions(Request $request, TrainingProgram $program, int $record, EnglishScoreImportController $imports, EnglishScoreWorkbook $workbook): Response
    {
        $this->ensureHistorical($program);

        return $imports->downloadExceptions($request, $record, $workbook, $program->id);
    }

    private function ensureHistorical(TrainingProgram $program): void
    {
        abort_unless(! $program->isDraft() && ($program->hasEnded() || $program->archived_at !== null), 404);
    }

    private function records(TrainingProgram $program, string $kind): Builder
    {
        $applications = $program->applications()->select('id');
        $trainees = Trainee::whereIn('application_id', $applications);
        $traineeIds = (clone $trainees)->select('id');

        return match ($kind) {
            'applicants' => $program->applications()->getQuery(),
            'trainees' => $trainees->with(['user', 'department', 'trainer.user']),
            'attendance' => AttendanceLists::withCounts($trainees->with(['user', 'department', 'trainer.user']))
                ->withCount(['vacationRequests as approved_leaves' => fn (Builder $query) => $query->where('status', VacationRequestStatus::ACCEPTED)]),
            'interviews' => Interview::whereIn('application_id', $applications)->with(['application', 'trainer.user', 'trainer.department']),
            'absences' => Absence::whereIn('trainee_id', $traineeIds)->withClassification()->with('trainee.user'),
            'leave' => VacationRequest::whereIn('trainee_id', $traineeIds)->where('status', VacationRequestStatus::ACCEPTED)->with('trainee.user'),
            'evaluations' => Evaluation::whereIn('trainee_id', $traineeIds)->with('trainee.user'),
            'announcements' => Announcement::where('training_program_id', $program->id)->with(['publisher', 'department'])->withCount('audiences'),
            'surveys' => Survey::where('training_program_id', $program->id),
            'certificates' => $program->certificates()->with('trainee.user')->getQuery(),
            'certificate-events' => CertificateEvent::where('training_program_id', $program->id),
            default => abort(404),
        };
    }

    private function search(Builder $query, string $kind, string $like): void
    {
        if (in_array($kind, ['trainees', 'attendance', 'interviews', 'absences', 'leave', 'evaluations', 'certificates'], true)) {
            [$relation, $name] = match ($kind) {
                'trainees', 'attendance' => ['user', 'name'],
                'interviews' => ['application', 'full_name'],
                default => ['trainee.user', 'name'],
            };
            $query->where(function (Builder $group) use ($relation, $name, $like, $kind) {
                $group->whereHas($relation, fn (Builder $person) => $person
                    ->whereRaw("LOWER($name) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]));
                if ($kind === 'certificates') {
                    $frozen = $group->getQuery()->getGrammar()->wrap('snapshot->trainee_name');
                    $group->orWhereRaw("LOWER(number) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER($frozen) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        } elseif ($kind === 'applicants') {
            $query->where(fn (Builder $person) => $person->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("phone_number LIKE ? ESCAPE '!'", [$like]));
        } elseif (in_array($kind, ['announcements', 'surveys'], true)) {
            $query->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like]);
        } elseif ($kind === 'certificate-events') {
            $query->whereRaw("LOWER(action) LIKE ? ESCAPE '!'", [$like]);
        }
    }

    private function filterStatus(Builder $query, string $kind, string $status): void
    {
        match ($kind) {
            'applicants', 'trainees', 'attendance', 'surveys' => $query->where('status', $status),
            'certificates' => $query->where('state', $status),
            'certificate-events' => $query->where('action', $status),
            'absences' => $query->classification($status === 'excused'),
            'interviews' => match ($status) {
                'cancelled' => $query->whereNotNull('cancelled_at'),
                'conducted' => $query->whereNull('cancelled_at')->whereNotNull('evaluation'),
                'scheduled' => $query->whereNull('cancelled_at')->whereNull('evaluation'),
                default => abort(422),
            },
            default => null,
        };
    }

    private function summary(Request $request, string $kind, Model $row): array
    {
        $date = match ($kind) {
            'interviews' => $row->time,
            'absences' => $row->date,
            'leave' => $row->start_date,
            'certificates' => $row->issue_date,
            default => $row->created_at,
        };

        return ['id' => $row->id, 'date' => $date?->toIso8601String()] + match ($kind) {
            'applicants' => [
                'name' => $row->full_name, 'email' => $row->email, 'status' => $row->status->value,
                'gpa' => $row->gpa, 'english_test_score' => $row->english_test_score,
            ],
            'trainees', 'attendance' => [
                'name' => $row->user?->name, 'email' => $row->user?->email, 'status' => $row->status->value,
                'department' => $row->department?->name, 'supervisor' => $row->trainer?->user?->name,
            ] + ($kind === 'attendance' ? AttendanceLists::counts($row) + ['approved_leaves' => (int) $row->approved_leaves] : []),
            'interviews' => [
                'name' => $row->application?->full_name, 'evaluation' => $row->evaluation,
                'status' => $row->cancelled_at ? 'cancelled' : ($row->evaluation !== null ? 'conducted' : 'scheduled'),
                'location' => $row->location, 'supervisor' => $row->trainer?->user?->name,
            ],
            'absences' => (new AbsenceResource($row))->resolve($request),
            'leave' => (new VacationRequestResource($row))->resolve($request),
            'evaluations' => ['name' => $row->trainee?->user?->name, 'score' => $row->score, 'overall_rating' => $row->overall_rating,
                'potential_for_hiring' => $row->potential_for_hiring],
            'announcements' => [
                'name' => $row->title, 'audience_count' => $row->audiences_count,
                'publisher' => $row->publisher?->name, 'department' => $row->department?->name,
                'survey_id' => $row->survey_id,
            ],
            'surveys' => ['name' => $row->title, 'status' => $row->status->value],
            'certificates' => [
                'name' => $row->snapshot['trainee_name'] ?? $row->trainee?->user?->name,
                'number' => $row->number, 'status' => $row->state->value,
            ],
            'certificate-events' => [
                'trainee_id' => $row->trainee_id, 'certificate_id' => $row->certificate_id,
                'status' => $row->action->value, 'reason' => $row->reason,
            ],
        };
    }

    private function application(Request $request, Application $row): array
    {
        Gate::forUser($request->user())->authorize('view', $row);
        $row->load(['assigns.trainer.user.roles', 'assigns.trainer.department', 'answers.question', 'answers.options']);

        return [
            'applicant' => ApplicationResource::make($row)->resolve($request),
            'attachments' => array_values(array_map(fn ($type) => $type->value,
                array_filter(ApplicationAttachmentTypes::cases(), fn ($type) => filled($row->{$type->value})))),
            'application_form_id' => $row->application_form_id,
            'answers' => ApplicationAnswerResource::collection(
                $row->answers->sortBy(fn ($answer) => [$answer->question->display_order, $answer->question->id])->values()
            )->resolve($request),
        ];
    }

    private function response(mixed $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
