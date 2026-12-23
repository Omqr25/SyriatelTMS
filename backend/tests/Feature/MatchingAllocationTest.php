<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Jobs\DeliverInboxPush;
use App\Jobs\MatchApplicationJob;
use App\Services\Matching\Recommendations;
use Illuminate\Support\Facades\DB;
use App\Jobs\RunAllocationJob;
use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\AllocationRun;
use App\Models\Application;
use App\Models\Department;
use App\Models\Notification;
use App\Models\Position;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Matching\CandidateMetadata;
use App\Services\Matching\MatchingInputs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MatchingAllocationTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK = 'https://matching.test/api/v1/allocations/check-lock';

    private const SOLVE = 'https://matching.test/api/v1/allocations/solve';

    private const EXPLAIN = 'https://matching.test/api/v1/allocations/explain';

    private const VECTORS = ['skills' => [1.0, 0.0], 'academic' => [1.0, 0.0], 'practical' => [0.0, 1.0]];

    private const BREAKDOWN = [
        'skills_semantic' => 0.8,
        'academic_semantic' => 0.5,
        'practical_semantic' => 0.9,
        'required_skills_lexical' => 1.0,
        'preferred_skills_lexical' => 0.0,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => str_repeat('test-secret-', 8),
            'services.matching.url' => 'https://matching.test',
            'services.matching.api_key' => 'matching-test-key-123',
        ]);

        Queue::fake([SyncPositionEmbeddingJob::class, DeliverInboxPush::class]);
        Http::preventStrayRequests();
    }

    public function test_disabled_positions_do_not_block_or_enter_matching_and_can_be_reenabled(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $this->candidate($program);
        $ready = $this->position($program, 'Active', ['description' => 'Networking']);
        $disabled = $this->position($program, 'Inactive', ['description' => 'Support']);
        $url = "/api/v1/training-programs/{$program->id}/matching/positions/{$disabled->id}";
        $this->patchJson($url, ['enabled' => false])->assertOk();
        $this->assertSame([$ready->id], array_keys(MatchingInputs::capture($program)['positions']));
        $this->patchJson($url, ['enabled' => true])->assertOk();
        $this->assertSame([$ready->id, $disabled->id], array_keys(MatchingInputs::capture($program)['positions']));
        $this->patchJson($url, ['enabled' => false])->assertOk();
        $disabled->refresh()->resetEmbedding();
        $disabled->save();
        $this->assertSame([$ready->id], array_keys(MatchingInputs::capture($program)['positions']));
    }

    public function test_matching_major_baseline_preserves_stored_input_and_separates_embedding_fields(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $degree = 'Artificial Intelligence';
        $application = $this->candidate($program);
        $application->forceFill([
            'academic_major' => 'AI',
            'cv_structured_data' => ['education_summary' => $degree],
        ])->save();
        $this->assertSame('AI', $application->refresh()->getRawOriginal('academic_major'));

        $required = $this->position($program, fields: ['constraints' => ['required_majors' => [$degree]]]);
        $target = $this->position($program, fields: ['target_majors' => [$degree]]);
        $description = $this->position($program, fields: ['description' => $degree]);
        $this->assertSame([$degree], $target->refresh()->embeddingPayload()['target_majors']);
        $this->assertSame($degree, $description->refresh()->embeddingPayload()['description']);

        Http::fake([self::CHECK => Http::sequence()
            ->push(['failed_rules' => ['required_majors'], 'score' => 1.0])
            ->push(['failed_rules' => [], 'score' => 1.0])
            ->push(['failed_rules' => [], 'score' => 1.0])]);
        $url = $this->url($program)."/locks/$application->id";
        foreach ([$required, $target, $description] as $position) {
            $response = $this->putJson($url, ['position_id' => $position->id]);
            if ($position === $required) {
                $response->assertConflict()->assertJsonPath('data.failed_rules', ['required_majors']);
            } else {
                $response->assertOk();
            }
            Http::assertSent(fn (Request $request) => $request->url() === self::CHECK
                && $request['candidate']['metadata']['major'] === 'AI'
                && $request['candidate']['parsed_cv']['education_summary'] === $degree
                && $request['candidate']['vectors'] == self::VECTORS
                && $request['position'] === [
                    'position_id' => (string) $position->id,
                    'title' => 'Networks',
                    'required_skills' => [],
                    'preferred_skills' => [],
                    'responsibilities' => $position === $description ? $degree : '',
                    'min_seats' => 0,
                    'max_seats' => 1,
                    'constraints' => [
                        'allowed_cities' => [],
                        'min_gpa' => null,
                        'min_year_of_study' => null,
                        'requires_full_time_commitment' => false,
                        'required_majors' => $position === $required ? [$degree] : [],
                        'must_have_keywords' => [],
                    ],
                    'vectors' => $request['candidate']['vectors'],
                ]);
        }
    }

    public function test_matching_preserves_bilingual_terms_for_the_python_registry(): void
    {
        $application = new Application;
        $application->setRawAttributes([
            'academic_major' => 'الذَّكاء الاصطناعي',
            'technical_skills' => 'بايثون، JS؛ C++, C#, ASP.NET',
        ]);
        $metadata = CandidateMetadata::allocationPayload($application)['metadata'];
        $this->assertSame('الذَّكاء الاصطناعي', $metadata['major']);
        $this->assertSame(['بايثون', 'JS', 'C++', 'C#', 'ASP.NET'], $metadata['technical_skills']);

        $position = new Position([
            'required_skills' => ['بايثون', 'Python'],
            'preferred_skills' => ['JS'],
            'constraints' => ['required_majors' => ['A.I.'], 'must_have_keywords' => ['جافا سكريبت']],
        ]);
        $payload = $position->allocationPayload();
        $this->assertSame(['A.I.'], $payload['constraints']['required_majors']);
        $this->assertSame(['جافا سكريبت'], $payload['constraints']['must_have_keywords']);
        $this->assertSame(['بايثون', 'Python'], $payload['required_skills']);
        $this->assertSame(['JS'], $payload['preferred_skills']);
    }

    public function test_matching_missing_metadata_baseline(): void
    {
        $metadata = CandidateMetadata::for(new Application);
        $this->assertFalse($metadata['full_time_commitment']);
        $this->assertNull($metadata['gpa']);
        $this->assertNull($metadata['year_of_study']);
        $this->assertNull($metadata['city']);
        $this->assertSame('', $metadata['major']);
        $this->assertSame('', $metadata['field']);
    }

    public function test_shadow_preserves_unknown_evidence_and_verified_negatives(): void
    {
        config(['services.matching.shadow_enabled' => true]);
        $application = new Application;
        foreach ([
            [null, null], ['', null], ['unknown', null], ['yes', null], [2, null],
            [false, false], [0, false], ['0', false], [true, true], [1, true], ['1', true],
        ] as [$value, $expected]) {
            $application->setRawAttributes(['commitment' => $value, 'gpa' => '0']);
            $metadata = CandidateMetadata::allocationPayload($application)['metadata'];
            $this->assertSame($expected, $metadata['full_time_commitment']);
            $this->assertSame(0.0, $metadata['gpa']);
        }
        foreach ([null, '', 'unknown', false, -1, 101] as $invalid) {
            $application->setRawAttributes(['gpa' => $invalid, 'city' => 'unknown', 'year_of_study' => 'unknown']);
            $metadata = CandidateMetadata::for($application);
            $this->assertNull($metadata['full_time_commitment']);
            $this->assertNull($metadata['gpa']);
            $this->assertNull($metadata['city']);
            $this->assertNull($metadata['year_of_study']);
        }
    }

    public function test_hr_can_queue_only_one_run_per_cycle_without_contacting_fastapi(): void
    {
        $program = $this->recruitingProgram();
        $url = $this->url($program).'/runs';
        $this->postJson($url)->assertUnauthorized();
        $this->login('SUPERVISOR');
        $this->getJson($url)->assertForbidden();
        $this->postJson($url)->assertForbidden();

        $actor = $this->login();
        $this->postJson($url)->assertConflict()->assertJsonPath('data.reason', 'no_completed_applications');
        $this->candidate($program);
        $this->postJson($url)->assertConflict()->assertJsonPath('data.reason', 'no_positions');
        $position = $this->position($program);
        $position->forceFill(['embedding_status' => 'pending'])->save();
        $this->postJson($url)->assertConflict()->assertJsonPath('data.reason', 'positions_not_ready');
        $position->forceFill(['embedding_status' => 'completed'])->save();

        config(['services.matching.api_key' => null]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.enabled', false);
        try {
            app(\App\Services\Matching\AllocationRuns::class)->queue($program, $actor->id);
            $this->fail('Disabled matching accepted an allocation.');
        } catch (\App\Services\Matching\AllocationProblem $error) {
            $this->assertSame('matching_disabled', $error->reason);
            $this->assertSame(503, $error->status);
        }
        $this->postJson($url)->assertServiceUnavailable()
            ->assertExactJson(['message' => __('messages.error.server_error'), 'data' => null]);
        $this->assertDatabaseCount('allocation_runs', 0);
        config(['services.matching.api_key' => 'matching-test-key-123']);

        $id = $this->postJson($url)->assertAccepted()
            ->assertJsonPath('data.created_by', $actor->id)->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonPath('data.active_run_id', $id)
            ->assertJsonPath('data.readiness.applications.completed', 1)->assertJsonPath('data.readiness.positions.ready', 1);
        $this->postJson($url)->assertConflict()->assertJsonPath('data.reason', 'run_in_progress');
        $this->assertDatabaseCount('allocation_runs', 1);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'matching')->pluck('payload')
            ->filter(fn ($payload) => json_decode($payload, true)['displayName'] === RunAllocationJob::class)->count());
        Http::assertNothingSent();
    }

    public function test_persisted_recommendations_respect_reservations_and_freeze_the_reason_for_a_lower_choice(): void
    {
        $hr = $this->login();
        $program = $this->recruitingProgram();
        $url = $this->url($program);
        $candidate = $this->candidate($program);
        $active = $this->candidate($program, status: ApplicationStatus::ACTIVE);
        $top = $this->position($program);
        $other = $this->position($program, 'Systems');
        DB::table('enrollment_placements')->insert([
            'program_id' => $program->id, 'application_id' => $active->id, 'version' => 1,
            'reserved_position_id' => $top->id, 'created_by' => $hr->id, 'created_at' => now(),
        ]);
        $job = new MatchApplicationJob($program->id, $candidate->id);
        $service = app(Recommendations::class);
        $snapshot = $service->claim($job);
        $pair = ['eligibility' => 'eligible', 'score_breakdown' => json_encode(self::BREAKDOWN),
            'explanation' => '{}', 'evidence' => '[]'];
        $service->complete($job, $snapshot->fingerprint, [
            $top->id => [...$pair, 'score' => 0.9], $other->id => [...$pair, 'score' => 0.6],
        ]);
        $this->putJson("$url/locks/$candidate->id", ['position_id' => $top->id])->assertConflict()
            ->assertJsonPath('data.reason', 'lock_capacity');
        Http::fake([
            self::SOLVE => function (Request $request) use ($candidate, $top, $other) {
                $this->assertSame([$top->id => 1], $request['reservations']);
                $this->assertSame([0.9, 0.6], array_column($request['recommendations'], 'score'));

                return Http::response([
                    'solver_status' => 'OPTIMAL', 'model_version' => 'test-model',
                    'assignments' => [[
                        'candidate_id' => (string) $candidate->id, 'position_id' => (string) $other->id,
                        'score' => 0.6, 'score_breakdown' => self::BREAKDOWN, 'alternatives' => [],
                        'is_locked' => false, 'needs_review' => false, 'review_reasons' => [],
                    ]], 'unfilled_positions' => [], 'unassigned_candidates' => [],
                ]);
            },
            self::EXPLAIN => Http::response(['explanations' => [$this->explanation($candidate, $other, null)]]),
        ]);
        $id = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $this->handle($id);
        $this->getJson("$url/runs/$id")->assertOk()->assertJsonPath('data.stale', false)
            ->assertJsonPath('data.results.0.explanation.individual_best.reason', 'capacity');
        $top->update(['max_seats' => 2]);
        $this->getJson("$url/runs/$id")->assertJsonPath('data.stale', true)
            ->assertJsonPath('data.results.0.explanation.individual_best.score', 0.9);
        $next = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $row = DB::table('matching_recommendations')->where('position_id', $top->id);
        $row->update(['status' => 'stale']);
        $this->handle($next);
        $this->assertSame('recommendations_pending', AllocationRun::find($next)->error);
        foreach ([
            ['status' => 'failed'], ['status' => 'pending'], ['status' => 'completed', 'score' => 1.01],
            ['score' => 0.9, 'eligibility' => 'unknown'],
            ['eligibility' => 'eligible', 'score_breakdown' => '{"skills_semantic":1}'],
        ] as $invalid) {
            $row->update($invalid);
            $this->getJson("$url/runs")->assertJsonPath('data.readiness.recommendation_block', 'recommendations_pending');
            $this->postJson("$url/runs")->assertConflict()->assertJsonPath('data.reason', 'recommendations_pending');
        }
        $row->update(['score_breakdown' => json_encode(self::BREAKDOWN)]);
        $next = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $row->update(['score' => 0.8]);
        $this->handle($next);
        $this->assertSame('run_stale', AllocationRun::find($next)->error);
        $next = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $row->delete();
        $this->getJson("$url/runs")->assertJsonPath('data.readiness.recommendation_block', 'recommendations_pending');
        DB::table('matching_recommendations')->where('program_id', $program->id)->delete();
        $this->handle($next);
        $this->assertSame('recommendations_pending', AllocationRun::find($next)->error);
        $this->postJson("$url/runs")->assertConflict()->assertJsonPath('data.reason', 'recommendations_pending');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('enrollment_placements', 1);
    }

    public function test_run_honors_locks_and_freezes_placements_alternatives_deficits_and_explanations(): void
    {
        $hr = $this->login();
        $program = $this->recruitingProgram();
        $otherProgram = $this->recruitingProgram();
        $application = $this->candidate($program, 'Sample applicant');
        $unassigned = $this->candidate($program, 'Another applicant');
        Application::factory()->forProgram($program)->create(['extraction_status' => 'needs_ocr']);
        $this->candidate($otherProgram);
        $position = $this->position($program, 'Networks');
        $alternative = $this->position($program, 'Systems');
        $alternative->update(['min_seats' => 1]);
        $otherPosition = $this->position($otherProgram);
        $url = $this->url($program);

        Http::fake([self::CHECK => Http::response(['failed_rules' => [], 'score' => 0.8])]);
        $this->putJson("$url/locks/$application->id", ['position_id' => $otherPosition->id])->assertNotFound();
        $this->putJson("$url/locks/$application->id", ['position_id' => $position->id])->assertOk()
            ->assertJsonPath('data.application_name', 'Sample applicant');
        $this->putJson("$url/locks/$unassigned->id", ['position_id' => $position->id])->assertConflict()
            ->assertJsonPath('data.reason', 'lock_capacity');
        $id = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $this->getJson($this->url($otherProgram)."/runs/$id")->assertNotFound();

        Http::fake([
            self::SOLVE => function (Request $request) use ($application, $unassigned, $position, $alternative) {
                $this->assertTrue($request->hasHeader('X-API-Key', 'matching-test-key-123'));
                $this->assertSame([(string) $application->id, (string) $unassigned->id], array_column($request['candidates'], 'candidate_id'));
                $this->assertSame([(string) $position->id, (string) $alternative->id], array_column($request['positions'], 'position_id'));
                $this->assertSame([['candidate_id' => (string) $application->id, 'position_id' => (string) $position->id]], $request['locked_overrides']);
                $this->assertArrayNotHasKey('full_name', $request['candidates'][0]['metadata']);
                $this->assertArrayNotHasKey('email', $request['candidates'][0]['metadata']);

                return Http::response([
                    'solver_status' => 'OPTIMAL',
                    'model_version' => 'test-model',
                    'assignments' => [[
                        'candidate_id' => (string) $application->id,
                        'position_id' => (string) $position->id,
                        'score' => 0.75,
                        'score_breakdown' => self::BREAKDOWN,
                        'is_locked' => true,
                        'needs_review' => true,
                        'review_reasons' => ['HR review requested.'],
                        'alternatives' => [[
                            'position_id' => (string) $alternative->id,
                            'score' => 0.6,
                            'score_breakdown' => self::BREAKDOWN,
                        ]],
                    ]],
                    'unassigned_candidates' => [[
                        'candidate_id' => (string) $unassigned->id,
                        'reason' => 'all_ineligible',
                        'alternatives' => [],
                        'disqualification_summary' => [$position->id => ['Minimum GPA was not met.']],
                    ]],
                    'unfilled_positions' => [[
                        'position_id' => (string) $alternative->id,
                        'min_seats' => 1,
                        'max_seats' => 1,
                        'assigned_count' => 0,
                        'deficit' => 1,
                    ]],
                ]);
            },
            self::EXPLAIN => function (Request $request) use ($application, $unassigned, $position, $alternative) {
                $this->assertSame((string) $alternative->id, $request['items'][0]['alternatives'][0]['position_id']);
                $this->assertNull($request['items'][1]['assigned_position']);
                $this->assertSame('all_ineligible', $request['items'][1]['unassigned_reason']);

                return Http::response(['explanations' => [
                    $this->explanation($application, $position, 'Review the placement.'),
                    $this->explanation($unassigned, null, null),
                ]]);
            },
        ]);

        $this->handle($id);
        $this->handle($id);
        Http::assertSentCount(2);
        $this->assertSame(ApplicationStatus::PENDING, $application->refresh()->status);
        $this->assertDatabaseCount('application_assigns', 0);
        $this->assertDatabaseCount('allocation_results', 2);
        $notification = Notification::where('event_key', 'matching_allocation_completed:'.$id)->firstOrFail();
        $this->assertEquals(['program_id' => $program->id, 'run_id' => $id], $notification->metadata);
        $this->assertTrue($notification->notified()->where('notified_id', $hr->id)->exists());

        $this->deleteJson("$url/locks/$application->id")->assertNoContent();
        $position->update(['title' => 'Renamed networks']);
        $alternative->delete();
        $application->delete();
        $this->getJson("$url/runs/$id")->assertOk()->assertJsonPath('data.results.0.application_name', 'Another applicant');
        $this->getJson("$url/runs/$id?sort=applicant&direction=desc")->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.weights_version', AllocationRun::WEIGHTS_VERSION)
            ->assertJsonPath('data.model_version', 'test-model')
            ->assertJsonPath('data.counts.assigned', 1)
            ->assertJsonPath('data.counts.unassigned', 1)
            ->assertJsonPath('data.unfilled_positions.0.position_title', 'Systems')
            ->assertJsonPath('data.unfilled_positions.0.deficit', 1)
            ->assertJsonPath('data.results.0.application_name', 'Sample applicant')
            ->assertJsonPath('data.results.0.position_title', 'Networks')
            ->assertJsonPath('data.results.0.is_locked', true)
            ->assertJsonPath('data.results.0.uncertainty_flag', true)
            ->assertJsonPath('data.results.0.alternatives.0.position_title', 'Systems')
            ->assertJsonPath('data.results.0.explanation.uncertainty', 'Review the placement.')
            ->assertJsonPath('data.results.1.position_id', null)
            ->assertJsonPath('data.results.1.unassigned_reason', 'all_ineligible')
            ->assertJsonPath('data.results_pagination.total', 2);
    }

    public function test_incomplete_explanations_leave_no_partial_results_and_allow_a_new_run(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $application = $this->candidate($program);
        $this->position($program);
        $url = $this->url($program).'/runs';
        $runId = $this->postJson($url)->assertAccepted()->json('data.id');

        Http::fake([
            self::SOLVE => Http::response([
                'solver_status' => 'OPTIMAL',
                'model_version' => 'test-model',
                'assignments' => [],
                'unfilled_positions' => [],
                'unassigned_candidates' => [[
                    'candidate_id' => (string) $application->id,
                    'reason' => 'below_threshold',
                    'alternatives' => [],
                    'disqualification_summary' => (object) [],
                ]],
            ]),
            self::EXPLAIN => Http::response(['explanations' => []]),
        ]);
        $this->handle($runId);

        $this->getJson("$url/$runId")->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'invalid_response')->assertJsonCount(0, 'data.results');
        $this->assertDatabaseCount('allocation_results', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->postJson($url)->assertAccepted();
    }

    public function test_a_mix_of_embedding_versions_is_rejected_before_solving(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $this->candidate($program)->update(['embedding_model_version' => 'old-model']);
        $this->position($program);
        $url = $this->url($program).'/runs';
        $runId = $this->postJson($url)->assertAccepted()->json('data.id');
        $this->handle($runId);

        $this->getJson("$url/$runId")->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'embedding_version_mismatch');
        Http::assertNothingSent();
    }

    public function test_rejected_and_terminal_applications_are_excluded_from_readiness_generation_and_locks(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $position = $this->position($program);
        $url = $this->url($program);

        $excluded = [];
        foreach (Application::MATCHING_EXCLUDED_STATUSES as $status) {
            $excluded[] = $this->candidate($program, 'Excluded '.$status->value, $status);
        }
        Application::factory()->forProgram($program)->create([
            'status' => ApplicationStatus::REJECTED,
            'extraction_status' => 'pending',
        ]);
        Application::factory()->forProgram($program)->create([
            'status' => ApplicationStatus::REJECTED,
            'cv' => '',
            'extraction_status' => 'pending',
        ]);

        $this->getJson("$url/runs")->assertOk()
            ->assertJsonPath('data.readiness.applications.completed', 0)
            ->assertJsonPath('data.readiness.applications.pending', 0)
            ->assertJsonPath('data.readiness.applications.without_cv', 0);
        $this->postJson("$url/runs")->assertConflict()->assertJsonPath('data.reason', 'no_completed_applications');

        foreach ($excluded as $application) {
            $this->putJson("$url/locks/$application->id", ['position_id' => $position->id])
                ->assertConflict()->assertJsonPath('data.reason', 'application_not_ready');
        }
        $this->assertDatabaseCount('allocation_locks', 0);

        $eligible = $this->candidate($program, 'Eligible applicant', ApplicationStatus::INTERVIEWED);
        $this->getJson("$url/runs")->assertOk()->assertJsonPath('data.readiness.applications.completed', 1);
        $runId = $this->postJson("$url/runs")->assertAccepted()->json('data.id');

        Http::fake([
            self::SOLVE => function (Request $request) use ($eligible, $position) {
                $this->assertSame([(string) $eligible->id], array_column($request['candidates'], 'candidate_id'));

                return Http::response([
                    'solver_status' => 'OPTIMAL',
                    'model_version' => 'test-model',
                    'assignments' => [[
                        'candidate_id' => (string) $eligible->id,
                        'position_id' => (string) $position->id,
                        'score' => 0.8,
                        'score_breakdown' => self::BREAKDOWN,
                        'is_locked' => false,
                        'needs_review' => false,
                        'review_reasons' => [],
                        'alternatives' => [],
                    ]],
                    'unassigned_candidates' => [],
                    'unfilled_positions' => [],
                ]);
            },
            self::EXPLAIN => Http::response(['explanations' => [$this->explanation($eligible, $position, null)]]),
        ]);

        $this->handle($runId);

        $this->getJson("$url/runs/$runId")->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.counts.applications', 1)
            ->assertJsonPath('data.results.0.application_id', $eligible->id);
    }

    public function test_run_rejects_stale_lock_when_locked_applicant_is_rejected_and_allows_unlock(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $rejectedAfterLock = $this->candidate($program, 'Locked then rejected');
        $eligible = $this->candidate($program, 'Remaining applicant');
        $position = $this->position($program);
        $url = $this->url($program);

        Http::fake([self::CHECK => Http::response(['failed_rules' => [], 'score' => 0.8])]);
        $this->putJson("$url/locks/$rejectedAfterLock->id", ['position_id' => $position->id])->assertOk();
        $rejectedAfterLock->update(['status' => ApplicationStatus::REJECTED]);

        $runId = $this->postJson("$url/runs")->assertAccepted()->json('data.id');
        $this->handle($runId);

        $this->getJson("$url/runs/$runId")->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'invalid_locks');
        Http::assertSentCount(1);

        $this->deleteJson("$url/locks/$rejectedAfterLock->id")->assertNoContent();
        $this->assertDatabaseCount('allocation_locks', 0);

        $eligible->update(['status' => ApplicationStatus::COMPLETED]);
        $secondRunId = $this->postJson("$url/runs")->assertConflict()->assertJsonPath('data.reason', 'no_completed_applications');
        $this->assertNull($secondRunId->json('data.id'));
    }

    public function test_pending_cvs_block_queue_and_worker_until_processed(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $this->candidate($program);
        $this->position($program);
        $url = $this->url($program).'/runs';
        $candidate = $this->candidate($program);
        $candidate->update(['extraction_status' => 'pending']);
        $this->postJson($url)->assertConflict()->assertJsonPath('data.reason', 'applications_pending');
        $this->assertDatabaseCount('allocation_runs', 0);
        $candidate->update(['extraction_status' => 'completed']);
        $run = $this->postJson($url)->assertAccepted()->json('data.id');
        $candidate->update(['extraction_status' => 'pending']);
        $this->handle($run);
        $this->getJson("$url/$run")->assertJsonPath('data.error', 'applications_pending');
        Http::assertNothingSent();
    }

    public function test_overrides_require_a_current_confirmation_and_reason(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $candidate = $this->candidate($program);
        $position = $this->position($program);
        $url = $this->url($program);
        $lock = "$url/locks/$candidate->id";
        $body = ['position_id' => $position->id];
        Http::fake([self::CHECK => Http::response(['failed_rules' => ['min_gpa'], 'score' => 0.3])]);
        $token = $this->putJson($lock, $body)->assertConflict()
            ->assertJsonPath('data.reason', 'override_required')
            ->assertJsonPath('data.failed_rules', ['min_gpa'])
            ->assertJsonPath('data.threshold', 0.45)->json('data.confirmation');
        $this->putJson($lock, $body + ['confirmation' => $token, 'override_reason' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors('override_reason');
        $candidate->update(['gpa' => $candidate->gpa == 58 ? 59 : 58]);
        $body['override_reason'] = 'Exception approved by department';
        $fresh = $this->putJson($lock, $body + ['confirmation' => $token])->assertConflict()->json('data.confirmation');
        $this->assertNotSame($token, $fresh);
        $this->assertDatabaseCount('allocation_locks', 0);
        $this->putJson($lock, $body + ['confirmation' => $fresh])->assertOk();
        $this->getJson("$url/runs")->assertJsonPath('data.locks.0.override_reason', $body['override_reason']);
    }

    public function test_low_score_alone_requires_confirmation_and_bad_responses_cannot_create_locks(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $candidate = $this->candidate($program);
        $body = ['position_id' => $this->position($program)->id];
        $url = $this->url($program)."/locks/$candidate->id";
        Http::fake([self::CHECK => Http::sequence()
            ->push(['failed_rules' => [], 'score' => 0.44])
            ->push(['failed_rules' => ['required_majors'], 'score' => 0.9])
            ->push(['score' => 0.9])
            ->push([], 503)]);
        $this->putJson($url, $body)->assertConflict()->assertJsonPath('data.reason', 'override_required');
        $this->putJson($url, $body)->assertConflict()->assertJsonPath('data.failed_rules', ['required_majors']);
        $this->putJson($url, $body)->assertConflict()->assertJsonPath('data.reason', 'invalid_response');
        $this->putJson($url, $body)->assertConflict()->assertJsonPath('data.reason', 'service_unavailable');
        $this->assertDatabaseCount('allocation_locks', 0);
    }

    public function test_changing_the_candidate_during_a_lock_check_prevents_the_write(): void
    {
        $this->login();
        $program = $this->recruitingProgram();
        $candidate = $this->candidate($program);
        $position = $this->position($program);
        Http::fake([self::CHECK => function (Request $request) use ($candidate) {
            $this->assertSame((string) $candidate->id, $request['candidate']['candidate_id']);
            $this->assertArrayNotHasKey('full_name', $request['candidate']['metadata']);
            $candidate->update(['technical_skills' => 'Updated skills']);
            return Http::response(['failed_rules' => [], 'score' => 0.8]);
        }]);

        $this->putJson($this->url($program)."/locks/$candidate->id", ['position_id' => $position->id])
            ->assertConflict()->assertJsonPath('data.reason', 'lock_inputs_changed');
        $this->assertDatabaseCount('allocation_locks', 0);
    }

    private function recruitingProgram(): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => today()->subWeek(),
            'application_end_date' => today()->addDay(),
            'start_date' => today()->addWeek(),
            'end_date' => today()->addMonth(),
        ]);
    }

    private function handle(int $runId): void
    {
        $job = new RunAllocationJob($runId);
        app()->call([$job, 'handle']);
    }

    private function explanation(Application $application, ?Position $position, ?string $uncertainty): array
    {
        return [
            'candidate_id' => (string) $application->id,
            'position_id' => $position ? (string) $position->id : null,
            'supporting_evidence' => ['Completed a networking project.'],
            'missing_requirements' => [],
            'uncertainty' => $uncertainty,
        ];
    }

    private function candidate(
        TrainingProgram $program,
        string $name = 'Test applicant',
        ApplicationStatus $status = ApplicationStatus::PENDING,
    ): Application {
        return Application::factory()->forProgram($program)->create([
            'full_name' => $name,
            'extraction_status' => 'completed',
            'cv_structured_data' => ['skills' => ['Networking']],
            'cv_embeddings' => self::VECTORS,
            'embedding_model_version' => 'test-model',
            'status' => $status,
        ]);
    }

    private function position(TrainingProgram $program, string $title = 'Networks', array $fields = []): Position
    {
        $position = $program->positions()->create([
            ...$fields,
            'department_id' => Department::factory()->create()->id,
            'title' => $title,
            'max_seats' => 1,
        ]);
        $position->forceFill([
            'embedding_status' => 'completed', 'embedding_model_version' => 'test-model', 'embeddings' => self::VECTORS,
        ])->save();

        return $position;
    }

    private function login(string $role = 'HR'): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        $this->actingAs($user, 'api');

        return $user;
    }

    private function url(TrainingProgram $program): string
    {
        return '/api/v1/training-programs/'.$program->id.'/matching';
    }

    public function test_a4_matching_budget_and_recovery(): void
    {
        $this->freezeSecond();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $jwt = $this->postJson('/api/v1/auth/login', ['email' => $hr->email, 'password' => '12345678'])
            ->assertOk()->json('data.token');
        $this->withToken($jwt);
        $department = Department::factory()->create();
        $send = function () use ($department) {
            $program = $this->recruitingProgram();
            $this->candidate($program);
            $position = $program->positions()->create([
                'department_id' => $department->id, 'title' => 'Networks', 'max_seats' => 1,
            ]);
            $position->forceFill(['embedding_status' => 'completed', 'embedding_model_version' => 'test-model',
                'embeddings' => self::VECTORS])->save();
            return $this->url($program).'/runs';
        };
        for ($i = 0; $i < 10; $i++) {
            $this->postJson($send())->assertAccepted();
        }
        $url = $send();
        $delay = $this->postJson($url)->assertTooManyRequests()->headers->get('Retry-After');
        $this->assertSame('60', $delay);
        $this->assertDatabaseCount('allocation_runs', 10);
        \Illuminate\Support\Carbon::setTestNow(now()->addSeconds((int) $delay + 1));
        $this->postJson($url)->assertAccepted();
        $this->assertDatabaseCount('allocation_runs', 11);
    }
}
