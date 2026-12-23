<?php

namespace Tests\Feature;

use App\Jobs\MatchApplicationJob;
use App\Jobs\ReconcileRecommendationsJob;
use App\Models\AllocationRun;
use App\Models\Application;
use App\Models\Position;
use App\Models\TrainingProgram;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\CandidateMetadata;
use App\Services\Matching\Recommendations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingRecommendationTest extends TestCase
{
    use MatchingReviewFixtures, RefreshDatabase;

    private const ENDPOINT = 'https://matching.test/api/v1/allocations/recommend';

    private string $details;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures();
        config(['services.matching.review_programs' => (string) $this->program->id]);
        $this->details = "$this->url/recommendations/{$this->applicant->id}";
    }

    private function job(): MatchApplicationJob
    {
        return new MatchApplicationJob($this->program->id, $this->applicant->id);
    }

    private function response(float $score = 0.8): array
    {
        $positions = $this->program->positions()->where('enabled', true)->get();

        return ['model_version' => 'test-model', 'pairs' => $positions->map(fn (Position $position) => [
            ...$this->pair($position), 'score' => $score,
            'score_breakdown' => array_fill_keys(array_keys(AllocationRun::SCORING_CONFIGURATION['weights']), $score),
        ])->all()];
    }

    private function runJob(?MatchApplicationJob $job = null): void
    {
        app()->call([$job ?? $this->job(), 'handle']);
    }

    public function test_position_ranking_is_current_scoped_and_hr_only(): void
    {
        $position = $this->position([]);
        $position->update(['required_skills' => ['JavaScript', 'Linux']]);
        $this->ready($position);
        $response = $this->response();
        $response['pairs'][1]['missing_required_indices'] = [1];
        Http::fake([self::ENDPOINT => Http::response($response)]);
        $this->runJob();
        $url = "$this->url/positions/$position->id/applicants";
        $other = TrainingProgram::factory()->recruiting()->create();
        Application::factory()->forProgram($this->program)->create(['extraction_status' => 'pending', 'status' => 'pending']);
        $this->getJson("/api/v1/training-programs/$other->id/matching/positions/$position->id/applicants")->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.applicants')->assertJsonPath('data.incomplete', 1)
            ->assertJsonPath('data.applicants.0.application_id', $this->applicant->id)
            ->assertJsonPath('data.applicants.0.explanation.missing_required', ['Linux'])
            ->assertJsonMissing(['private-extraction']);
        $this->getJson("$this->url/positions/{$this->position->id}/applicants")->assertJsonCount(0, 'data.applicants')
            ->assertJsonPath('data.needs_review', 1);
        $this->applicant->update(['technical_skills' => 'Linux']);
        $this->getJson($url)->assertJsonCount(0, 'data.applicants')->assertJsonPath('data.incomplete', 2)
            ->assertJsonPath('data.issues.stale', 1);
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api')->getJson($url)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_ranking_only_reports_an_empty_result_for_current_complete_scores(): void
    {
        $position = $this->position([]);
        $this->ready($position);
        $url = "$this->url/positions/$position->id/applicants";
        Http::fake([self::ENDPOINT => Http::response($this->response(0.44))]);
        $this->runJob();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.applicants')
            ->assertJsonPath('data.incomplete', 0)->assertJsonPath('data.needs_review', 0);
        $other = DB::table('matching_recommendations')->where('position_id', $this->position->id);
        foreach (['pending', 'failed', 'stale'] as $status) {
            $other->update(['status' => $status]);
            $this->getJson($url)->assertJsonPath("data.issues.$status", 1);
        }
        $other->update(['status' => 'completed', 'score_breakdown' => '{}']);
        $this->getJson($url)->assertJsonPath('data.issues.incomplete', 1);
        $other->delete();
        $this->getJson($url)->assertJsonPath('data.issues.incomplete', 1);
    }

    public function test_reconciliation_replaces_completed_scores_with_outdated_versions(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->response())]);
        $this->runJob();
        DB::table('matching_recommendations')->where('application_id', $this->applicant->id)
            ->update(['weights_version' => 'obsolete']);
        $this->getJson($this->details)->assertJsonPath('data.status', 'stale');
        Queue::fake();
        app(Recommendations::class)->reconcile($this->program->id);
        Queue::assertPushed(MatchApplicationJob::class, 1);
        $this->runJob();
        $this->getJson($this->details)->assertJsonPath('data.status', 'completed');
    }

    public function test_one_applicant_all_enabled_positions_and_no_admission_or_seat_side_effects(): void
    {
        $eligible = $this->position([]);
        $this->position(['min_gpa' => 80]);
        $disabled = $this->position([]);
        $disabled->forceFill(['enabled' => false])->save();
        $other = TrainingProgram::factory()->recruiting()->create();
        $other->positions()->create(['title' => 'Elsewhere', 'department_id' => $eligible->department_id, 'max_seats' => 1]);
        Application::factory()->forProgram($this->program)->create(['extraction_status' => 'pending']);
        $this->getJson($this->details)->assertOk()->assertJsonPath('data.status', 'pending');
        $original = $this->applicant->fresh()->getAttributes();
        Http::fake([self::ENDPOINT => Http::response($this->response())]);
        $this->runJob();
        $this->runJob();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'synthetic-key')
            && count($request['candidates']) === 1 && count($request['positions']) === 3
            && $request['weights'] == AllocationRun::SCORING_CONFIGURATION['weights']);
        $this->assertDatabaseCount('matching_recommendations', 3);
        $this->assertDatabaseHas('matching_recommendations', ['position_id' => $eligible->id,
            'weights_version' => 'hybrid-v1', 'status' => 'completed', 'eligibility' => 'eligible']);
        $this->getJson($this->details)->assertOk()->assertJsonCount(3, 'data.positions')
            ->assertJsonPath('data.positions.0.position_id', $eligible->id)
            ->assertJsonPath('data.positions.0.recommended', true)
            ->assertJsonPath('data.positions.0.explanation.strongest_similarity', 'skills_semantic')
            ->assertJsonPath('data.positions.1.eligibility', 'needs_review')
            ->assertJsonPath('data.positions.2.eligibility', 'ineligible')
            ->assertJsonPath('data.positions.2.recommended', false)
            ->assertJsonMissing(['private-extraction'])->assertJsonMissingPath('data.positions.0.vectors');
        $this->assertSame($original, $this->applicant->fresh()->getAttributes());
        $this->assertSame(1, $eligible->fresh()->max_seats);
        foreach (['allocation_runs', 'allocation_locks', 'application_assigns', 'matching_assessments'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_missing_work_and_interrupted_requests_are_recovered_and_stale_inputs_never_publish(): void
    {
        Queue::fake();
        $service = app(Recommendations::class);
        $service->reconcile($this->program->id);
        Queue::assertPushed(MatchApplicationJob::class, 1);
        $old = $this->job();
        $first = $service->claim($old);
        $this->travel(21)->minutes();
        $next = $this->job();
        $second = $service->claim($next);
        $this->assertSame($first->fingerprint, $second->fingerprint);
        $service->complete($old, $first->fingerprint, $first->results($this->response()));
        $old->failed(null);
        $this->assertDatabaseHas('matching_recommendations', ['status' => 'pending', 'generation' => $next->generation]);
        $this->applicant->update(['gpa' => 80]);
        $service->complete($next, $second->fingerprint, $second->results($this->response()));
        $this->assertDatabaseMissing('matching_recommendations', ['status' => 'completed']);
    }

    public function test_program_terminology_revision_and_threshold_are_part_of_recommendations(): void
    {
        $this->position([]);
        $snapshot = json_encode(['concepts' => []]);
        $revision = substr(hash('sha256', $snapshot), 0, 32);
        Http::fake([self::ENDPOINT => function ($request) {
            $data = $this->response($request['registry_version'] === 'test-v1' ? 0.449 : 0.45);
            foreach ($data['pairs'] as &$pair) {
                $pair['registry_version'] = $request['registry_version'];
            }

            return Http::response($data);
        }]);
        $this->runJob();
        $this->getJson($this->details)->assertJsonPath('data.positions.1.recommended', false);
        DB::table('matching_terminology')->insert([
            'program_id' => $this->program->id, 'action' => 'import', 'base' => 'test-v1', 'revision' => $revision,
            'snapshot' => $snapshot, 'proposed_by' => $this->hr->id, 'reason' => 'Reviewed', 'created_at' => now(),
            'published_from' => 'test-v1', 'published_at' => now(),
        ]);
        $this->getJson($this->details)->assertJsonPath('data.status', 'stale');
        Queue::fake();
        app(Recommendations::class)->reconcile($this->program->id);
        Queue::assertPushed(MatchApplicationJob::class, 1);
        $this->runJob();
        $this->assertDatabaseHas('matching_recommendations', ['registry_version' => $revision]);
        $this->getJson($this->details)->assertJsonPath('data.positions.0.recommended', true);
    }

    public function test_out_of_order_success_and_failure_cannot_replace_newer_generation(): void
    {
        $old = $this->job();
        $service = app(Recommendations::class);
        $snapshot = $service->claim($old);
        $this->assertNull($service->claim($this->job()));
        $this->applicant->update(['gpa' => 90]);
        Queue::assertPushed(MatchApplicationJob::class);
        $this->getJson($this->details)->assertJsonPath('data.status', 'stale')->assertJsonMissingPath('data.positions');
        Http::fake([self::ENDPOINT => Http::response($this->response(0.7))]);
        $this->runJob();
        $service->complete($old, $snapshot->fingerprint, $snapshot->results($this->response(0.9)));
        $old->failed(null);
        $this->assertDatabaseHas('matching_recommendations', ['status' => 'completed', 'score' => 0.7]);
    }

    public function test_invalid_results_retry_fail_safely_and_reconcile_after_cooldown(): void
    {
        $this->position([]);
        $bad = $this->response();
        $bad['pairs'][1]['score'] = 1.1;
        Http::fake([self::ENDPOINT => Http::sequence()->push($bad)->push($this->response())->push($this->response())]);
        $job = $this->job();
        try {
            $this->runJob($job);
            $this->fail('Invalid score accepted');
        } catch (AllocationProblem $error) {
            $this->assertSame('invalid_response', $error->reason);
        }
        $this->assertDatabaseMissing('matching_recommendations', ['status' => 'completed']);
        $this->runJob($job);
        $this->assertDatabaseHas('matching_recommendations', ['status' => 'completed']);
        $this->applicant->update(['technical_skills' => 'CSS']);
        $next = $this->job();
        app(Recommendations::class)->claim($next);
        $next->failed(null);
        $this->getJson($this->details)->assertJsonPath('data.status', 'failed')->assertJsonMissingPath('data.positions');
        Queue::fake();
        app(Recommendations::class)->reconcile($this->program->id);
        Queue::assertNotPushed(MatchApplicationJob::class);
        $this->travel(21)->minutes();
        app(Recommendations::class)->reconcile($this->program->id);
        Queue::assertPushed(MatchApplicationJob::class, 1);
        $this->runJob();
        $this->getJson($this->details)->assertJsonPath('data.status', 'completed');
    }

    public function test_seats_do_not_rescore_but_requirements_and_cv_revisions_do(): void
    {
        Http::fake([self::ENDPOINT => fn () => Http::response($this->response())]);
        $this->runJob();
        Queue::fake();
        $this->position->update(['max_seats' => 5]);
        app(Recommendations::class)->reconcile($this->program->id);
        Queue::assertNotPushed(MatchApplicationJob::class);
        Queue::assertNotPushed(ReconcileRecommendationsJob::class);
        $this->runJob();
        Http::assertSentCount(1);
        $this->position->update(['required_skills' => ['C++']]);
        $this->getJson($this->details)->assertJsonPath('data.status', 'stale');
        $this->ready($this->position);
        Queue::assertPushed(ReconcileRecommendationsJob::class);
        $this->runJob();
        $this->applicant->update(['cv_hash' => hash('sha256', 'second cv')]);
        $this->runJob();
        Http::assertSentCount(3);
        $this->position->forceFill(['enabled' => false])->save();
        $this->getJson($this->details)->assertJsonPath('data.status', 'empty');
        app(Recommendations::class)->reconcile($this->program->id);
        $this->assertDatabaseCount('matching_recommendations', 0);
    }

    public function test_formal_review_is_scoped_versioned_and_does_not_override_hard_failures(): void
    {
        $this->position(['min_gpa' => 80, 'required_majors' => ['AI']]);
        $case = $this->assess();
        Http::fake([self::ENDPOINT => fn () => Http::response($this->response())]);
        $this->runJob();
        $this->getJson($this->details)->assertOk()->assertJsonPath('data.review', 'current')
            ->assertJsonPath('data.positions.0.rules.0.case_id', $case['id'])
            ->assertJsonMissingPath('data.positions.1.rules.1.case_id');
        Queue::fake();
        $this->postJson("$this->url/reviews/{$case['id']}/approve", $this->body($case))->assertOk();
        Queue::assertPushed(MatchApplicationJob::class, 1);
        $this->getJson($this->details)->assertJsonPath('data.status', 'stale');
        $this->runJob();
        $this->getJson($this->details)->assertJsonPath('data.positions.0.eligibility', 'eligible')
            ->assertJsonPath('data.positions.1.eligibility', 'ineligible');
        $this->position->update(['min_seats' => 1]);
        $this->getJson($this->details)->assertJsonPath('data.review', 'required')
            ->assertJsonPath('data.positions.0.eligibility', 'needs_review');
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api')->getJson($this->details)->assertForbidden();
    }

    public function test_disabled_review_and_wrong_program_or_historical_work_fail_closed(): void
    {
        config(['services.matching.shadow_enabled' => false]);
        $this->applicant->update(['commitment' => null]);
        $this->applicant->update(['cv_vector_fingerprint' => CandidateMetadata::vectorFingerprint($this->applicant->fresh())]);
        $result = $this->response();
        $result['pairs'][0]['policy_version'] = 'shadow-v1';
        $result['pairs'][0]['registry_version'] = null;
        $result['pairs'][0]['rules'][0]['match_method'] = 'exact_term';
        Http::fake([self::ENDPOINT => Http::response($result)]);
        $other = TrainingProgram::factory()->recruiting()->create();
        $this->runJob(new MatchApplicationJob($other->id, $this->applicant->id));
        $this->getJson("/api/v1/training-programs/{$other->id}/matching/recommendations/{$this->applicant->id}")->assertNotFound();
        $this->runJob();
        Http::assertSent(fn ($r) => ! isset($r['registry_version']) && ! $r['refresh_vectors']
            && $r['candidates'][0]['metadata']['full_time_commitment'] === null);
        $this->getJson($this->details)->assertJsonPath('data.review', 'disabled');
        $this->applicant->update(['academic_major' => 'New Degree']);
        $this->runJob();
        Http::assertSent(fn ($r) => $r['refresh_vectors']);
        $this->program->forceFill(['archived_at' => now()])->save();
        $this->runJob();
        Http::assertSentCount(2);
        $this->getJson($this->details)->assertConflict();
    }
}
