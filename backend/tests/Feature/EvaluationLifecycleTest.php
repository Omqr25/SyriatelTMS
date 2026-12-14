<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\{Application, Department, Evaluation, Notification, ReevaluationRequest, Role, Trainee, Trainer, TrainingProgram, User};
use App\Services\Evaluation\EvaluationCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\Support\FailsAuditInsert;
use Tests\TestCase;

class EvaluationLifecycleTest extends TestCase
{
    use FailsAuditInsert;
    use UsesIsolatedForwardMigrations;

    private User $supervisor;
    private Trainer $trainer;
    private Trainee $trainee;
    private TrainingProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        // Create the accounts in the same month as the evaluation scenarios.
        $this->travelTo(Carbon::parse('2030-01-01', 'Asia/Damascus'));
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'jwt.secret' => str_repeat('test-secret-', 8),
        ]);
        $this->supervisor = $this->user(UserRole::TRAINER);
        $this->trainer = Trainer::factory()->create([
            'user_id' => $this->supervisor->id, 'department_id' => Department::factory()->create()->id,
        ]);
        $this->program = $this->program();
        $this->trainee = $this->enroll($this->program);
        $this->actingAs($this->supervisor, 'api');
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        return $user;
    }

    private function program(array $attributes = []): TrainingProgram
    {
        return TrainingProgram::factory()->create($attributes + [
            'application_start_date' => '2029-12-01', 'application_end_date' => '2029-12-20',
            'start_date' => '2030-01-05', 'end_date' => '2030-01-20', 'status' => 'Closed',
        ]);
    }

    private function enroll(TrainingProgram $program, string $status = 'active'): Trainee
    {
        return Trainee::factory()->create([
            'user_id' => $this->user(UserRole::TRAINEE)->id, 'trainer_id' => $this->trainer->id,
            'department_id' => $this->trainer->department_id, 'status' => $status,
            'application_id' => Application::factory()->create(['training_program_id' => $program->id, 'status' => 'active'])->id,
        ]);
    }

    private function payload(int $rating = 4): array
    {
        $catalog = app(EvaluationCatalog::class)->form();
        return [
            'catalog_token' => $catalog['catalog_token'],
            'answers' => array_map(fn ($item) => ['criterion_id' => $item['id'], 'rating' => $rating], $catalog['criteria']),
            'potential_for_hiring' => false,
        ];
    }

    private function saveLegacy(?Trainee $trainee = null): Evaluation
    {
        return ($trainee ?? $this->trainee)->evaluation()->create(['trainer_id' => $this->trainer->id, 'score' => '80.00']);
    }

    public static function initialWindow(): array
    {
        return [
            'eight days before' => ['2030-01-12 23:59:59', 'active', false],
            'opening midnight' => ['2030-01-13 00:00:00', 'active', true],
            'training end' => ['2030-01-20 23:59:59', 'active', true],
            'first grace day' => ['2030-01-21 00:00:00', 'completed', true],
            'last second of grace' => ['2030-01-27 23:59:59', 'completed', true],
            'first second after grace' => ['2030-01-28 00:00:00', 'completed', false],
            'fired during grace' => ['2030-01-23', 'fired', false],
            'fired' => ['2030-01-19', 'fired', false],
            'inactive' => ['2030-01-19', 'inactive', false],
            'before legacy opening' => ['2030-01-07 23:59:59', 'active', false, '2030-01-16'],
            'legacy opening' => ['2030-01-08 00:00:00', 'active', true, '2030-01-16'],
            'legacy last second of grace' => ['2030-01-22 23:59:59', 'completed', true, '2030-01-16'],
            'legacy first second after grace' => ['2030-01-23 00:00:00', 'completed', false, '2030-01-16'],
        ];
    }

    #[DataProvider('initialWindow')]
    public function test_initial_window_is_authoritative_at_form_and_write(
        string $date, string $status, bool $allowed, ?string $completion = null,
    ): void
    {
        // Supply a UTC instant to check that eligibility still uses the Damascus business date.
        $this->travelTo(Carbon::parse($date, 'Asia/Damascus')->utc());
        $this->trainee->update(['status' => $status]);
        if ($completion !== null || $date >= '2030-01-21') {
            $this->program->forceFill(['completed_on' => $completion ?? '2030-01-21'])->save();
        }
        $url = "/api/v1/evaluation/trainee/{$this->trainee->id}";
        $this->getJson("$url/form")->assertStatus($allowed ? 200 : 403);
        $this->postJson($url, $this->payload())->assertStatus($allowed ? 200 : 403);
        $this->assertDatabaseCount('evaluations', (int) $allowed);
    }

    public function test_short_program_and_archive_never_bypass_start_or_write_checks(): void
    {
        $this->program->update(['start_date' => '2030-01-19']);
        $url = "/api/v1/evaluation/trainee/{$this->trainee->id}";
        $this->travelTo(Carbon::parse('2030-01-18'));
        $this->getJson("$url/form")->assertForbidden();
        $this->travel(1)->days();
        $this->getJson("$url/form")->assertOk();
        $this->travelTo(Carbon::parse('2030-01-21'));
        $this->program->forceFill(['archived_at' => now()])->save();
        $this->getJson("$url/form")->assertForbidden();
        $this->postJson($url, $this->payload())->assertForbidden();
        $this->assertDatabaseCount('evaluations', 0);
    }

    public function test_standalone_roster_and_evaluation_history_follow_enrollment_across_programs(): void
    {
        $other = $this->program([
            'application_start_date' => '2030-01-08', 'application_end_date' => '2030-01-14',
            'start_date' => '2030-01-15', 'end_date' => '2030-01-25',
        ]);
        $upcoming = $this->enroll($other);
        $finishedProgram = $this->program(['start_date' => '2029-12-28', 'end_date' => '2030-01-03']);
        $finished = $this->enroll($finishedProgram, 'completed');
        $this->saveLegacy($finished);
        $this->enroll($finishedProgram, 'completed');
        $this->enroll($this->program, 'fired');

        foreach (['2029-12-15', '2029-12-21', '2030-01-05', '2030-01-11', '2030-01-20'] as $date) {
            $this->travelTo(Carbon::parse($date));
            $this->artisan('training-programs:update-status')->assertSuccessful();
            $roster = $this->getJson('/api/v1/trainee/trainer/roster')->assertOk()->json('data');
            $this->assertEqualsCanonicalizing([$this->trainee->id, $upcoming->id], array_column($roster, 'id'));
        }
        $this->travelTo(Carbon::parse('2030-01-21'));
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->getJson('/api/v1/trainee/trainer/roster')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $upcoming->id);
        $rows = collect($this->getJson('/api/v1/evaluation/trainer/roster')->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(3, $rows);
        $this->assertSame('completed', $this->trainee->fresh()->status->value);
        $this->assertTrue($rows[$this->trainee->id]['evaluation_eligibility']['allowed']);
        $this->assertFalse($rows[$this->trainee->id]['historical']);
        $this->assertTrue($rows[$upcoming->id]['evaluation_eligibility']['allowed']);
        $this->assertTrue($rows[$finished->id]['historical']);
        $this->assertSame($finishedProgram->id, $rows[$finished->id]['training_program_id']);
        $this->actingAs($this->user(UserRole::TRAINING_TEAM), 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.historical', true)->assertJsonPath('data.0.training_program_id', $finishedProgram->id);
        $this->postJson("/api/v1/evaluation/trainee/{$finished->id}", $this->payload())->assertForbidden();
    }

    public function test_request_window_uses_current_assignment_even_with_no_legacy_evaluator(): void
    {
        $evaluation = $this->saveLegacy();
        $evaluation->update(['trainer_id' => null]);
        $this->actingAs($this->trainee->user, 'api');
        $request = ['reason' => 'Please review the rating.'];
        $url = '/api/v1/evaluation/me/reevaluation_request';
        $this->travelTo(Carbon::parse('2030-01-04 23:59:59'));
        $this->postJson($url, $request)->assertForbidden();
        $this->travelTo(Carbon::parse('2030-01-12 23:59:59'));
        $this->getJson('/api/v1/evaluation/me')->assertOk()->assertJsonPath('data.can_request_reevaluation', false);
        $this->postJson($url, $request)->assertForbidden();
        $this->travelTo(Carbon::parse('2030-01-20 23:59:59'));
        foreach (['fired', 'inactive'] as $status) {
            $this->trainee->update(['status' => $status]);
            $this->postJson($url, $request)->assertForbidden();
        }
        $this->trainee->update(['status' => 'active']);
        $this->postJson($url, $request)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('reevaluation_requests', ['evaluation_id' => $evaluation->id, 'trainer_id' => $this->trainer->id]);
    }

    public function test_grace_does_not_restore_trainee_access_or_allow_new_requests(): void
    {
        $this->saveLegacy();
        $this->travelTo(Carbon::parse('2030-01-21'));
        $this->actingAs($this->user(UserRole::TRAINING_TEAM), 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.historical', false);
        $this->actingAs($this->trainee->user, 'api')->getJson('/api/v1/evaluation/me')->assertUnauthorized();
        $this->postJson('/api/v1/evaluation/me/reevaluation_request', ['reason' => 'Please review this evaluation'])->assertUnauthorized();
        // A staff account with a trainee enrollment can still sign in, but cannot open a new request.
        $this->trainee->user->roles()->attach(Role::firstOrCreate(['role' => UserRole::TRAINER]));
        $this->actingAs($this->trainee->user->fresh(), 'api')->getJson('/api/v1/evaluation/me')->assertOk()
            ->assertJsonPath('data.can_request_reevaluation', false);
        $this->postJson('/api/v1/evaluation/me/reevaluation_request', ['reason' => 'Please review this evaluation'])->assertForbidden();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertDatabaseCount('reevaluation_requests', 0);
        $this->travelTo(Carbon::parse('2030-01-28'));
        $this->actingAs($this->user(UserRole::TRAINING_TEAM), 'api')->getJson('/api/v1/evaluation/allEvaluations')
            ->assertOk()->assertJsonPath('data.0.historical', true);
    }

    public function test_expiration_is_effective_without_scheduler_and_persistence_preserves_metadata(): void
    {
        $evaluation = $this->saveLegacy();
        $pending = $this->request($evaluation)->fresh();
        $approve = $this->request($this->saveLegacy($this->enroll($this->program)));
        $reject = $this->request($this->saveLegacy($this->enroll($this->program)));
        $url = "/api/v1/evaluation/reevaluation_requests/{$pending->id}";
        $this->travelTo(Carbon::parse('2030-01-20 23:59:59'));
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->getJson("$url/form")->assertOk();
        foreach (['pending', 'expired', 'unknown'] as $invalid) {
            $this->patchJson("$url/decision", ['decision' => $invalid, 'decision_note' => 'Invalid state'])
                ->assertUnprocessable()->assertJsonValidationErrors('decision');
        }
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->travelTo(Carbon::parse('2030-01-21 00:00:00'));
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->getJson("$url/form")->assertOk();
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$approve->id}/decision", ['decision' => 'accepted'] + $this->payload(5))->assertOk();
        $this->assertSame('100.00', $approve->evaluation->score);
        $this->travelTo(Carbon::parse('2030-01-27 23:59:59', 'Asia/Damascus')->utc());
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->getJson("$url/form")->assertOk();
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$reject->id}/decision", [
            'decision' => 'rejected', 'decision_note' => 'The original result stands.',
        ])->assertOk();
        $this->assertSame('80.00', $reject->evaluation->score);
        $this->travelTo(Carbon::parse('2030-01-28 00:00:00', 'Asia/Damascus')->utc());
        $row = collect($this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()->json('data'))->firstWhere('id', $pending->id);
        $this->assertSame(['expired', false, true], [$row['status'], $row['actionable'], $row['historical']]);
        $this->assertSame(__('evaluation.reevaluation_expired', [], 'en'), $row['unavailable_reason']);
        $this->getJson("$url/form")->assertForbidden();
        $this->patchJson("$url/decision", ['decision' => 'rejected', 'decision_note' => 'Too late'])->assertForbidden();
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->assertEquals(array_replace($pending->getAttributes(), ['status' => 'expired']), $pending->fresh()->getAttributes());
        $this->assertSame('80.00', $evaluation->fresh()->score);
        $this->assertEqualsCanonicalizing(['accepted', 'expired', 'rejected'], ReevaluationRequest::pluck('status')->map->value->all());
    }

    public function test_reevaluation_uses_recorded_completion_for_request_and_expiration(): void
    {
        $evaluation = $this->saveLegacy();
        $other = $this->enroll($this->program);
        $this->saveLegacy($other);
        $requestUrl = '/api/v1/evaluation/me/reevaluation_request';
        $payload = ['reason' => 'Please review this evaluation'];

        $this->travelTo(Carbon::parse('2030-01-15 23:59:59', 'Asia/Damascus')->utc());
        $this->actingAs($this->trainee->user, 'api')->postJson($requestUrl, $payload)->assertOk();
        $pending = $this->trainee->reevaluationRequest()->firstOrFail();

        $this->travelTo(Carbon::parse('2030-01-16 00:00:00', 'Asia/Damascus')->utc());
        $this->program->forceFill(['completed_on' => '2030-01-16'])->save();
        $other->user->roles()->attach(Role::firstOrCreate(['role' => UserRole::TRAINER]));
        $this->actingAs($other->user, 'api')->postJson($requestUrl, $payload)->assertForbidden();

        $this->actingAs($this->supervisor, 'api');
        $decisionUrl = "/api/v1/evaluation/reevaluation_requests/{$pending->id}";
        $this->travelTo(Carbon::parse('2030-01-22 23:59:59', 'Asia/Damascus')->utc());
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->getJson("$decisionUrl/form")->assertOk();
        $this->assertSame('pending', $pending->fresh()->status->value);

        $this->travelTo(Carbon::parse('2030-01-23 00:00:00', 'Asia/Damascus')->utc());
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()
            ->assertJsonPath('data.0.status', 'expired')->assertJsonPath('data.0.historical', true);
        $this->patchJson("$decisionUrl/decision", ['decision' => 'accepted'] + $this->payload())->assertForbidden();
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->assertSame('expired', $pending->fresh()->status->value);
        $this->assertSame('80.00', $evaluation->fresh()->score);
        $program = $this->program->fresh();
        $this->assertSame('2030-01-20', $program->end_date->toDateString());
        $this->assertSame('2030-01-16', $program->completed_on->toDateString());
    }

    public function test_expiration_preserves_requests_on_already_archived_programs(): void
    {
        $this->program->forceFill(['archived_at' => '2030-01-19 12:00:00'])->save();
        $pending = $this->request($this->saveLegacy());

        $this->travelTo(Carbon::parse('2030-01-29', 'Asia/Damascus'));
        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $this->assertSame('pending', $pending->fresh()->status->value);
    }

    public function test_reassignment_revokes_old_read_and_write_paths_and_preserves_original_author(): void
    {
        $this->travelTo(Carbon::parse('2030-01-20'));
        $evaluation = $this->saveLegacy();
        $pending = $this->request($evaluation);
        $other = $this->user(UserRole::TRAINER);
        $replacement = Trainer::factory()->create(['user_id' => $other->id, 'department_id' => $this->trainer->department_id]);
        $unevaluated = $this->enroll($this->program);
        $initial = "/api/v1/evaluation/trainee/{$unevaluated->id}";
        $review = "/api/v1/evaluation/reevaluation_requests/{$pending->id}";
        $this->getJson("$initial/form")->assertOk();
        $this->getJson("$review/form")->assertOk();
        $this->trainee->update(['trainer_id' => $replacement->id, 'status' => 'completed']);
        $unevaluated->update(['trainer_id' => $replacement->id]);
        $this->getJson('/api/v1/evaluation/myEvaluations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/evaluation/trainee/{$this->trainee->id}")->assertForbidden();
        $this->postJson($initial, $this->payload())->assertForbidden();
        $this->patchJson("$review/decision", ['decision' => 'rejected', 'decision_note' => 'No'])->assertForbidden();
        $this->patchJson("$review/decision", ['decision' => 'accepted'] + $this->payload())->assertForbidden();
        $this->actingAs($other, 'api')->getJson("$review/form")->assertOk();
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()->assertJsonPath('data.0.actionable', true);
        $this->patchJson("$review/decision", ['decision' => 'accepted'] + $this->payload(5))->assertOk()
            ->assertJsonPath('data.decision_actor_id', $other->id);
        $this->assertSame($this->trainer->id, $evaluation->fresh()->trainer_id);
        $this->assertSame($this->trainer->id, $pending->fresh()->trainer_id);
        $this->assertSame('100.00', $evaluation->fresh()->score);
        $this->travelTo(Carbon::parse('2030-01-28'));
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()
            ->assertJsonPath('data.0.historical', true)->assertJsonPath('data.0.status', 'accepted');
    }

    public function test_stale_forms_are_denied_after_status_change_and_unavailable_reviewers_are_not_targeted(): void
    {
        $this->travelTo(Carbon::parse('2030-01-19'));
        $url = "/api/v1/evaluation/trainee/{$this->trainee->id}";
        $this->getJson("$url/form")->assertOk();
        $this->trainee->update(['status' => 'fired']);
        $this->postJson($url, $this->payload())->assertForbidden();
        $this->assertDatabaseCount('evaluations', 0);
        $this->trainee->update(['status' => 'active']);
        $this->saveLegacy();
        $this->supervisor->update(['status' => 'inactive']);
        $this->actingAs($this->trainee->user, 'api')->getJson('/api/v1/evaluation/me')->assertOk()
            ->assertJsonPath('data.can_request_reevaluation', false);
        $this->postJson('/api/v1/evaluation/me/reevaluation_request', ['reason' => 'Please review this evaluation'])->assertForbidden();
        $this->assertDatabaseCount('reevaluation_requests', 0);
        $this->actingAs($this->supervisor->fresh(), 'api')->getJson("$url/form")->assertUnauthorized();
    }

    public function test_new_requests_route_to_the_current_supervisor_after_reassignment(): void
    {
        $this->travelTo(Carbon::parse('2030-01-20'));
        $original = $this->saveLegacy();
        $other = $this->user(UserRole::TRAINER);
        $replacement = Trainer::factory()->create(['user_id' => $other->id, 'department_id' => $this->trainer->department_id]);
        $this->trainee->update(['trainer_id' => $replacement->id]);

        $this->actingAs($this->trainee->user, 'api')
            ->postJson('/api/v1/evaluation/me/reevaluation_request', ['reason' => 'Please review this evaluation'])->assertOk();
        $this->assertDatabaseHas('reevaluation_requests', ['evaluation_id' => $original->id, 'trainer_id' => $replacement->id]);
        $this->assertDatabaseHas('notifieds', ['notified_id' => $other->id]);
        $this->assertDatabaseMissing('notifieds', ['notified_id' => $this->supervisor->id]);
        $this->assertSame($this->trainer->id, $original->fresh()->trainer_id);
        $requestId = $this->trainee->reevaluationRequest()->firstOrFail()->id;
        $this->assertSame([
            'reevaluation_request_id' => $requestId,
            'training_program_id' => $this->program->id,
            'record_type' => 'reevaluation_request',
            'record_id' => $requestId,
        ], Notification::where('type', 'reevaluation_request_created')->sole()->metadata);
    }

    public function test_missing_trainer_and_revoked_role_fail_closed(): void
    {
        $this->travelTo(Carbon::parse('2030-01-20'));
        $user = $this->user(UserRole::TRAINER);
        $this->actingAs($user, 'api')->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertForbidden();
        $this->supervisor->roles()->detach();
        $this->actingAs($this->supervisor, 'api')->postJson("/api/v1/evaluation/trainee/{$this->trainee->id}", $this->payload())->assertForbidden();
    }

    public function test_privileged_evaluation_detail_requires_an_audit_but_self_service_does_not(): void
    {
        $this->travelTo(Carbon::parse('2030-01-20'));
        $evaluation = $this->saveLegacy();
        $url = "/api/v1/evaluation/trainee/{$this->trainee->id}";
        $this->assertAuditRollback(fn () => $this->getJson($url));
        $this->getJson($url)->assertOk();
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'view', 'resource_type' => 'evaluation', 'resource_id' => $evaluation->id,
            'actor_id' => $this->supervisor->id, 'program_id' => $this->program->id,
        ]);
        $this->actingAs($this->trainee->user, 'api')->getJson('/api/v1/evaluation/me')->assertOk();
        $this->assertDatabaseCount('security_audit_events', 1);
    }

    private function request(Evaluation $evaluation, string $status = 'pending'): ReevaluationRequest
    {
        return ReevaluationRequest::create([
            'trainer_id' => $this->trainer->id, 'evaluation_id' => $evaluation->id,
            'trainee_id' => $evaluation->trainee_id, 'reason' => 'Please review this evaluation.', 'status' => $status,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['accepted'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['rejected'])]
    public function test_audit_and_evaluation_decisions_commit_together(string $decision): void
    {
        $this->travelTo(Carbon::parse('2030-01-20'));
        $submit = fn () => $this->postJson("/api/v1/evaluation/trainee/{$this->trainee->id}", $this->payload());
        $this->assertAuditRollback($submit);
        $this->assertDatabaseEmpty('evaluations');
        $this->assertDatabaseEmpty('notifications');
        $submit()->assertOk();
        $evaluation = Evaluation::sole();
        $original = $evaluation->criteria()->orderBy('id')->get()->toArray();
        $pending = $this->request($evaluation);
        $data = ['decision' => $decision] + ($decision === 'accepted' ? $this->payload(5) : ['decision_note' => 'Private note']);
        $decide = fn () => $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$pending->id}/decision", $data);
        $this->assertAuditRollback($decide);
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->assertNull($pending->fresh()->decision_actor_id);
        $this->assertSame($evaluation->score, $evaluation->fresh()->score);
        $this->assertSame($original, $evaluation->criteria()->orderBy('id')->get()->toArray());
        $decide()->assertOk();
        $decide()->assertForbidden();
        $this->assertSame($decision === 'rejected', $original === $evaluation->criteria()->orderBy('id')->get()->toArray());
        $events = DB::table('security_audit_events')->where('actor_id', $this->supervisor->id)
            ->where('program_id', $this->program->id)->where('outcome', 'success')->get();
        $this->assertEqualsCanonicalizing(['evaluation_submitted', 'reevaluation_'.$decision], $events->pluck('action')->all());
        $this->assertStringNotContainsString('Private note', $events->toJson());
    }
}
