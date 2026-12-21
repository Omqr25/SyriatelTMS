<?php

namespace Tests\Feature;

use App\Jobs\AssessMatchingJob;
use App\Models\TrainingProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingReviewTest extends TestCase
{
    use MatchingReviewFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures();
    }

    public function test_queue_is_opt_in_and_filters_before_pagination_without_hiding_sibling_decisions(): void
    {
        $keywords = $this->position(['must_have_keywords' => ['Java', 'C']]);
        $major = $this->assess();
        $url = "$this->url/reviews/search";
        $this->getJson("$this->url/runs")->assertJsonPath('data.review_queue', false);
        $this->postJson($url)->assertNotFound();
        config(['services.matching.review_programs' => '0, '.$this->program->id]);
        $this->getJson("$this->url/runs")->assertJsonPath('data.review_queue', true);

        $filters = ['position_id' => $keywords->id, 'rule' => 'must_have_keywords', 'status' => 'open',
            'search' => 'invented degree', 'per_page' => 1];
        $first = $this->postJson($url, $filters)->assertOk()->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.counts.open_rules', 3)->assertJsonPath('data.counts.affected_applicants', 1)
            ->assertJsonPath('data.cases.0.applicant', $this->applicant->full_name)
            ->assertJsonPath('data.cases.0.position_title', 'Networks')
            ->assertDontSee('Invented Degree')->assertDontSee('private-extraction')->json('data.cases.0');
        $this->postJson($url, $filters + ['page' => 2])->assertJsonPath('data.cases.0.keyword_index', 1);
        $this->postJson("$this->url/reviews/{$first['id']}/decline", $this->body($first))
            ->assertOk()->assertJsonPath('data.case.review_reason', 'unverified_keyword');
        $this->postJson($url, $filters)->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.cases.0.pair_status', 'declined')->assertJsonPath('data.counts.open_rules', 1)
            ->assertJsonPath('data.counts.unresolved', 1);
        $this->postJson($url, ['search' => 'Networks', 'rule' => 'required_majors'])
            ->assertJsonPath('data.cases.0.id', $major['id']);
        $this->postJson($url, ['search' => '%'])->assertJsonPath('data.pagination.total', 0)
            ->assertJsonPath('data.counts.open_rules', 1);
        $this->postJson($url, ['status' => 'all'])->assertUnprocessable();
        config(['services.matching.review_programs' => '']);
        $this->getJson("$this->url/reviews/{$major['id']}")->assertNotFound();
        $this->postJson("$this->url/reviews/{$major['id']}/approve", $this->body($major))->assertNotFound();
        $this->assertDatabaseCount('matching_decisions', 1);
        config(['services.matching.review_programs' => (string) $this->program->id]);
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api');
        $this->postJson($url)->assertForbidden()->assertDontSee($this->applicant->full_name);
    }

    public function test_all_pairs_reconcile_and_decisions_do_not_assign_or_change_admission(): void
    {
        $this->position([]);
        $this->position(['min_gpa' => 80, 'required_majors' => ['AI']]);
        $this->position(['must_have_keywords' => ['Java', 'C']]);
        $case = $this->assess();
        Http::assertSent(fn ($request) => $request['policy_version'] === 'shadow-v2'
            && $request['registry_version'] === 'test-v1' && count($request['positions']) === 4
            && ! isset($request['candidates'][0]['metadata']['full_name']));
        $this->assertDatabaseCount('matching_pairs', 4);
        $failure = DB::table('matching_pairs')->where('state', 'ineligible')->sole();
        $this->assertSame('min_gpa', $failure->primary_reason);
        $this->assertCount(2, json_decode($failure->rules));
        $this->getJson("$this->url/reviews?per_page=1")->assertOk()->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.counts.pairs', 4)->assertJsonPath('data.counts.eligible', 1)
            ->assertJsonPath('data.counts.ineligible', 1)->assertJsonPath('data.counts.unresolved', 2)
            ->assertJsonPath('data.counts.affected_applicants', 1)->assertJsonPath('data.counts.open_rules', 3);
        $path = "$this->url/reviews/{$case['id']}";
        $this->getJson($path)->assertOk()->assertJsonPath('data.evidence.declared', 'Invented Degree')
            ->assertJsonPath('data.evidence.required', ['AI'])->assertDontSee('private-extraction')
            ->assertDontSee($this->applicant->email)->assertDontSee('cv_embeddings');
        $body = $this->body($case);
        $this->postJson("$path/approve", $body + ['state' => 'eligible'])->assertUnprocessable();
        $this->postJson("$path/approve", [...$body, 'reason' => ' '])->assertUnprocessable();
        $this->postJson("$path/approve", $body)->assertOk()->assertJsonPath('data.state', 'eligible');
        $this->postJson("$path/approve", $body)->assertOk()->assertJsonCount(1, 'data.history');
        $this->postJson("$path/decline", $body)->assertConflict();
        $this->postJson("$path/reopen", [...$body, 'version' => 1])->assertOk()->assertJsonPath('data.state', 'needs_review');
        $this->postJson("$path/approve", $body)->assertConflict();
        $this->postJson("$path/decline", [...$body, 'version' => 2])->assertOk()
            ->assertJsonPath('data.state', 'ineligible')->assertJsonPath('data.primary_reason', 'required_majors')
            ->assertJsonPath('data.history.0.actor_id', $this->hr->id)->assertJsonCount(3, 'data.history');
        $keywords = $this->getJson("$this->url/reviews?page=2&per_page=1")->assertOk()
            ->assertJsonPath('data.cases.0.keyword_index', 0)->json('data.cases.0');
        $this->postJson("$this->url/reviews/{$keywords['id']}/approve", $this->body($keywords))
            ->assertOk()->assertJsonPath('data.state', 'needs_review');
        $second = $this->getJson("$this->url/reviews?page=3&per_page=1")->assertOk()
            ->assertJsonPath('data.cases.0.keyword_index', 1)->json('data.cases.0');
        $this->postJson("$this->url/reviews/{$second['id']}/approve", $this->body($second))
            ->assertOk()->assertJsonPath('data.state', 'eligible');
        $this->getJson("$this->url/reviews")->assertJsonPath('data.counts.approved', 1)
            ->assertJsonPath('data.counts.declined', 1)->assertJsonPath('data.counts.unresolved', 0);
        $this->assertDatabaseCount('allocation_locks', 0);
        $this->assertDatabaseCount('allocation_runs', 0);
        $this->assertSame('pending', $this->applicant->refresh()->status->value);
        $this->assertStringNotContainsString('private-extraction', DB::table('matching_decisions')->get()->toJson());
    }

    public function test_refresh_preserves_only_current_fingerprints_and_immutable_history(): void
    {
        $other = $this->position([]);
        $case = $this->assess();
        $path = "$this->url/reviews/{$case['id']}";
        $this->postJson("$path/approve", $this->body($case))->assertOk();
        $other->update(['constraints' => ['required_majors' => ['ML']]]);
        $this->ready($other);
        $this->runBatch();
        $this->getJson($path)->assertOk()->assertJsonPath('data.case.status', 'approved')
            ->assertJsonPath('data.history.0.pair_id', $case['pair_id']);
        $this->position->update(['constraints' => ['required_majors' => ['IT']]]);
        $this->ready($this->position);
        $this->postJson("$path/reopen", [...$this->body($case), 'version' => 1])->assertConflict();
        $this->runBatch();
        $this->getJson($path)->assertConflict();
        $this->getJson("$this->url/reviews")->assertJsonPath('data.counts.approved', 0)
            ->assertJsonPath('data.counts.open_rules', 2);
        $this->position->update(['constraints' => ['required_majors' => ['AI']]]);
        $this->ready($this->position);
        $this->runBatch();
        $this->getJson($path)->assertConflict();
        $this->assertDatabaseCount('matching_decisions', 1);
        $this->assertDatabaseCount('matching_pairs', 8);
        $this->assertDatabaseHas('matching_pairs', ['id' => $case['pair_id'], 'state' => 'needs_review']);
    }

    public function test_declared_data_extraction_and_pins_invalidate_stale_requests(): void
    {
        $case = $this->assess();
        foreach ([
            ['academic_major' => 'Intelligent Systems Engineering'],
            ['cv_structured_data' => ['skills' => ['changed']]],
            ['cv_hash' => str_repeat('a', 64)],
            ['matching_revision' => (string) Str::uuid()],
        ] as $change) {
            $this->applicant->update($change);
            $this->postJson("$this->url/reviews/{$case['id']}/approve", $this->body($case))->assertConflict();
            $this->runBatch();
            $current = $this->getJson("$this->url/reviews")->assertOk()->json('data.cases.0');
            $this->assertNotSame($case['fingerprint'], $current['fingerprint']);
            $case = $current;
        }
        foreach (['policy_version', 'registry_version'] as $pin) {
            $latest = DB::table('matching_assessments')->latest('id')->first();
            DB::table('matching_assessments')->where('id', $latest->id)->update([$pin => 'changed']);
            $this->postJson("$this->url/reviews/{$case['id']}/approve", $this->body($case))->assertConflict();
            DB::table('matching_assessments')->where('id', $latest->id)->update([$pin => $latest->$pin]);
        }
        $this->assertDatabaseCount('matching_decisions', 0);
    }

    public function test_scope_role_lifecycle_and_rejection_are_checked_on_writes(): void
    {
        $case = $this->assess();
        $path = "$this->url/reviews/{$case['id']}";
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api');
        $this->getJson($path)->assertForbidden()->assertDontSee('Invented Degree');
        $this->postJson("$path/approve", $this->body($case))->assertForbidden();
        $this->postJson("$this->url/assessments")->assertForbidden();
        $this->actingAs($this->hr, 'api');
        $other = TrainingProgram::factory()->recruiting()->create();
        $this->postJson("/api/v1/training-programs/$other->id/matching/reviews/{$case['id']}/approve", $this->body($case))
            ->assertConflict();
        $this->postJson("$path/approve", $this->body($case), ['X-Training-Program' => $other->id])
            ->assertConflict()->assertJsonPath('data.reason', 'PROGRAM_CONTEXT_MISMATCH');
        $this->applicant->update(['status' => 'rejected']);
        $this->postJson("$path/decline", $this->body($case))->assertConflict();
        $this->program->forceFill(['archived_at' => now()])->save();
        $this->postJson("$path/approve", $this->body($case))->assertConflict()->assertJsonPath('data.reason', 'PROGRAM_ARCHIVED');
        $this->assertDatabaseCount('matching_decisions', 0);
        $this->assertDatabaseCount('matching_assessments', 1);
    }

    public function test_queue_and_worker_recheck_readiness_and_permissions(): void
    {
        $this->applicant->update(['extraction_status' => 'pending']);
        $this->postJson("$this->url/assessments")->assertConflict()->assertJsonPath('data.reason', 'applications_pending');
        $this->applicant->update(['extraction_status' => 'completed']);
        $id = $this->enqueue();
        $this->applicant->update(['extraction_status' => 'pending']);
        $this->runBatch($id);
        $this->getJson("$this->url/reviews")->assertConflict()->assertJsonPath('data.reason', 'applications_pending');
        $this->applicant->update(['extraction_status' => 'completed']);
        $this->position->forceFill(['embeddings' => []])->save();
        $this->postJson("$this->url/assessments")->assertConflict()->assertJsonPath('data.reason', 'positions_not_ready');
        $this->ready($this->position);
        $id = $this->enqueue();
        $this->hr->roles()->detach();
        $this->runBatch($id);
        $this->assertDatabaseHas('matching_assessments', ['id' => $id, 'error' => 'review_forbidden']);
        Http::assertNothingSent();
    }

    public function test_repeated_jobs_and_failure_cannot_replace_results_with_empty_success(): void
    {
        $this->getJson("$this->url/reviews")->assertConflict();
        $id = $this->enqueue();
        $this->assertSame($id, $this->enqueue());
        Queue::assertPushed(AssessMatchingJob::class, 1);
        $this->getJson("$this->url/reviews")->assertAccepted()->assertJsonMissingPath('data.counts');
        $pair = $this->pair($this->position);
        Http::fake([self::URL => Http::sequence()
            ->push(['pairs' => [$pair]])->push(['pairs' => []])
            ->push(['pairs' => [[...$pair, 'registry_version' => 'wrong']]])
            ->push(['pairs' => [[...$pair, 'rules' => []]]])
            ->push(['pairs' => [[...$pair, 'state' => 'eligible']]])
            ->push(['pairs' => [[...$pair, 'candidate_id' => 'foreign']]])
            ->push(['detail' => 'private-extraction'], 422)->push(['pairs' => [$pair]])]);
        $this->runBatch($id);
        $this->runBatch($id);
        Http::assertSentCount(1);
        $case = $this->getJson("$this->url/reviews")->assertOk()->json('data.cases.0');
        for ($i = 0; $i < 6; $i++) {
            $this->runBatch();
            $this->getJson("$this->url/reviews")->assertConflict()
                ->assertJsonPath('data.reason', $i === 5 ? 'assessment_unavailable' : 'invalid_response')
                ->assertJsonMissingPath('data.cases')->assertDontSee('private-extraction');
        }
        $this->assertDatabaseCount('matching_pairs', 1);
        $this->runBatch();
        $this->getJson("$this->url/reviews")->assertOk()->assertJsonPath('data.cases.0.id', $case['id']);
        $this->assertDatabaseCount('matching_cases', 1);
        $this->assertDatabaseCount('matching_pairs', 2);
    }

    public function test_network_race_discards_the_whole_batch_and_disabled_switch_retains_history(): void
    {
        $level = DB::transactionLevel();
        Http::fake([self::URL => function () use ($level) {
            $this->assertSame($level, DB::transactionLevel());
            $this->applicant->update(['technical_skills' => 'Java']);

            return Http::response(['pairs' => [$this->pair($this->position)]]);
        }]);
        $this->runBatch();
        $this->getJson("$this->url/reviews")->assertConflict()->assertJsonPath('data.reason', 'review_stale');
        $this->assertDatabaseCount('matching_pairs', 0);
        $this->assertDatabaseCount('matching_cases', 0);
        config(['services.matching.shadow_enabled' => false]);
        $this->postJson("$this->url/assessments", [], ['Accept-Language' => 'ar'])
            ->assertNotFound()->assertJsonPath('message', __('matching.matching_disabled', locale: 'ar'));
        $this->assertDatabaseCount('matching_assessments', 1);
    }

    public function test_decline_precedes_a_second_open_rule_and_reopening_restores_both(): void
    {
        $this->position->update(['constraints' => ['required_majors' => ['AI'], 'must_have_keywords' => ['Java']]]);
        $this->ready($this->position);
        $case = $this->assess();
        $path = "$this->url/reviews/{$case['id']}";
        $this->postJson("$path/approve", [...$this->body($case), 'fingerprint' => str_repeat('0', 64)])
            ->assertConflict();
        $this->postJson("$path/decline", $this->body($case))->assertOk()
            ->assertJsonPath('data.state', 'ineligible')->assertJsonPath('data.primary_reason', 'required_majors')
            ->assertJsonPath('data.rules.1.state', 'needs_review');
        $this->getJson("$this->url/reviews")->assertJsonPath('data.counts.review_pairs', 1)
            ->assertJsonPath('data.counts.declined', 1)->assertJsonPath('data.counts.open_rules', 0);
        $this->postJson("$path/reopen", [...$this->body($case), 'version' => 1])->assertOk();
        $this->getJson("$this->url/reviews")->assertJsonPath('data.counts.unresolved', 1)
            ->assertJsonPath('data.counts.open_rules', 2);
        config(['services.matching.shadow_enabled' => false]);
        $this->postJson("$path/approve", [...$this->body($case), 'version' => 2])->assertNotFound();
        $this->assertDatabaseCount('matching_decisions', 2);
    }

    public function test_duplicate_pairs_are_rejected_and_valid_empty_queue_is_explicit(): void
    {
        $second = $this->position([]);
        $pair = $this->pair($second);
        Http::fake([self::URL => Http::sequence()->push(['pairs' => [$pair, $pair]])->push(['pairs' => [$pair]])]);
        $this->runBatch();
        $this->getJson("$this->url/reviews")->assertConflict()->assertJsonPath('data.reason', 'invalid_response');
        $this->assertDatabaseCount('matching_pairs', 0);
        $this->position->delete();
        $this->runBatch();
        $this->getJson("$this->url/reviews")->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.counts.eligible', 1)->assertJsonPath('data.counts.review_pairs', 0)
            ->assertJsonCount(0, 'data.cases');
    }
}
