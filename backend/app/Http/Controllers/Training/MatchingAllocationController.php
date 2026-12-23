<?php

namespace App\Http\Controllers\Training;

use App\Services\TableSort;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\AllocationRuns;
use App\Services\Matching\AllocationSnapshot;
use App\Services\Matching\MatchingAssessments;
use App\Services\MatchingServiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MatchingAllocationController extends Controller
{
    use ApiResponse;

    public function __construct(private AllocationRuns $allocations) {}

    public function index(TrainingProgram $program): JsonResponse
    {
        $runs = AllocationRun::forProgram($program->id)->latest('id')->get();
        $locks = AllocationLock::where('program_id', $program->id)
            ->with(['application:id,full_name', 'position:id,title'])->orderBy('application_id')->get();

        return $this->success([
            'enabled' => MatchingServiceClient::configured(),
            'review_queue' => MatchingAssessments::queueVisible($program->id),
            'readiness' => $this->allocations->readiness($program),
            'active_run_id' => $runs->first(fn (AllocationRun $run) => in_array($run->status, AllocationRun::IN_PROGRESS, true))?->id,
            'runs' => $runs->map($this->summary(...)),
            'locks' => $locks->map($this->lockData(...)),
        ]);
    }

    public function store(Request $request, TrainingProgram $program): JsonResponse
    {
        try {
            $run = $this->allocations->queue($program, $request->user()->id);
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }

        return $this->success($this->summary($run), __('matching.queued'), 202);
    }

    public function show(Request $request, TrainingProgram $program, int $run): JsonResponse
    {
        $run = AllocationRun::forProgram($program->id)->findOrFail($run);
        $results = TableSort::apply($request, $run->results()->getQuery(), [
            'applicant' => 'application_name', 'position' => 'position_title', 'score' => 'score', 'flags' => 'uncertainty_flag',
        ], 'id')->paginate(50);

        return $this->success([
            ...$this->summary($run),
            'stale' => $run->status === 'completed' && app(AllocationSnapshot::class)->stale($run, $run->scoring_configuration),
            'review_snapshot' => $run->review_snapshot,
            'scoring_configuration' => $run->scoring_configuration,
            'position_titles' => (object) $run->position_titles,
            'results' => $results->items(),
            'results_pagination' => [
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
            ],
        ]);
    }

    public function lock(Request $request, TrainingProgram $program, int $application): JsonResponse
    {
        $data = $request->validate([
            'position_id' => ['required', 'integer', 'min:1'],
            'confirmation' => ['nullable', 'string', 'size:64'],
            'override_reason' => ['required_with:confirmation', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $lock = $this->allocations->lock(
                $program, $application, (int) $data['position_id'], $request->user()->id,
                $data['confirmation'] ?? null, $data['override_reason'] ?? null,
            );
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }

        return $this->success($this->lockData($lock));
    }

    public function unlock(TrainingProgram $program, int $application): Response
    {
        $this->allocations->unlock($program, $application);

        return response()->noContent();
    }

    private function summary(AllocationRun $run): array
    {
        return [
            'id' => $run->id,
            'program_id' => $run->program_id,
            'status' => $run->status,
            'weights_version' => $run->weights_version,
            'model_version' => $run->model_version,
            'created_by' => $run->created_by,
            'created_at' => $run->created_at->toISOString(),
            'finished_at' => $run->finished_at?->toISOString(),
            'error' => $run->error,
            'solver_status' => $run->solver_status,
            'unfilled_positions' => $run->unfilled_positions ?? [],
            'counts' => $run->counts,
        ];
    }

    private function lockData(AllocationLock $lock): array
    {
        return [
            'application_id' => $lock->application_id,
            'created_at' => $lock->created_at,
            'application_name' => $lock->application->full_name,
            'position_id' => $lock->position_id,
            'position_title' => $lock->position->title,
            'override_reason' => $lock->override_reason,
        ];
    }

    private function problem(AllocationProblem $error): JsonResponse
    {
        return $this->error(__('matching.'.$error->reason), $error->status, ['reason' => $error->reason, ...$error->details]);
    }
}
