<?php

namespace App\Http\Controllers\Survey;

use App\Services\Audit\SecurityAudit;
use App\Services\Training\ProgramWorkspace;
use App\Enums\SurveyStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Surveys\CloneSurveyRequest;
use App\Http\Requests\Surveys\SaveSurveyRequest;
use App\Models\Survey;
use App\Models\TrainingProgram;
use App\Services\Surveys\SurveyAnalytics;
use App\Services\Surveys\SurveyBuilder;
use App\Services\Surveys\SurveyLifecycle;
use App\Services\Surveys\SurveyRoster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class HrSurveyController extends Controller
{
    public function __construct(
        private readonly SurveyBuilder $builder,
        private readonly SurveyLifecycle $lifecycle,
        private readonly SurveyRoster $roster,
        private readonly SurveyAnalytics $analytics,
    ) {}

    public function index(Request $request, bool $current = false): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(SurveyStatus::class)],
            ...($current ? [] : ['training_program_id' => ['sometimes', 'integer', 'exists:training_programs,id']]),
        ]);

        $query = Survey::query()
            ->when($current, fn (Builder $query) => $this->scopeCurrentSurveys($query))
            ->when($current ? null : ProgramWorkspace::requestedId(), fn (Builder $query, $id) => $query->where('training_program_id', $id))
            ->when(
                isset($filters['status']),
                fn (Builder $query) => $query->where('status', $filters['status']),
                fn (Builder $query) => $query->where('status', '!=', SurveyStatus::ARCHIVED),
            );

        return $this->listResponse($query);
    }

    private function scopeCurrentSurveys(Builder $query): Builder
    {
        $programs = TrainingProgram::visible()->get();
        $training = $programs->filter(fn (TrainingProgram $program) => $this->roster->denial($program, false) === null);
        $completed = $programs->diff($training)
            ->filter(fn (TrainingProgram $program) => $this->roster->denial($program, true) === null);

        return $query->where(fn (Builder $programs) => $programs
            ->whereIn('training_program_id', $training->modelKeys())
            ->orWhere(fn (Builder $alumni) => $alumni->where('include_completed_trainees', true)
                ->whereIn('training_program_id', $completed->modelKeys())));
    }

    public function history(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', Rule::in(['all', 'same', 'other'])],
            'training_program_id' => ['required_if:scope,same,other', 'integer', 'exists:training_programs,id'],
        ]);

        return $this->listResponse($this->builder->history(
            isset($filters['training_program_id']) ? (int) $filters['training_program_id'] : null,
            $filters['scope'] ?? null,
        ));
    }

    public function historyPreview(Survey $survey): JsonResponse
    {
        abort_unless(in_array($survey->status, [SurveyStatus::CLOSED, SurveyStatus::ARCHIVED], true), 404);

        return $this->definition($survey);
    }

    private function listResponse(Builder $query): JsonResponse
    {
        $surveys = SurveyAnalytics::withCounts($query)
            ->with('trainingProgram')
            ->withCount('questions')
            ->latest('id')->paginate(config('card_pages.surveys'))->withQueryString()
            ->through(function (Survey $survey) {
                $survey->setAttribute('counts', SurveyAnalytics::counts($survey));

                return $survey;
            });

        return response()->json($surveys);
    }

    public function eligibleCount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'training_program_id' => ['required', 'integer', 'exists:training_programs,id'],
            'include_completed_trainees' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => [
            'eligible_count' => $this->roster->eligible(
                (int) $data['training_program_id'],
                $request->boolean('include_completed_trainees'),
            )->count(),
        ]]);
    }

    public function store(SaveSurveyRequest $request): JsonResponse
    {
        return $this->definition(
            $this->builder->create((int) $request->user()->id, $request->validated()),
            201,
        );
    }

    public function show(Survey $survey): JsonResponse
    {
        ProgramWorkspace::verifyOwner($survey->training_program_id);
        return $this->definition($survey);
    }

    public function update(SaveSurveyRequest $request, Survey $survey): JsonResponse
    {
        return $this->definition($this->builder->update($survey, $request->validated()));
    }

    public function clone(CloneSurveyRequest $request, Survey $survey): JsonResponse
    {
        return $this->definition(
            $this->builder->clone($survey, (int) $request->user()->id, $request->validated()),
            201,
        );
    }

    public function destroy(Survey $survey): Response
    {
        $this->builder->delete($survey);

        return response()->noContent();
    }

    public function publish(Request $request, Survey $survey): JsonResponse
    {
        $data = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'],
            'start_mode' => ['required', Rule::in(['now', 'scheduled', 'schedule'])],
            'opens_at' => ['required_if:start_mode,scheduled,schedule', 'nullable', 'date'],
            'closes_at' => ['nullable', 'date'],
        ]);

        return $this->definition($this->lifecycle->publish($survey->id, $data));
    }

    public function unpublish(Request $request, Survey $survey): JsonResponse
    {
        $data = $request->validate(['expected_revision' => ['required', 'integer', 'min:1']]);

        return $this->definition($this->lifecycle->unpublish($survey->id, (int) $data['expected_revision']));
    }

    public function deadline(Request $request, Survey $survey): JsonResponse
    {
        $data = $request->validate(['closes_at' => ['required', 'date']]);

        return $this->definition($this->lifecycle->extendDeadline($survey->id, $data['closes_at']));
    }

    public function close(Survey $survey): JsonResponse
    {
        return $this->definition($this->lifecycle->close($survey->id));
    }

    public function archive(Request $request, Survey $survey): JsonResponse
    {
        $data = $request->validate(['expected_revision' => ['sometimes', 'integer', 'min:1']]);

        return $this->definition($this->lifecycle->archive(
            $survey->id,
            isset($data['expected_revision']) ? (int) $data['expected_revision'] : null,
        ));
    }

    public function analytics(Request $request, Survey $survey): JsonResponse
    {
        ProgramWorkspace::verifyOwner($survey->training_program_id);
        $filters = $request->validate(['department_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json(['data' => $this->analytics->summary($survey, isset($filters['department_id']) ? (int) $filters['department_id'] : null)]);
    }

    public function responses(Request $request, Survey $survey): JsonResponse
    {
        ProgramWorkspace::verifyOwner($survey->training_program_id);
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $page = $this->analytics->responses(
            $survey,
            (int) ($data['per_page'] ?? 25),
            isset($data['department_id']) ? (int) $data['department_id'] : null,
        );
        app(SecurityAudit::class)->access('view', 'survey', $survey->id, $survey->training_program_id);

        return response()->json($page);
    }

    public function export(Request $request, Survey $survey): Response
    {
        ProgramWorkspace::verifyOwner($survey->training_program_id);
        $data = $request->validate([
            'format' => ['sometimes', Rule::in(['xlsx', 'csv'])],
            'department_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $response = $this->analytics->export(
            $survey,
            $data['format'] ?? 'xlsx',
            isset($data['department_id']) ? (int) $data['department_id'] : null,
        );
        app(SecurityAudit::class)->access('download', 'survey', $survey->id, $survey->training_program_id);

        return $response;
    }

    private function definition(Survey $survey, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->builder->definition($survey)], $status);
    }
}
