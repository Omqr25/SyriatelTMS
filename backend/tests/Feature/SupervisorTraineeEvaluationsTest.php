<?php

namespace Tests\Feature;

use App\Models\{Application, Department, Evaluation, ReevaluationRequest, Role, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupervisorTraineeEvaluationsTest extends TestCase
{
    use RefreshDatabase;

    private Trainer $trainer;
    private TrainingProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $this->program = TrainingProgram::factory()->create(['status' => 'Open']);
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
        $evaluated = $this->trainee();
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
        $evaluation = $this->evaluate($trainee);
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
            'indicators' => [['name' => 'Attendance', 'score' => 82.5, 'notice' => 'Updated feedback']],
        ])->assertOk()
            ->assertJsonPath('data.evaluation.reevaluation_date', '12-01-2030 14:30');

        $this->assertSame('82.50', $evaluation->fresh()->score);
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
        $this->patchJson("/api/v1/evaluation/reevaluation_requests/{$request->id}/decision", [
            'decision' => 'rejected', 'decision_note' => 'Original evaluation stands',
        ])->assertOk();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson('/api/v1/evaluation/allEvaluations')->assertOk()
            ->assertJsonPath('data.0.evaluation_date', $evaluation->created_at->format('d-m-Y H:i'))
            ->assertJsonPath('data.0.reevaluation_date', null);
        $this->assertSame('82.50', $evaluation->fresh()->score);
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
