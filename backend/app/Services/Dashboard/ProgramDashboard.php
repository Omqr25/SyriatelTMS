<?php

namespace App\Services\Dashboard;

use App\Enums\ApplicationStatus;
use App\Enums\CertificateState;
use App\Enums\SurveyParticipationStatus;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProgramDashboard
{
    private const ACCEPTED = ['accepted', 'active', 'completed', 'fired'];

    public function overview(Request $request): array
    {
        $filter = $request->validate([
            'year' => ['nullable', 'integer', 'between:1900,9998'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'phase' => ['nullable', Rule::in(['upcoming', 'registration_open', 'registration_closed', 'in_progress', 'completed'])],
        ]);
        $today = today(TrainingProgram::TIMEZONE)->toDateString();
        $programs = TrainingProgram::whereNull('drafted_at')
            ->when($filter['year'] ?? null, fn ($query, $year) => $query->whereBetween('start_date', ["$year-01-01", "$year-12-31"]))
            ->when($filter['from'] ?? null, fn ($query, $date) => $query->where('start_date', '>=', $date))
            ->when($filter['to'] ?? null, fn ($query, $date) => $query->where('start_date', '<=', $date))
            ->when($filter['phase'] ?? null, fn ($query, $phase) => $this->filterPhase($query, $phase, $today));

        $cohorts = (clone $programs)->get(['id', 'start_date', 'end_date', 'application_start_date', 'application_end_date', 'completed_on', 'archived_at']);
        $completed = (clone $programs)->where(fn ($query) => $this->filterPhase($query, 'completed', $today))->select('id');
        $enrollments = Trainee::whereHas('application', fn ($query) => $query->whereIn('training_program_id', $completed));
        $applications = Application::whereIn('training_program_id', (clone $programs)->select('id'));
        $month = 'SUBSTR(created_at, 1, 7)';

        return [
            'statistics' => $this->metrics($programs) + [
                'programs' => $cohorts->count(),
                'upcoming' => $cohorts->filter(fn ($program) => $program->lifecyclePhase()->value === 'upcoming')->count(),
                'in_progress' => $cohorts->filter(fn ($program) => $program->lifecyclePhase()->value === 'in_progress')->count(),
                'completed_programs' => $cohorts->filter(fn ($program) => $program->hasEnded())->count(),
                'departments' => Department::count(),
                'supervisors' => Trainer::count(),
                'completion' => $this->rate((clone $enrollments)->where('status', TraineeStatus::COMPLETED)->count(), $enrollments->count()),
                'unique_applicants' => (clone $applications)->distinct()->count('national_id_number'),
            ],
            'programs' => (clone $programs)->withCount(['applications', 'enrollments', 'completedEnrollments'])
                ->orderByDesc('start_date')->orderByDesc('id')->paginate(10)->through(fn ($program) => [
                    'id' => $program->id,
                    'name' => $program->name,
                    'start_date' => $program->start_date->toDateString(),
                    'end_date' => $program->end_date->toDateString(),
                    'phase' => $program->lifecyclePhase()->value,
                    'archived' => $program->archived_at !== null,
                    'applicants' => $program->applications_count,
                    'enrollments' => $program->enrollments_count,
                    'completed' => $program->completed_enrollments_count,
                ]),
            'activity' => $cohorts->countBy(fn ($program) => $program->start_date->year)->sortKeys()
                ->map(fn ($count, $year) => ['year' => (string) $year, 'programs' => $count])->values(),
            'recruitment' => (clone $applications)->selectRaw("$month AS period, COUNT(*) AS applicants")
                ->selectRaw('SUM(CASE WHEN status IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS accepted', self::ACCEPTED)
                ->groupByRaw($month)->orderByDesc('period')->limit(36)->get()->reverse()->values(),
            'as_of' => now(TrainingProgram::TIMEZONE)->toIso8601String(),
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
        $metrics = $this->metrics(TrainingProgram::whereKey($program->id));
        $metrics['completion'] = $this->rate($metrics['completed_trainees'], $metrics['enrolled']);
        $published = $program->publishedApplicationForm()->exists();

        return [
            'program' => new TrainingProgramResource($program),
            'statistics' => $metrics,
            'readiness' => [
                'application_form_published' => $published,
                'positions' => $program->positions()->count(),
            ],
            'as_of' => now(TrainingProgram::TIMEZONE)->toIso8601String(),
        ];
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
            'issued' => Certificate::whereIn('training_program_id', $ids)->where('state', CertificateState::Issued)->count(),
            'survey_participation' => $this->rate(
                (clone $recipients)->where('participation_status', SurveyParticipationStatus::SUBMITTED)->count(),
                $recipients->count(),
            ),
            'evaluated' => (clone $evaluations)->count(),
            'average_evaluation' => $evaluations->avg('score'),
            'absence_days' => Absence::whereIn('trainee_id', $traineeIds)->where('is_canonical', true)->count(),
            'approved_leave' => VacationRequest::whereIn('trainee_id', $traineeIds)->where('status', 'accepted')->count(),
            'tasks' => Task::whereHas('milestone.program', fn ($query) => $query->whereIn('training_program_id', $ids))->count(),
            'announcements' => Announcement::whereIn('training_program_id', $ids)->count(),
            'surveys' => Survey::whereIn('training_program_id', $ids)->count(),
        ];
    }

    private function rate(int $numerator, int $denominator): array
    {
        return ['numerator' => $numerator, 'denominator' => $denominator, 'percent' => $denominator ? round(100 * $numerator / $denominator, 1) : null];
    }
}
