<?php

namespace App\Services\Dashboard;

use App\Enums\ApplicationStatus;
use App\Enums\CertificateState;
use App\Enums\SurveyParticipationStatus;
use App\Enums\TaskStatus;
use App\Enums\TrainingProgramPhase;
use App\Enums\TraineeStatus;
use App\Http\Resources\Training\TrainingProgramResource;
use App\Models\Absence;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Survey;
use App\Models\SurveyRecipient;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\VacationRequest;
use App\Services\Certificate\CertificateIssuanceRoster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProgramDashboard
{
    private const ACCEPTED = ['accepted', 'active', 'completed', 'fired'];

    private const REGISTER_PAGE_SIZE = 6;

    public function __construct(private CertificateIssuanceRoster $certificates) {}

    public function overview(Request $request, bool $executive = false): array
    {
        $filter = $request->validate([
            'year' => ['nullable', 'integer', 'between:1900,9998'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'phase' => ['nullable', Rule::in(['upcoming', 'registration_open', 'registration_closed', 'in_progress', 'completed'])],
            'timeline_page' => ['nullable', 'integer', 'min:1'],
            'register_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = today(TrainingProgram::TIMEZONE)->toDateString();
        $registerYear = (int) ($filter['year'] ?? substr($today, 0, 4));
        $nextYear = $registerYear + 1;
        $startingInYear = fn (Builder $query) => $query
            ->where('start_date', '>=', "$registerYear-01-01")
            ->where('start_date', '<', "$nextYear-01-01");
        $base = TrainingProgram::whereNull('drafted_at');
        if (isset($filter['program_id'])) {
            (clone $base)->findOrFail($filter['program_id'], ['id']);
        }
        $programs = (clone $base)
            ->when($filter['program_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when(isset($filter['year']), $startingInYear)
            ->when($filter['from'] ?? null, fn ($query, $date) => $query->where('start_date', '>=', $date))
            ->when($filter['to'] ?? null, fn ($query, $date) => $query->where('start_date', '<=', $date))
            ->when($filter['phase'] ?? null, fn ($query, $phase) => $this->filterPhase($query, $phase, $today));

        $completed = (clone $programs)->where(fn ($query) => $this->filterPhase($query, 'completed', $today))->select('id');
        $enrollments = Trainee::whereHas('application', fn ($query) => $query->whereIn('training_program_id', $completed));
        $applications = Application::whereIn('training_program_id', (clone $programs)->select('id'));
        $month = 'SUBSTR(created_at, 1, 7)';
        $year = 'SUBSTR(start_date, 1, 4)';
        $counts = (clone $programs)->withCount([
            'applications', 'enrollments', 'completedEnrollments',
            'enrollments as active_enrollments_count' => fn ($query) => $query->where('trainees.status', TraineeStatus::ACTIVE),
        ]);
        $timeline = (clone $counts)->orderBy('start_date')->orderBy('id');
        $departments = $executive ? $this->departments($programs, $today) : [];

        return [
            'statistics' => $this->metrics($programs) + [
                'programs' => (clone $programs)->count(),
                'upcoming' => $this->filterPhase(clone $programs, 'upcoming', $today)->count(),
                'in_progress' => $this->filterPhase(clone $programs, 'in_progress', $today)->count(),
                'completed_programs' => (clone $completed)->count(),
                'departments' => $executive ? count($departments) : Department::count(),
                'supervisors' => $executive ? null : Trainer::current()->count(),
                'completion' => $this->rate((clone $enrollments)->where('status', TraineeStatus::COMPLETED)->count(), $enrollments->count()),
                'unique_applicants' => (clone $applications)->distinct()->count('national_id_number'),
            ],
            'programs' => (clone $counts)->orderByDesc('start_date')->orderByDesc('id')->paginate(10)
                ->through(fn (TrainingProgram $program) => $this->timelineRow($program)),
            'timeline' => (clone $timeline)->paginate(20, ['*'], 'timeline_page')
                ->through(fn (TrainingProgram $program) => $this->timelineRow($program)),
            ...($executive ? [] : ['training_register' => [
                'year' => $registerYear,
                'programs' => $timeline
                    ->when(! isset($filter['year']), $startingInYear)
                    ->paginate(self::REGISTER_PAGE_SIZE, ['*'], 'register_page')
                    ->through(fn (TrainingProgram $program) => $this->timelineRow($program)),
            ]]),
            'years' => (clone $base)->selectRaw("DISTINCT $year AS training_year")->orderByDesc('training_year')->pluck('training_year'),
            'activity' => (clone $programs)->selectRaw("$year AS year, COUNT(*) AS programs")->groupByRaw($year)->orderBy('year')->toBase()->get(),
            'recruitment' => (clone $applications)->selectRaw("$month AS period, COUNT(*) AS applicants")
                ->selectRaw('SUM(CASE WHEN status IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS accepted', self::ACCEPTED)
                ->groupByRaw($month)->orderByDesc('period')->limit(36)->get()->reverse()->values(),
            'as_of' => now(TrainingProgram::TIMEZONE)->toIso8601String(),
            'today' => $today,
            ...($executive ? ['departments' => $departments] : []),
        ];
    }

    private function timelineRow(TrainingProgram $program, array $metrics = []): array
    {
        return [
            'id' => $program->id,
            'name' => $program->name,
            'registration_start' => $program->application_start_date->toDateString(),
            'registration_end' => $program->application_end_date->toDateString(),
            'start_date' => $program->start_date->toDateString(),
            'end_date' => $program->end_date->toDateString(),
            'completion_date' => $program->completionAt()->toDateString(),
            'phase' => $program->lifecyclePhase()->value,
            'archived' => $program->archived_at !== null,
            'applicants' => $metrics['applicants'] ?? $program->applications_count,
            'enrollments' => $metrics['enrolled'] ?? $program->enrollments_count,
            'active' => $metrics['active'] ?? $program->active_enrollments_count,
            'completed' => $metrics['completed_trainees'] ?? $program->completed_enrollments_count,
        ];
    }

    private function filterPhase(Builder $programs, string $phase, string $today): Builder
    {
        if ($phase === 'completed') {
            return $programs->where(fn ($query) => $query->whereNotNull('completed_on')->orWhere('end_date', '<', $today));
        }

        $programs->whereNull('completed_on')->where('end_date', '>=', $today);

        return match ($phase) {
            'upcoming' => $programs->where('start_date', '>', $today)->where('application_start_date', '>', $today),
            'registration_open' => $programs->where('start_date', '>', $today)->where('application_start_date', '<=', $today)->where('application_end_date', '>=', $today),
            'registration_closed' => $programs->where('application_end_date', '<', $today)->where('start_date', '>', $today),
            'in_progress' => $programs->where('start_date', '<=', $today),
        };
    }

    public function program(TrainingProgram $program): array
    {
        $scope = TrainingProgram::whereKey($program->id);
        $metrics = $this->metrics($scope);
        $metrics['completion'] = $this->rate($metrics['completed_trainees'], $metrics['enrolled']);
        $published = $program->publishedApplicationForm()->exists();

        return [
            'program' => new TrainingProgramResource($program),
            'statistics' => $metrics,
            'timeline' => $this->timelineRow($program, $metrics),
            'departments' => $this->departments($scope, today(TrainingProgram::TIMEZONE)->toDateString()),
            'certificates' => $this->certificates->statusCounts($program),
            'readiness' => [
                'application_form_published' => $published,
                'positions' => $program->positions()->where('enabled', true)->count(),
            ],
            'as_of' => now(TrainingProgram::TIMEZONE)->toIso8601String(),
            'today' => today(TrainingProgram::TIMEZONE)->toDateString(),
        ];
    }

    public function administrativeScope(?TrainingProgram $program): Builder
    {
        return $program ? TrainingProgram::whereKey($program->id) : TrainingProgram::whereNull('drafted_at');
    }

    public function administrative(?TrainingProgram $program): array
    {
        $now = now(TrainingProgram::TIMEZONE);
        $today = $now->toDateString();
        $scope = $this->administrativeScope($program);
        $statistics = $this->metrics($scope);
        $completed = $this->filterPhase(clone $scope, 'completed', $today)->select('id');
        $enrollments = Trainee::whereHas('application', fn ($query) => $query->whereIn('training_program_id', $completed));
        $statistics['completion'] = $this->rate((clone $enrollments)->where('status', TraineeStatus::COMPLETED)->count(), $enrollments->count());
        $phases = [];
        if (! $program) {
            foreach (TrainingProgramPhase::cases() as $phase) {
                $phases[$phase->value] = $this->filterPhase(clone $scope, $phase->value, $today)->count();
            }
        }

        return [
            'program' => $program ? new TrainingProgramResource($program) : null,
            'program_status' => $phases,
            'statistics' => $statistics,
            'timeline' => (clone $scope)->withCount([
                'applications', 'enrollments', 'completedEnrollments',
                'enrollments as active_enrollments_count' => fn ($query) => $query->where('trainees.status', TraineeStatus::ACTIVE),
            ])->orderBy('start_date')->orderBy('id')->paginate(20, ['*'], 'timeline_page')
                ->through(fn (TrainingProgram $row) => [
                    ...$this->timelineRow($row),
                    'draft' => $row->isDraft(),
                ]),
            'departments' => $this->departments($scope, $today),
            'certificates' => $program && ! $program->isDraft() ? $this->certificates->statusCounts($program) : null,
            'as_of' => $now->toIso8601String(),
            'today' => $today,
        ];
    }

    public function departments(Builder $programs, string $today, ?int $department = null, bool $bySupervisor = false): array
    {
        $rows = Trainee::query()->join('applications', 'applications.id', '=', 'trainees.application_id')
            ->join('training_programs', 'training_programs.id', '=', 'applications.training_program_id')
            ->whereIn('applications.training_program_id', (clone $programs)->select('id'));
        $bySupervisor = $bySupervisor || $department !== null;
        if (! $bySupervisor) {
            $key = 'trainees.department_id';
            $rows->leftJoin('departments', 'departments.id', '=', $key);
            $name = 'departments.name';
        } else {
            $key = 'trainees.trainer_id';
            $rows->when($department !== null, fn ($query) => $query->where('trainees.department_id', $department))
                ->leftJoin('trainers', 'trainers.id', '=', $key)->leftJoin('users', 'users.id', '=', 'trainers.user_id');
            $name = 'users.name';
        }

        return $rows->selectRaw("$key as id, $name as name, COUNT(*) as enrolled")
            ->selectRaw("SUM(CASE WHEN trainees.status = 'active' THEN 1 ELSE 0 END) as active")
            ->selectRaw("SUM(CASE WHEN trainees.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN trainees.status = 'fired' THEN 1 ELSE 0 END) as dismissed")
            ->selectRaw("SUM(CASE WHEN trainees.status = 'inactive' THEN 1 ELSE 0 END) as inactive")
            ->selectRaw('SUM(CASE WHEN training_programs.completed_on IS NOT NULL OR training_programs.end_date < ? THEN 1 ELSE 0 END) as finished', [$today])
            ->selectRaw("SUM(CASE WHEN trainees.status = 'completed' AND (training_programs.completed_on IS NOT NULL OR training_programs.end_date < ?) THEN 1 ELSE 0 END) as finished_completed", [$today])
            ->groupBy($key, $name)->orderBy($name)->orderBy($key)->toBase()->get()->map(fn ($row) => [
                'id' => $row->id, 'name' => $row->name, 'enrolled' => (int) $row->enrolled,
                'active' => (int) $row->active, 'completed' => (int) $row->completed, 'dismissed' => (int) $row->dismissed,
                'inactive' => (int) $row->inactive,
                'completion' => $this->rate((int) $row->finished_completed, (int) $row->finished),
            ])->all();
    }

    private function metrics(Builder $programs): array
    {
        $ids = (clone $programs)->select('id');
        $applications = Application::whereIn('training_program_id', $ids);
        $trainees = Trainee::whereHas('application', fn ($query) => $query->whereIn('training_program_id', $ids));
        $traineeIds = (clone $trainees)->select('id');
        $interviews = Interview::whereIn('application_id', (clone $applications)->select('id'))->whereNull('cancelled_at');
        $surveyIds = Survey::whereIn('training_program_id', $ids)->select('id');
        $evaluations = Evaluation::whereIn('trainee_id', $traineeIds)->whereNotNull('score');
        $recipients = SurveyRecipient::whereIn('survey_id', $surveyIds)
            ->where('participation_status', '<>', SurveyParticipationStatus::EXCLUDED);
        $traineeCounts = (clone $trainees)->selectRaw('status, count(*) as total')->groupBy('status')
            ->toBase()->get()->pluck('total', 'status');
        $applicantCounts = (clone $applications)->selectRaw('status, count(*) as total')->groupBy('status')
            ->toBase()->get()->pluck('total', 'status');
        $tasks = Task::whereHas('milestone.program', fn ($query) => $query->whereIn('training_program_id', $ids))
            ->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->get()->pluck('total', 'status');
        $eligible = (clone $trainees)->whereIn('status', [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED]);

        return [
            'applicants' => (int) $applicantCounts->sum(),
            'assigned' => (int) $applicantCounts->get(ApplicationStatus::ASSIGNED->value, 0),
            'qualified' => (int) $applicantCounts->get(ApplicationStatus::QUALIFIED->value, 0),
            'accepted' => (int) $applicantCounts->only(self::ACCEPTED)->sum(),
            'rejected' => (int) $applicantCounts->get(ApplicationStatus::REJECTED->value, 0),
            'scheduled' => (clone $interviews)->whereNull('evaluation')->count(),
            'conducted' => (clone $interviews)->whereNotNull('evaluation')->count(),
            'enrolled' => (int) $traineeCounts->sum(),
            'active' => (int) $traineeCounts->get(TraineeStatus::ACTIVE->value, 0),
            'completed_trainees' => (int) $traineeCounts->get(TraineeStatus::COMPLETED->value, 0),
            'dismissed' => (int) $traineeCounts->get(TraineeStatus::FIRED->value, 0),
            'inactive' => (int) $traineeCounts->get(TraineeStatus::INACTIVE->value, 0),
            'issued' => Certificate::whereIn('training_program_id', $ids)->where('state', CertificateState::Issued)->count(),
            'survey_participation' => $this->rate(
                (clone $recipients)->where('participation_status', SurveyParticipationStatus::SUBMITTED)->count(),
                $recipients->count(),
            ),
            'evaluated' => (clone $evaluations)->count(),
            'evaluation_coverage' => $this->rate((clone $eligible)->whereHas('evaluation', fn ($query) => $query->whereNotNull('score'))->count(), $eligible->count()),
            'average_evaluation' => $evaluations->avg('score'),
            'absence_days' => Absence::whereIn('trainee_id', $traineeIds)->where('is_canonical', true)->count(),
            'approved_leave' => VacationRequest::whereIn('trainee_id', $traineeIds)->where('status', 'accepted')->count(),
            'tasks' => (int) $tasks->sum(),
            'task_status' => $tasks->all(),
            'task_completion' => $this->rate((int) $tasks->get(TaskStatus::COMPLETED->value, 0), (int) $tasks->except([TaskStatus::CANCELLED->value, TaskStatus::DRAFT->value])->sum()),
            'announcements' => Announcement::whereIn('training_program_id', $ids)->count(),
            'surveys' => Survey::whereIn('training_program_id', $ids)->count(),
        ];
    }

    private function rate(int $numerator, int $denominator): array
    {
        return ['numerator' => $numerator, 'denominator' => $denominator, 'percent' => $denominator ? round(100 * $numerator / $denominator, 1) : null];
    }
}
