<?php

namespace Tests\Feature;

use App\Services\Matching\AssessmentBatch;
use App\Services\Matching\MatchingTerminology;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingTerminologyTest extends TestCase
{
    use MatchingReviewFixtures, RefreshDatabase;

    private string $path;

    private const ALIAS = ['action' => 'alias', 'base' => 'test-v1', 'concept' => 'major.ai',
        'aliases' => ['Novel Intelligence', 'ذكاء تجريبي'], 'reason' => 'Verified in synthetic catalog'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures();
        $this->path = "$this->url/terminology";
        config(['services.matching.review_programs' => (string) $this->program->id]);
        Http::fake([
            '*/allocations/registry' => function ($request) {
                $concepts = isset($request['registry_snapshot'])
                    ? json_decode($request['registry_snapshot'], true)['concepts']
                    : [['id' => 'major.ai', 'domain' => 'major', 'status' => 'approved', 'revision' => 1, 'aliases' => ['AI']]];
                if (in_array('ML', $concepts[0]['aliases'], true)) {
                    return Http::response(['error' => 'alias_collision']);
                }

                return Http::response(['registry_version' => $request['registry_version'], 'concepts' => $concepts]);
            },
            '*/allocations/registry/preview' => fn ($request) => Http::response([
                'previous_version' => $request['previous']['registry_version'],
                'pairs' => [['registry_version' => $request['registry_version'], 'score_changed' => false] + $this->pair($this->position)],
            ]),
            self::URL => fn ($request) => Http::response(['pairs' => [
                ['registry_version' => $request['registry_version']] + $this->pair($this->position),
            ]]),
        ]);
    }

    public function test_case_proposal_cannot_publish_or_resolve_the_pair_and_preview_expires(): void
    {
        $this->runBatch();
        $case = $this->getJson("$this->url/reviews")->json('data.cases.0');
        $proposal = self::ALIAS + ['case_id' => $case['id']] + $this->body($case);
        $this->postJson($this->path, ['concept' => 'skill.python'] + $proposal)->assertConflict();
        $this->postJson($this->path, ['aliases' => ['ML']] + $proposal)->assertConflict()->assertJsonPath('data.reason', 'alias_collision');
        $id = $this->postJson($this->path, $proposal)->assertOk()->json('data.id');
        $preview = ['action' => 'preview', 'proposal' => $id];
        $this->assertDatabaseCount('matching_decisions', 0);
        $this->assertSame('test-v1', MatchingTerminology::active()['registry_version']);
        $this->postJson($this->path, $preview)->assertForbidden();
        $other = $this->reviewer();
        config(['services.matching.publishers' => "$other->id,{$this->hr->id}"]);
        $this->postJson($this->path, $preview)->assertForbidden()->assertJsonPath('data.reason', 'second_reviewer');
        $this->actingAs($other, 'api');
        $token = $this->postJson($this->path, $preview)->assertOk()->assertJsonPath('data.affected', 0)->json('data.confirmation');
        $this->postJson("$this->url/reviews/{$case['id']}/decline", $this->body($case))->assertOk();
        $publish = ['action' => 'publish', 'confirmation' => $token] + $preview;
        $this->postJson($this->path, $publish)->assertConflict();
        $fresh = $this->postJson($this->path, $preview)->assertOk()->assertJsonPath('data.removed', 1)->json('data.confirmation');
        $this->postJson($this->path, ['confirmation' => $fresh] + $publish)->assertOk()->assertJsonPath('data.queued', 1);
        $this->postJson($this->path, $publish)->assertConflict();
        $this->postJson($this->path, self::ALIAS)->assertConflict();
        $this->assertDatabaseHas('security_audit_events', ['resource_type' => 'matching_terminology', 'action' => 'decide', 'actor_id' => $other->id]);
        $this->assertDatabaseHas('matching_terminology', ['approved_by' => $other->id, 'proposed_by' => $this->hr->id, 'published_from' => 'test-v1']);
        $this->runBatch(DB::table('matching_assessments')->max('id'));
        $this->getJson("$this->url/reviews")->assertOk()->assertJsonPath('data.cases.0.status', 'open');
        $this->assertDatabaseCount('matching_decisions', 1);
    }

    public function test_position_exception_is_exact_revocable_and_bound_to_position_revision(): void
    {
        $this->runBatch();
        $case = $this->getJson("$this->url/reviews")->json('data.cases.0');
        $request = ['action' => 'exception', 'case_id' => $case['id']] + $this->body($case);
        $this->postJson($this->path, ['fingerprint' => str_repeat('f', 64)] + $request)->assertConflict();
        $assessment = $this->postJson($this->path, $request)->assertOk()->json('data.assessment_id');
        $batch = fn () => (new AssessmentBatch($this->program))->payload()['positions'][0];
        $this->assertSame(['Invented Degree'], $batch()['accepted_majors']);
        $this->assertDatabaseCount('matching_terminology', 0);
        $this->runBatch($assessment);
        $id = $this->getJson($this->path)->assertOk()->json('data.exceptions.0.id');
        $this->position->forceFill(['constraints' => ['required_majors' => ['ML']]])->save();
        $this->ready($this->position);
        $this->assertArrayNotHasKey('accepted_majors', $batch());
        $this->postJson($this->path, ['action' => 'revoke', 'exception_id' => $id, 'reason' => 'Rule changed'])->assertOk();
        $this->assertDatabaseHas('matching_major_exceptions', ['id' => $id, 'revoked_by' => $this->hr->id]);
    }

    public function test_import_retirement_restore_and_mixed_worker_revision(): void
    {
        $publisher = $this->reviewer();
        config(['services.matching.publishers' => (string) $publisher->id]);
        $seed = $this->getJson($this->path)->json('data.concepts');
        $base = 'test-v1';
        foreach ([['action' => 'retire', 'concept' => 'major.ai', 'alias' => 'AI'],
            ['action' => 'import', 'concepts' => $seed], ['action' => 'restore', 'source' => null]] as $change) {
            if ($change['action'] === 'restore') {
                $change['source'] = $retired;
            }
            $this->actingAs($this->hr, 'api');
            $id = $this->postJson($this->path, $change + ['base' => $base, 'reason' => 'Reviewed'])->assertOk()->json('data.id');
            $this->actingAs($publisher, 'api');
            $token = $this->postJson($this->path, ['action' => 'preview', 'proposal' => $id])->assertOk()->json('data.confirmation');
            $base = $this->postJson($this->path, ['action' => 'publish', 'proposal' => $id, 'confirmation' => $token])->assertOk()->json('data.registry_version');
            if ($change['action'] === 'retire') {
                $retired = $base;
            }
        }
        $this->assertNotSame($retired, $base);
        $this->getJson("$this->path?revision=$retired")->assertOk()->assertJsonPath('data.concepts.0.aliases', []);
        $this->getJson("$this->path?revision=test-v1")->assertOk()->assertJsonPath('data.concepts', $seed);
        $this->getJson("$this->path?revision=unpublished")->assertConflict();
        $this->getJson($this->path)->assertJsonPath('data.concepts.0.aliases', [])->assertJsonCount(3, 'data.history');
        $id = $this->enqueue();
        DB::table('matching_assessments')->where('id', $id)->update(['registry_version' => $retired]);
        $this->runBatch($id);
        $this->assertDatabaseHas('matching_assessments', ['id' => $id, 'status' => 'failed', 'error' => 'review_stale']);
        $this->assertDatabaseCount('matching_pairs', 0);
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api');
        $this->getJson($this->path)->assertForbidden();
    }
}
