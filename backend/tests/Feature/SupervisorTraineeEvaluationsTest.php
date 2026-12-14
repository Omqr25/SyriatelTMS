<?php

namespace Tests\Feature;

use App\Models\{Application, Department, Evaluation, ReevaluationRequest, Role, Trainee, Trainer, TrainingProgram, User};
use App\Models\EvaluationCriterion;
use Database\Seeders\EvaluationCriteriaSeeder;
use Illuminate\Support\Facades\Event;
use Tests\Support\UsesIsolatedForwardMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupervisorTraineeEvaluationsTest extends TestCase
{
    use UsesIsolatedForwardMigrations;

    private Trainer $trainer;
    private TrainingProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-01-10 10:00:00', 'Asia/Damascus'));
        $this->program = TrainingProgram::factory()->create([
            'status' => 'Open', 'application_start_date' => '2029-12-01', 'application_end_date' => '2029-12-25',
            'start_date' => '2030-01-01', 'end_date' => '2030-01-15',
        ]);
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $this->trainer = Trainer::factory()->create([
            'user_id' => $user->id,
            'department_id' => Department::factory()->create()->id,
        ]);
        $this->actingAs($user, 'api');
    }

    private function trainee(?Trainer $trainer = null, array $attributes = []): Trainee
    {
        $trainer ??= $this->trainer;
        return Trainee::factory()->create(array_merge([
            'user_id' => User::factory()->create()->id,
            'trainer_id' => $trainer->id,
            'department_id' => $trainer->department_id,
            'application_id' => Application::factory()->create(['training_program_id' => $this->program->id])->id,
        ], $attributes));
    }

    private function evaluate(Trainee $trainee, float $score = 82.5): Evaluation
    {
        $evaluation = Evaluation::factory()->create([
            'trainee_id' => $trainee->id,
            'trainer_id' => $this->trainer->id,
            'score' => $score,
            'description' => 'Overall feedback',
        ]);
        $evaluation->criteria()->create(['name' => 'Attendance', 'score' => $score, 'notice' => 'Attendance feedback']);
        return $evaluation;
    }

    public function test_list_returns_score_and_complete_details_or_null_in_one_response(): void
    {
        $evaluated = $this->trainee(attributes: ['department_id' => Department::factory()->create()->id]);
        $evaluation = $this->evaluate($evaluated, 0);
        $unevaluated = $this->trainee();

        foreach (range(1, 2) as $attempt) {
            $response = $this->getJson('/api/v1/trainee/trainer')->assertOk()->assertJsonCount(2, 'data');
            $rows = collect($response->json('data'))->keyBy('id');
            $this->assertSame('0.00', $rows[$evaluated->id]['evaluation']['score']);
            $this->assertSame($evaluation->id, $rows[$evaluated->id]['evaluation']['id']);
            $this->assertSame('Overall feedback', $rows[$evaluated->id]['evaluation']['description']);
            $this->assertSame($evaluation->created_at->format('d-m-Y H:i'), $rows[$evaluated->id]['evaluation']['evaluation_date']);
            $this->assertNull($rows[$evaluated->id]['evaluation']['reevaluation_date']);
            $this->assertSame('Attendance feedback', $rows[$evaluated->id]['evaluation']['indicators'][0]['notice']);
            $this->assertSame($this->trainer->department->name, $rows[$evaluated->id]['evaluation']['profile']['department']);
            $this->assertNull($rows[$unevaluated->id]['evaluation']);
            $this->assertArrayNotHasKey('trainee', $rows[$evaluated->id]['evaluation']);
        }
    }

    public function test_list_preserves_assignment_and_active_trainee_scope(): void
    {
        $mine = $this->trainee();
        $otherTrainer = Trainer::factory()->create([
            'user_id' => User::factory()->create()->id,
            'department_id' => $this->trainer->department_id,
        ]);
        $this->evaluate($this->trainee($otherTrainer));
        $this->trainee(attributes: ['status' => 'completed']);
        $this->getJson('/api/v1/trainee/trainer')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id);
    }

    public function test_query_count_does_not_grow_with_the_number_of_trainees(): void
    {
        $this->evaluate($this->trainee());
        $countQueries = function (): int {
            $this->actingAs(User::find($this->trainer->user_id), 'api');
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $this->getJson('/api/v1/trainee/trainer')->assertOk();
                return count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
        };
        $oneTrainee = $countQueries();
        foreach (range(1, 8) as $index) {
            $this->evaluate($this->trainee());
        }
        $this->assertSame($oneTrainee, $countQueries(), 'Evaluation and indicator relations must be eager loaded.');
    }

    public function test_reevaluation_date_is_the_accepted_decision_time_even_when_the_score_is_unchanged(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-01-10 10:00:00'));
        $trainee = $this->trainee();
        $evaluation = $this->evaluate($trainee, 80);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-01-11 09:00:00'));
        $request = ReevaluationRequest::create([
            'trainee_id' => $trainee->id, 'trainer_id' => $this->trainer->id,
            'evaluation_id' => $evaluation->id, 'status' => 'pending',
            'reason' => 'Please review my evaluation',
        ]);

        $this->getJson('/api/v1/trainee/trainer')->assertOk()
            ->assertJsonPath('data.0.evaluation.evaluation_date', '10-01-2030 10:00')
            ->assertJsonPath('data.0.evaluation.reevaluation_date', null);

        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-01-12 14:30:00'));
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/decision", [
            'decision' => 'accepted',
            'decision_note' => 'Reviewed the feedback',
            ...$this->payload("reevaluation_requests/{$request->id}/form", notes: 'Updated feedback'),
        ])->assertOk()
            ->assertJsonPath('data.decision_note', 'Reviewed the feedback')
            ->assertJsonPath('data.evaluation.reevaluation_date', '12-01-2030 14:30');
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.evaluation.id', $evaluation->id)
            ->assertJsonPath('data.0.evaluation.indicators.0.notice', 'Updated feedback');

        $this->assertSame('80.00', $evaluation->fresh()->score);
        $this->getJson('/api/v1/trainee/trainer')->assertOk()
            ->assertJsonPath('data.0.evaluation.evaluation_date', '10-01-2030 10:00')
            ->assertJsonPath('data.0.evaluation.reevaluation_date', '12-01-2030 14:30')
            ->assertJsonPath('data.0.evaluation.indicators.0.notice', 'Updated feedback');

        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.evaluation_date', '10-01-2030 10:00')
            ->assertJsonPath('data.0.reevaluation_date', '12-01-2030 14:30')
            ->assertJsonPath('data.0.indicators.0.notice', 'Updated feedback');
    }

    public function test_rejected_reevaluation_does_not_display_a_reevaluation_date(): void
    {
        $trainee = $this->trainee();
        $evaluation = $this->evaluate($trainee);
        $request = ReevaluationRequest::create([
            'trainee_id' => $trainee->id, 'trainer_id' => $this->trainer->id,
            'evaluation_id' => $evaluation->id, 'status' => 'pending',
            'reason' => 'Please review my evaluation',
        ]);
        $this->travel(1)->days();
        $previous = $this->getJson("/api/v1/evaluation/trainee/{$trainee->id}")->assertOk()->json('data.0');
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/decision", [
            'decision' => 'rejected',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision_note');
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/decision", [
            'decision' => 'rejected', 'decision_note' => 'Original evaluation stands',
        ])->assertOk()->assertJsonPath('data.decision_note', 'Original evaluation stands');
        $this->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.evaluation', $previous);
        $this->getJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/form")->assertForbidden();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.evaluation_date', $evaluation->created_at->format('d-m-Y H:i'))
            ->assertJsonPath('data.0.reevaluation_date', null);
        $this->assertSame('82.50', $evaluation->fresh()->score);
    }

    public function test_initial_v1_evaluation_calculates_both_scales_and_is_one_time_only(): void
    {
        $trainee = $this->trainee(attributes: ['department_id' => Department::factory()->create()->id]);
        $form = $this->getJson("/api/v1/evaluation/trainee/{$trainee->id}/form")->assertOk()->json('data');
        $this->assertSame($this->trainer->department->name, $form['profile']['department']);
        $this->assertCount(7, $form['criteria']);
        $this->assertSame('Technical Knowledge Acquisition', $form['criteria'][0]['name_en']);
        $this->assertSame('Professional Attitude and Commitment', $form['criteria'][6]['name_en']);
        $payload = $this->payload("trainee/{$trainee->id}/form", [4, 5, 3, 4, 5, 4, 5]);

        $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $payload + [
            'overall_rating' => 1, 'score' => 20, 'weights' => [999],
        ])->assertOk()
            ->assertJsonPath('data.overall_rating', '4.29')
            ->assertJsonPath('data.score', '85.71')
            ->assertJsonPath('data.potential_for_hiring', false)
            ->assertJsonPath('data.indicators.0.rating', 4)
            ->assertJsonPath('data.indicators.0.score', 80)
            ->assertJsonPath('data.profile.department', $this->trainer->department->name);

        $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $payload)->assertForbidden();
        $this->assertDatabaseCount('evaluations', 1);
        $this->assertDatabaseCount('criterias', 7);
        $this->assertDatabaseHas('notifications', ['type' => 'evaluation_completed']);
    }

    public function test_initial_form_and_write_are_limited_to_the_assigned_supervisor(): void
    {
        $trainee = $this->trainee();
        $payload = $this->payload("trainee/{$trainee->id}/form");
        $other = User::factory()->create();
        $other->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        Trainer::factory()->create(['user_id' => $other->id, 'department_id' => $this->trainer->department_id]);
        $this->actingAs($other, 'api');
        $this->getJson("/api/v1/evaluation/trainee/{$trainee->id}/form")->assertForbidden();
        $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $payload)->assertForbidden();
    }

    public function test_migration_rollback_refuses_to_delete_saved_v1_results(): void
    {
        $trainee = $this->trainee();
        $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $this->payload("trainee/{$trainee->id}/form"))->assertOk();
        $migration = require database_path('migrations/2026_12_01_080000_add_evaluation_catalog_and_snapshots.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Evaluation V1 results exist.');
        $migration->down();
    }

    public function test_v1_requires_all_unique_active_criteria_valid_ratings_notes_and_hiring(): void
    {
        $trainee = $this->trainee();
        $url = "/api/v1/evaluation/trainee/{$trainee->id}";
        $valid = $this->payload("trainee/{$trainee->id}/form");
        $cases = [
            'missing' => function (&$payload) { array_pop($payload['answers']); },
            'duplicate' => function (&$payload) { $payload['answers'][1] = $payload['answers'][0]; },
            'unknown' => function (&$payload) { $payload['answers'][0]['criterion_id'] = 99999; },
            'decimal' => function (&$payload) { $payload['answers'][0]['rating'] = 1.5; },
            'out of range' => function (&$payload) { $payload['answers'][0]['rating'] = 6; },
            'missing note' => function (&$payload) { $payload['answers'][0]['rating'] = 1; },
            'whitespace note' => function (&$payload) { $payload['answers'][0]['rating'] = 2; $payload['answers'][0]['note'] = "  	"; },
            'missing hiring' => function (&$payload) { unset($payload['potential_for_hiring']); },
        ];
        foreach ($cases as $case => $change) {
            $payload = $valid;
            $change($payload);
            $this->assertSame(422, $this->postJson($url, $payload)->getStatusCode(), $case);
        }
        $this->assertDatabaseCount('evaluations', 0);
        $this->assertDatabaseCount('criterias', 0);
        $this->assertDatabaseCount('notifications', 0);
        $valid['answers'][0]['rating'] = 1;
        $valid['answers'][0]['note'] = '  Explain the training gap.  ';
        $this->postJson($url, $valid)->assertOk()
            ->assertJsonPath('data.indicators.0.notice', 'Explain the training gap.');
    }

    public function test_catalog_edits_do_not_change_saved_results_and_reevaluation_replaces_the_snapshot(): void
    {
        $trainee = $this->trainee();
        $initialPath = "trainee/{$trainee->id}/form";
        $before = $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $this->payload($initialPath))->assertOk()->json('data');
        $evaluation = Evaluation::findOrFail($before['id']);
        $criterion = EvaluationCriterion::first();
        $snapshot = $evaluation->criteria()->first()->criterion_snapshot;
        $old = $criterion->getRawOriginal();
        unset($old['id']);
        $catalogId = $criterion->id;
        $request = ReevaluationRequest::create([
            'trainee_id' => $trainee->id, 'trainer_id' => $this->trainer->id,
            'evaluation_id' => $evaluation->id, 'status' => 'pending', 'reason' => 'Please review this evaluation',
        ]);
        $path = "reevaluation_requests/{$request->id}/form";
        $url = "/api/v1/evaluation/reevaluation_requests/{$request->id}/decision";
        $stale = $this->payload($path);
        DB::table('evaluation_criteria')->where('id', $catalogId)->update([
            'weight' => '2.5000', 'name_en' => 'Authorized name', 'name_ar' => 'اسم معتمد', 'display_order' => 50,
        ]);
        $this->seed(EvaluationCriteriaSeeder::class);
        $this->assertSame('Authorized name', $criterion->fresh()->name_en);
        $this->assertSame($snapshot, $evaluation->criteria()->first()->criterion_snapshot);
        $this->assertSame($before, $this->getJson("/api/v1/evaluation/trainee/{$trainee->id}")->assertOk()->json('data.0'));
        $this->patchJson($url, $stale + ['decision' => 'accepted', 'decision_note' => 'Reviewed'], ['Accept-Language' => 'ar'])
            ->assertStatus(409)->assertJsonPath('message', __('evaluation.catalog_changed', [], 'ar'));

        DB::table('evaluation_criteria')->where('id', $catalogId)->update(['is_active' => false]);
        $newId = DB::table('evaluation_criteria')->insertGetId(array_replace($old, [
            'code' => 'additional_skill', 'name_en' => 'Additional skill', 'name_ar' => 'مهارة إضافية',
            'weight' => '2.0000', 'display_order' => 0,
        ]));
        $fresh = $this->payload($path, [5, 4, 4, 4, 4, 4, 4]);
        $this->assertSame($newId, $fresh['answers'][0]['criterion_id']);
        $this->patchJson($url, $fresh + ['decision' => 'accepted', 'decision_note' => str_repeat('a', 256)])
            ->assertUnprocessable()->assertJsonValidationErrors('decision_note');
        $this->patchJson($url, $fresh + ['decision' => 'accepted'])
            ->assertOk()->assertJsonPath('data.decision_note', null)
            ->assertJsonPath('data.evaluation.id', $evaluation->id)
            ->assertJsonPath('data.evaluation.overall_rating', '4.25')
            ->assertJsonPath('data.evaluation.score', '85.00')
            ->assertJsonPath('data.evaluation.indicators.0.name', 'Additional skill');
        $this->assertNull($request->fresh()->decision_note);
        $this->patchJson($url, $fresh + ['decision' => 'accepted', 'decision_note' => 'Again'])->assertForbidden();
        $this->assertDatabaseMissing('criterias', ['catalog_criterion_id' => $catalogId]);
        $this->assertDatabaseCount('evaluations', 1);
        $this->assertDatabaseHas('notifications', ['type' => 'reevaluation_completed']);
    }

    public function test_failed_criterion_replacement_rolls_back_the_previous_result_and_request(): void
    {
        $trainee = $this->trainee();
        $evaluation = $this->evaluate($trainee);
        $request = ReevaluationRequest::create([
            'trainee_id' => $trainee->id, 'trainer_id' => $this->trainer->id,
            'evaluation_id' => $evaluation->id, 'status' => 'pending', 'reason' => 'Please review this evaluation',
        ]);
        $this->withoutExceptionHandling();
        Event::listen('eloquent.creating: '.\App\Models\Criteria::class, function () {
            throw new \RuntimeException('Simulated criterion write failure.');
        });
        try {
            $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/decision",
                $this->payload("reevaluation_requests/{$request->id}/form") + ['decision' => 'accepted', 'decision_note' => 'Reviewed']);
            $this->fail('The criterion write must fail.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated criterion write failure.', $error->getMessage());
        }

        $this->assertSame('82.50', $evaluation->fresh()->score);
        $this->assertSame('Attendance', $evaluation->criteria()->sole()->name);
        $this->assertSame('pending', $request->fresh()->status->value);
        $this->assertDatabaseMissing('notifications', ['type' => 'reevaluation_completed']);
    }

    public function test_hiring_is_visible_to_staff_and_absent_from_both_trainee_responses(): void
    {
        $trainee = $this->trainee(attributes: [
            'application_id' => Application::factory()->forProgram($this->program)->create(['status' => 'active'])->id,
        ]);
        $trainee->user->roles()->attach(Role::firstOrCreate(['role' => 'TRAINEE']));
        $payload = $this->payload("trainee/{$trainee->id}/form");
        $payload['potential_for_hiring'] = true;
        $this->postJson("/api/v1/evaluation/trainee/{$trainee->id}", $payload)->assertOk();
        $this->getJson('/api/v1/trainee/trainer')->assertOk()->assertJsonPath('data.0.evaluation.potential_for_hiring', true);

        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.potential_for_hiring', true);
        $this->actingAs($trainee->user, 'api');
        $response = $this->getJson('/api/v1/evaluation/me')->assertOk()->assertJsonPath('data.can_request_reevaluation', true);
        $request = $this->postJson('/api/v1/evaluation/me/reevaluation_request', ['reason' => 'Please review the rating.'])->assertOk();
        foreach ([$response, $request] as $entry) {
            $entry->assertJsonPath('data.evaluation.overall_rating', '4.00')
                ->assertJsonMissingPath('data.evaluation.potential_for_hiring')
                ->assertJsonMissingPath('data.evaluation.indicators.0.weight')
                ->assertJsonMissingPath('data.evaluation.indicators.0.description_en')
                ->assertJsonMissingPath('data.evaluation.indicators.0.criterion_snapshot');
        }
        $request->assertJsonMissingPath('data.created_at');
        $this->getJson('/api/v1/evaluation/allEvaluations')->assertForbidden();

        $savedRequest = ReevaluationRequest::findOrFail($request->json('data.id'));
        $this->actingAs(User::findOrFail($this->trainer->user_id), 'api')
            ->getJson('/api/v1/evaluation/trainer/reevaluation_requests')->assertOk()
            ->assertJsonPath('data.0.created_at', $savedRequest->created_at->toJSON());
    }

    private function payload(string $path, array $ratings = [], ?string $notes = null): array
    {
        $form = $this->getJson("/api/v1/evaluation/{$path}")->assertOk()->json('data');
        $answers = [];
        foreach ($form['criteria'] as $index => $criterion) {
            $answers[] = ['criterion_id' => $criterion['id'], 'rating' => $ratings[$index] ?? 4, 'note' => $notes];
        }

        return ['catalog_token' => $form['catalog_token'], 'answers' => $answers, 'potential_for_hiring' => false];
    }

    public function test_hr_trainee_response_is_unchanged(): void
    {
        $this->evaluate($this->trainee());
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson('/api/v1/trainee')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.evaluation');
    }
}
