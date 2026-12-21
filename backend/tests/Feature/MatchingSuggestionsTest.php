<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingSuggestionsTest extends TestCase
{
    use MatchingReviewFixtures, RefreshDatabase;

    private const LOOKUP = 'https://matching.test/api/v1/allocations/suggestions';

    private const RESPONSE = [
        'domain' => 'major', 'registry_version' => 'test-v1', 'model' => 'BAAI/bge-m3',
        'model_revision' => '5617a9f61b028005a4858fdac845db406aefb181', 'preprocessing' => 'qualification-v1',
        'groups' => [['index' => 1, 'language' => 'en', 'concepts' => [
            ['id' => 'major.ai', 'revision' => 1, 'en' => 'Artificial Intelligence', 'ar' => 'الذكاء الاصطناعي'],
        ]]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures();
        config(['services.matching.review_programs' => (string) $this->program->id]);
    }

    public function test_suggestions_use_only_current_terms_and_never_resolve_a_case(): void
    {
        $case = $this->assess();
        $url = "$this->url/reviews/{$case['id']}";
        $this->getJson($url)->assertJsonPath('data.suggestions_enabled', false);
        $this->getJson("$url/suggestions")->assertNotFound();
        config(['services.matching.suggestions_enabled' => true]);
        Http::fake([self::LOOKUP => Http::response(self::RESPONSE)]);
        $before = $this->getJson("$this->url/reviews")->json('data');
        $this->getJson($url)->assertJsonPath('data.suggestions_enabled', true);
        $this->getJson("$url/suggestions?term=ignored")->assertOk()
            ->assertJsonPath('data.groups.0.term', 'Invented Degree')
            ->assertJsonPath('data.fingerprint', $case['fingerprint'])->assertDontSee('private-extraction');
        Http::assertSent(fn ($request) => $request->url() === self::LOOKUP && $request->data() === [
            'registry_version' => 'test-v1', 'domain' => 'major', 'terms' => ['AI', 'Invented Degree'],
        ]);
        $this->assertDatabaseHas('security_audit_events', ['resource_type' => 'matching_suggestions',
            'actor_id' => $this->hr->id, 'program_id' => $this->program->id, 'resource_id' => $case['id']]);
        $this->assertSame($before, $this->getJson("$this->url/reviews")->json('data'));
        $this->assertDatabaseCount('matching_decisions', 0);
        $this->postJson("$url/approve", $this->body($case))->assertOk();
        $this->getJson("$url/suggestions")->assertNotFound();
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api');
        $this->getJson("$url/suggestions")->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_bad_responses_and_outages_leave_review_usable(): void
    {
        config(['services.matching.suggestions_enabled' => true]);
        $case = $this->assess();
        $url = "$this->url/reviews/{$case['id']}";
        $bad = self::RESPONSE;
        $bad['groups'][0]['concepts'][0]['id'] = 'skill.python';
        Http::fake([self::LOOKUP => Http::sequence()->push($bad)
            ->push(['registry_version' => 'stale'] + self::RESPONSE)->pushStatus(503)->pushFailedConnection()]);
        for ($i = 0; $i < 4; $i++) {
            $this->getJson("$url/suggestions")->assertConflict()->assertJsonPath('data.reason', 'suggestions_unavailable');
            $this->getJson($url)->assertOk()->assertJsonPath('data.state', 'needs_review');
        }
        Http::assertSentCount(4);
        $this->postJson("$url/decline", $this->body($case))->assertOk()->assertJsonPath('data.state', 'ineligible');
        $this->assertDatabaseCount('matching_decisions', 1);
    }

    public function test_only_the_open_keyword_and_declared_skills_are_sent(): void
    {
        config(['services.matching.suggestions_enabled' => true]);
        $this->position(['must_have_keywords' => ['Java', 'C']]);
        $this->assess();
        $id = $this->getJson("$this->url/reviews")->json('data.cases.1.id');
        $url = "$this->url/reviews/$id/suggestions";
        Http::fake([self::LOOKUP => Http::response(['domain' => 'skill', 'groups' => []] + self::RESPONSE)]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.groups');
        Http::assertSent(fn ($request) => $request->url() === self::LOOKUP && $request->data() === [
            'registry_version' => 'test-v1', 'domain' => 'skill', 'terms' => ['Java', 'JavaScript'],
        ]);
        $this->applicant->update(['academic_major' => 'Changed']);
        $this->getJson($url)->assertConflict();
        Http::assertSentCount(1);
    }
}
