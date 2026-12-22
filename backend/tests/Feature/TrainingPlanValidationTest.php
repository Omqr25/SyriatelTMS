<?php

namespace Tests\Feature;

use App\Jobs\DeliverInboxPush;
use App\Models\{Application, Department, Program, Role, Task, Trainee, Trainer, TrainingProgram, User};
use App\Services\Training\TrainingProgramService;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class TrainingPlanValidationTest extends TestCase
{
    use RefreshDatabase;

    private TrainingProgram $cycle;
    private array $plan;
    private array $task;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([DeliverInboxPush::class]);
        $supervisor = User::factory()->create();
        $supervisor->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $trainer = Trainer::factory()->create(['user_id' => $supervisor->id, 'department_id' => Department::factory()->create()->id]);
        $this->cycle = TrainingProgram::factory()->create([
            'status' => 'Closed', 'application_start_date' => today()->subDays(20),
            'application_end_date' => today()->subDays(5), 'start_date' => today()->subDay(), 'end_date' => today()->addDays(12),
        ]);
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'TRAINEE']));
        $trainee = Trainee::factory()->create([
            'user_id' => $user->id, 'trainer_id' => $trainer->id, 'department_id' => $trainer->department_id,
            'application_id' => Application::factory()->create(['training_program_id' => $this->cycle->id, 'status' => 'active'])->id,
        ]);
        $this->actingAs($supervisor, 'api')->withHeader('X-Training-Program', (string) $this->cycle->id);
        $this->task = ['name' => 'Exercise', 'deadline' => now()->addDay()->toIso8601String(), 'priority' => 2, 'trainee_ids' => [$trainee->id]];
        $this->plan = [
            'title' => 'Plan', 'description' => 'Training',
            'phases' => [['name' => 'First', 'description' => 'Practice', 'tasks' => [$this->task]]],
        ];
    }

    public function test_recipients_are_unique_only_within_one_task(): void
    {
        $plan = $this->plan;
        $plan['phases'][0]['tasks'][] = $this->task;
        $plan['phases'][] = ['name' => 'Second', 'description' => 'Review', 'tasks' => [$this->task]];
        $invalid = $plan;
        $id = $this->task['trainee_ids'][0];
        $invalid['phases'][1]['tasks'][0]['trainee_ids'][] = $id;
        $response = $this->postJson('/api/v1/program', $invalid)->assertUnprocessable()
            ->assertJsonValidationErrors('phases.1.tasks.0.trainee_ids');
        $this->assertSame('Phase 2, task 1 — Select each trainee only once for this task.',
            $response->json('errors')['phases.1.tasks.0.trainee_ids'][0]);
        $this->assertDatabaseCount('programs', 0);
        $this->postJson('/api/v1/program', $plan)->assertOk();
        $this->assertSame(3, Task::where('trainee_id', $id)->count());
        $url = '/api/v1/task/'.Task::first()->milestone_id.'/tasks';
        $this->postJson($url, ['trainee_ids' => [$id, $id]] + $this->task)->assertUnprocessable();
        $this->postJson($url, $this->task)->assertOk();
        $this->assertDatabaseCount('tasks', 4);
    }

    public function test_current_plan_is_manual_unique_and_uses_only_hr_dates(): void
    {
        $url = '/api/v1/program/ownedPrograms';
        $this->getJson($url)->assertOk()->assertJsonPath('can_create', true)
            ->assertJsonPath('training.id', $this->cycle->id)->assertJsonPath('data', []);
        $this->assertDatabaseCount('programs', 0);
        $this->postJson('/api/v1/program', $this->plan + ['deadline' => today()->toDateString(),
            'training_program_id' => 1])->assertJsonValidationErrors(['deadline', 'training_program_id']);
        $this->postJson('/api/v1/program', $this->plan)->assertOk();
        $plan = Program::sole();
        $plan->update(['deadline' => today()->addDay()->toDateString()]);
        $this->postJson('/api/v1/program', $this->plan)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('can_create', false)
            ->assertJsonPath('data.0.id', $plan->id)
            ->assertJsonPath('data.0.start_date', $this->cycle->start_date->toDateString())
            ->assertJsonPath('data.0.end_date', $this->cycle->end_date->toDateString());
        $task = Task::sole();
        $this->putJson('/api/v1/task/tasks/'.$task->id, ['deadline' => $this->cycle->end_date->copy()->subSecond()->toIso8601String()])->assertOk();
        $this->putJson('/api/v1/task/tasks/'.$task->id, ['deadline' => $this->cycle->end_date->toIso8601String()])->assertJsonValidationErrors('deadline');
        $this->putJson('/api/v1/program/'.$plan->id, ['deadline' => today()->toDateString()])->assertJsonValidationErrors('deadline');
        $this->assertSame(today()->addDay()->toDateString(), $plan->fresh()->deadline);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $plan->replicate()->save();
    }

    public function test_only_training_allows_plan_access_and_draft_writes(): void
    {
        $this->postJson('/api/v1/program', $this->plan)->assertOk();
        $plan = Program::sole();
        $phase = $plan->milestones()->sole();
        foreach ([
            ['start_date' => today()->addDays(3), 'application_end_date' => today()->addDay()],
            ['application_start_date' => today()->addDay()],
            ['start_date' => today(), 'archived_at' => now()],
            ['archived_at' => null, 'drafted_at' => now()],
            ['drafted_at' => null, 'completed_on' => today()],
        ] as $dates) {
            $this->cycle->forceFill($dates)->save();
            $this->getJson('/api/v1/program/ownedPrograms')->assertOk()->assertJsonPath('training', null)
                ->assertJsonPath('data', [])->assertJsonPath('can_create', false);
            $this->getJson('/api/v1/program/'.$plan->id)->assertConflict();
            $this->postJson('/api/v1/program', $this->plan)->assertConflict();
            $this->postJson("/api/v1/task/{$phase->id}/tasks", ['trainee_ids' => []] + $this->task)->assertConflict();
        }
        $this->assertSame($phase->id, Task::sole()->milestone_id);
    }

    public function test_reviews_are_per_owner_and_revision_and_do_not_reschedule_tasks(): void
    {
        $this->postJson('/api/v1/program', $this->plan)->assertOk();
        $plan = Program::sole();
        $task = Task::sole();
        $deadline = $task->deadline;
        $owner = auth('api')->user();
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('role', 'SUPERVISOR')->firstOrFail());
        $trainer = Trainer::factory()->for($other)->for(Department::factory())->create();
        $second = Program::factory()->for($trainer)->for($trainer->department)->for($this->cycle)->create();
        $hr = User::factory()->create();
        $change = fn ($data) => app(TrainingProgramService::class)->update($this->cycle->id,
            $data + ['confirm_date_change' => true, 'expected_revision' => $this->cycle->refresh()->revision], $hr);
        $old = $this->cycle->end_date->toDateString();
        $change(['end_date' => today()->toDateString()]);
        $url = '/api/v1/program/ownedPrograms';
        $this->getJson($url)->assertOk()->assertJsonPath('reviews.0.previous_end', $old)
            ->assertJsonPath('reviews.0.new_end', today()->toDateString())->assertJsonPath('reviews.0.revision', 2);
        $this->assertTrue($task->fresh()->deadline->equalTo($deadline));
        $change(['name' => 'New name']);
        $change(['end_date' => $old]);
        $this->getJson($url)->assertJsonCount(2, 'reviews');
        $ack = "/api/v1/program/{$plan->id}/date-reviews/";
        $this->actingAs($other, 'api')->putJson($ack.'2')->assertForbidden();
        $this->actingAs($owner, 'api')->putJson($ack.'2')->assertOk();
        $this->putJson($ack.'2')->assertOk();
        $this->getJson($url)->assertJsonCount(1, 'reviews')->assertJsonPath('reviews.0.revision', 4);
        $this->putJson($ack.'4')->assertOk();
        $this->getJson($url)->assertJsonPath('reviews', []);
        $this->actingAs($other, 'api')->getJson($url)->assertJsonPath('data.0.id', $second->id)->assertJsonCount(2, 'reviews');
        $change(['start_date' => today()->toDateString()]);
        $this->actingAs($owner, 'api')->getJson($url)->assertJsonPath('reviews.0.revision', 5);
        $this->assertSame($task->id, Task::sole()->id);
    }

    public function test_required_fields_and_multibyte_capacity_on_create_and_update(): void
    {
        $name = str_repeat('س', 100);
        $text = str_repeat('م', 1000);
        $body = ['title' => $name, 'description' => $text, 'phases' => [['name' => $name, 'description' => $text]]];
        $fields = ['title', 'description', 'phases.0.name', 'phases.0.description'];
        $url = '/api/v1/program';
        foreach (['postJson', 'putJson'] as $method) {
            $missing = $long = $body;
            foreach ($fields as $key) {
                data_set($missing, $key, '');
                data_set($long, $key, data_get($body, $key).'س');
            }
            $this->$method($url, $missing)->assertUnprocessable()->assertJsonValidationErrors($fields);
            $this->$method($url, $long)->assertUnprocessable()->assertJsonValidationErrors($fields);
            $this->$method($url, $body)->assertOk();
            $plan = Program::sole();
            $phase = $plan->milestones()->sole();
            $this->assertSame([$name, $text, $name, $text], [$plan->title, $plan->description, $phase->name, $phase->description]);
            $url .= '/'.$plan->id;
            $body['phases'][0]['id'] = $phase->id;
        }
    }

    public function test_only_staging_is_limited_to_fifty_tasks_per_phase(): void
    {
        $plan = $this->plan;
        $draft = ['trainee_ids' => []] + $this->task;
        $plan['phases'][0]['tasks'] = array_fill(0, 51, $draft);
        $this->postJson('/api/v1/program', $plan)->assertUnprocessable()->assertJsonValidationErrors('phases.0.tasks');
        array_pop($plan['phases'][0]['tasks']);
        $plan['phases'][] = ['name' => 'Second', 'description' => 'More', 'tasks' => [$draft]];
        $this->postJson('/api/v1/program', $plan)->assertOk();
        $phase = Program::sole()->milestones()->orderBy('id')->first();
        $this->postJson('/api/v1/task/'.$phase->id.'/tasks', $draft)->assertOk();
        $this->assertSame(51, $phase->tasks()->count());
    }

    public function test_nested_messages_locate_the_task_and_a_late_task_rolls_back_the_plan(): void
    {
        $plan = $this->plan;
        $plan['phases'][0]['tasks'][] = ['subtasks' => [['title' => '', 'completed' => false]]] + $this->task;
        foreach (['ar' => 'المرحلة 1، المهمة 2', 'en' => 'Phase 1, task 2'] as $locale => $label) {
            $response = $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/program', $plan)->assertUnprocessable();
            $message = $response->json('errors')['phases.0.tasks.1.subtasks.0.title'][0];
            $this->assertStringContainsString($label, $message);
            $this->assertStringContainsString('255', $message);
            $this->assertStringNotContainsString('phases.', $message);
        }
        $plan['phases'][0]['tasks'][1] = ['deadline' => $this->cycle->end_date->toIso8601String()] + $this->task;
        $r = $this->postJson('/api/v1/program', $plan)->assertUnprocessable();
        $this->assertStringContainsString('Phase 1, task 2', $r->json('errors')['phases.0.tasks.1.deadline'][0]);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('programs', 0);
    }

    public function test_task_instructions_limit_applies_to_create_update_and_staging(): void
    {
        $valid = str_repeat('م', 2000);
        $tooLong = $valid.'س';

        $plan = $this->plan;
        $plan['phases'][0]['tasks'][0]['instructions'] = $tooLong;
        $response = $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/program', $plan)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phases.0.tasks.0.instructions');
        $this->assertStringContainsString('2,000', $response->json('errors')['phases.0.tasks.0.instructions'][0]);
        $this->assertDatabaseCount('tasks', 0);

        $plan['phases'][0]['tasks'][0]['instructions'] = $valid;
        $this->postJson('/api/v1/program', $plan)->assertOk();
        $task = Task::sole();
        $this->assertSame($valid, $task->instructions);

        $storeUrl = '/api/v1/task/'.$task->milestone_id.'/tasks';
        $this->withHeader('Accept-Language', 'ar')->postJson($storeUrl, ['instructions' => $tooLong] + $this->task)
            ->assertUnprocessable()
            ->assertJsonPath('errors.instructions.0', __('plan_validation.task', [], 'ar')['instructions.max']);
        $this->postJson($storeUrl, ['instructions' => $valid] + $this->task)->assertOk();

        $updateUrl = '/api/v1/task/tasks/'.$task->id;
        $this->putJson($updateUrl, ['instructions' => $tooLong])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('instructions');
        $updated = str_repeat('س', 2000);
        $this->putJson($updateUrl, ['instructions' => $updated])->assertOk();
        $this->assertSame($updated, $task->refresh()->instructions);
    }
}
