<?php

namespace Tests\Feature;

use App\Jobs\RunAllocationJob;
use App\Models\AllocationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingGenerationTest extends TestCase
{
    use MatchingReviewFixtures, RefreshDatabase;

    private string $runs;

    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures();
        config(['services.matching.review_programs' => (string) $this->program->id]);
        $this->runs = "$this->url/runs";
        $this->lock = "$this->url/locks/{$this->applicant->id}";
    }

    private function decision(array $case, string $action): array
    {
        return $this->postJson("$this->url/reviews/{$case['id']}/$action", $this->body($case))
            ->assertOk()->json('data.case');
    }

    private function queueRun(): int
    {
        return $this->postJson($this->runs)->assertAccepted()->json('data.id');
    }

    private function process(int $id): AllocationRun
    {
        app()->call([new RunAllocationJob($id), 'handle']);

        return AllocationRun::findOrFail($id);
    }

    private function solve(?callable $during = null, float $score = 0.8): void
    {
        Http::fake(['*/allocations/solve' => function (Request $request) use ($during, $score) {
            $this->assertSame('shadow-v2', $request['policy_version']);
            $this->assertSame('test-v1', $request['registry_version']);
            $this->assertCount(1, $request['reviewed_pairs']);
            $during && $during();
            $pair = ['candidate_id' => (string) $this->applicant->id, 'position_id' => (string) $this->position->id];

            return Http::response([
                'snapshot_version' => $request['snapshot_version'], 'solver_status' => 'OPTIMAL', 'model_version' => 'test-model',
                'assignments' => [[...$pair, 'score' => $score, 'score_breakdown' => $request['weights'],
                    'is_locked' => (bool) $request['locked_overrides'], 'alternatives' => [], 'review_reasons' => []]],
                'unassigned_candidates' => [], 'unfilled_positions' => [],
                'explanations' => [[...$pair, 'supporting_evidence' => [], 'missing_requirements' => []]],
            ]);
        }]);
    }

    public function test_missing_open_failed_and_disabled_assessments_never_allow_generation(): void
    {
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'assessment_required');
        $this->enqueue();
        $this->getJson($this->runs)->assertJsonPath('data.readiness.assessment.status', 'queued')
            ->assertJsonPath('data.readiness.assessment.unresolved', null);
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'assessment_pending');
        $case = $this->assess();
        $this->getJson($this->runs)->assertJsonPath('data.readiness.assessment.affected_applicants', 1)
            ->assertJsonPath('data.readiness.assessment.open_rules', 1)->assertJsonPath('data.readiness.assessment.unresolved', 1);
        $this->postJson($this->runs, ['defer' => true, 'approved' => true])
            ->assertConflict()->assertJsonPath('data.reason', 'reviews_pending');
        $this->putJson($this->lock, ['position_id' => $this->position->id])
            ->assertConflict()->assertJsonPath('data.reason', 'reviews_pending');
        $this->decision($case, 'approve');
        config(['services.matching.review_only' => true]);
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'generation_paused');
        $this->getJson("$this->url/reviews")->assertOk()->assertJsonPath('data.counts.approved', 1);
        config(['services.matching.review_only' => false, 'services.matching.review_programs' => null]);
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'generation_paused');
        config(['services.matching.review_programs' => (string) $this->program->id]);
        DB::table('matching_assessments')->update(['status' => 'failed', 'error' => 'assessment_unavailable']);
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'assessment_unavailable');
        $this->assertDatabaseCount('allocation_runs', 0);
    }

    private function changeRule(): void
    {
        $this->position->update(['constraints' => ['min_gpa' => 80]]);
        $this->ready($this->position);
    }

    public function test_changes_before_pickup_prevent_any_solve(): void
    {
        $this->decision($this->assess(), 'approve');
        $id = $this->queueRun();
        $this->changeRule();
        $this->assertSame('review_stale', $this->process($id)->error);
        $this->assertDatabaseCount('allocation_results', 0);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/solve'));
    }

    public static function changes(): array
    {
        return [['position'], ['application'], ['decision'], ['lock'], ['permissions'], ['pending'], ['registry']];
    }

    #[DataProvider('changes')]
    public function test_a_change_during_solve_rolls_back_completion(string $change): void
    {
        $case = $this->decision($this->assess(), 'approve');
        $this->solve(function () use ($change, $case) {
            match ($change) {
                'position' => $this->changeRule(),
                'application' => $this->applicant->update(['academic_major' => 'AI']),
                'decision' => $this->decision($case, 'reopen'),
                'lock' => DB::table('allocation_locks')->insert([
                    'program_id' => $this->program->id, 'application_id' => $this->applicant->id,
                    'position_id' => $this->position->id, 'locked_by' => $this->hr->id,
                ]),
                'permissions' => $this->hr->roles()->detach(),
                'pending' => $this->applicant->forceFill(['extraction_status' => 'pending'])->save(),
                'registry' => DB::table('matching_assessments')->update(['registry_version' => 'unrecognized']),
            };
        });
        $run = $this->process($this->queueRun());
        $this->assertSame('failed', $run->status);
        $this->assertContains($run->error, ['review_stale', 'run_stale', 'lock_stale', 'review_forbidden', 'applications_pending']);
        $this->assertDatabaseCount('allocation_results', 0);
    }

    public function test_declined_and_low_scoring_assignments_cannot_be_smuggled_in_by_the_solver(): void
    {
        $case = $this->decision($this->assess(), 'decline');
        $this->solve(score: 0.3);
        $this->assertSame('invalid_response', $this->process($this->queueRun())->error);
        $this->decision($this->decision($case, 'reopen'), 'approve');
        $this->assertSame('invalid_response', $this->process($this->queueRun())->error);
        $this->assertDatabaseCount('allocation_results', 0);
    }

    public function test_a_lock_added_and_removed_during_a_solve_still_invalidates_it(): void
    {
        $this->decision($this->assess(), 'approve');
        Http::fake(['*/allocations/check-lock' => fn ($request) => Http::response([
            'pair' => $request['reviewed_pair']['assessment'], 'model_version' => 'test-model',
            'failed_rules' => [], 'review_rules' => [], 'score' => 0.8,
        ])]);
        $this->solve(function () {
            $this->putJson($this->lock, ['position_id' => $this->position->id])->assertOk();
            $this->deleteJson($this->lock)->assertNoContent();
        });
        $this->assertSame('run_stale', $this->process($this->queueRun())->error);
        $this->assertDatabaseCount('allocation_results', 0);
    }

    public function test_a_confirmed_override_is_bound_to_the_review_and_survives_unlock_in_history(): void
    {
        $case = $this->decision($this->assess(), 'decline');
        Http::fake(['*/allocations/check-lock' => fn ($request) => Http::response([
            'pair' => $request['reviewed_pair']['assessment'], 'model_version' => 'test-model',
            'failed_rules' => ['required_majors'], 'review_rules' => [], 'score' => 0.8,
        ])]);
        $body = ['position_id' => $this->position->id];
        $token = $this->putJson($this->lock, $body)->assertConflict()->assertJsonPath('data.reason', 'override_required')
            ->json('data.confirmation');
        $this->putJson($this->lock, [...$body, 'confirmation' => $token])->assertUnprocessable();
        $body += ['confirmation' => $token, 'override_reason' => 'Approved test exception'];
        $this->actingAs($this->reviewer(), 'api')->putJson($this->lock, $body)->assertConflict();
        $this->actingAs($this->hr, 'api')->putJson($this->lock, $body)->assertOk();
        $this->solve();
        $run = $this->process($this->queueRun());
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->decision($this->decision($case, 'reopen'), 'decline');
        $this->postJson($this->runs)->assertConflict()->assertJsonPath('data.reason', 'lock_stale');
        $this->putJson($this->lock, $body)->assertConflict()->assertJsonPath('data.reason', 'override_required');
        $this->deleteJson($this->lock)->assertNoContent();
        $this->getJson("$this->runs/$run->id")->assertOk()->assertJsonPath('data.review_snapshot.locks.0.actor', $this->hr->id)
            ->assertJsonPath('data.review_snapshot.locks.0.reason', 'Approved test exception')
            ->assertJsonPath('data.results.0.eligibility.'.$this->position->id.'.rules.0.decision_id',
                DB::table('matching_decisions')->min('id'))
            ->assertDontSee('private-extraction');
        $this->assertDatabaseHas('security_audit_events', ['resource_type' => 'allocation_run', 'resource_id' => $run->id]);
        $this->assertDatabaseHas('security_audit_events', ['resource_type' => 'allocation_lock', 'action' => 'delete']);
        $this->assertNotNull($run->review_snapshot['locks'][0]['confirmed_at']);
        $this->assertSame('pending', $this->applicant->refresh()->status->value);
    }
}
