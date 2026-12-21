<?php

namespace Tests\Feature;

use App\Jobs\DeliverInboxPush;
use App\Models\{Application, Department, Program, Role, Task, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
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
            'title' => 'Plan', 'description' => 'Training', 'deadline' => today()->addDays(7)->toDateString(),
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

    public function test_cycle_end_is_rechecked_inside_create_and_edit_transactions(): void
    {
        $shorten = true;
        Event::listen(TransactionBeginning::class, function () use (&$shorten) {
            if ($shorten) {
                $shorten = false;
                TrainingProgram::whereKey($this->cycle->id)->update(['end_date' => today()->addDays(6)]);
            }
        });

        $this->postJson('/api/v1/program', $this->plan)->assertUnprocessable()->assertJsonValidationErrors('deadline');
        $this->assertDatabaseCount('programs', 0);
        $this->postJson('/api/v1/program', $this->plan)->assertOk();
        $plan = Program::sole();
        $shorten = true;
        $this->putJson('/api/v1/program/'.$plan->id, [
            'title' => 'Changed', 'description' => 'Updated', 'deadline' => today()->addDays(8)->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('deadline');
        $this->assertSame('Plan', $plan->refresh()->title);
    }

    public function test_create_and_edit_follow_the_owning_cycle_instead_of_open_registration(): void
    {
        $other = TrainingProgram::factory()->create([
            'status' => 'Open', 'application_start_date' => today()->subDays(3), 'application_end_date' => today()->addDay(),
            'start_date' => today()->addDays(2), 'end_date' => today()->addDays(5),
        ]);
        $late = ['deadline' => today()->addDays(12)->toDateString()] + $this->plan;
        $other->update(['end_date' => today()->addDays(30)]);
        $this->postJson('/api/v1/program', $late)->assertUnprocessable()
            ->assertJsonPath('errors.deadline.0', __('plan_validation.cycle_end', ['date' => $late['deadline']]));
        $other->update(['end_date' => today()->addDays(5)]);
        $this->postJson('/api/v1/program', $this->plan)->assertOk();
        $plan = Program::sole();
        $this->assertEquals($this->cycle->id, $plan->training_program_id);
        $url = '/api/v1/program/'.$plan->id;
        $this->withoutHeader('X-Training-Program');
        $fields = ['title' => 'Revised', 'description' => 'Updated'];
        $this->putJson($url, $fields + ['deadline' => today()->addDays(8)->toDateString()])->assertOk();
        $other->update(['end_date' => today()->addDays(30)]);
        $this->withHeader('Accept-Language', 'ar')->putJson($url, $fields + ['deadline' => today()->addDays(13)->toDateString()])
            ->assertUnprocessable()->assertJsonPath('errors.deadline.0', __('plan_validation.cycle_end', ['date' => $late['deadline']], 'ar'));
        $this->assertSame(today()->addDays(8)->toDateString(), $plan->fresh()->deadline);
    }

    public function test_required_fields_and_multibyte_capacity_on_create_and_update(): void
    {
        $name = str_repeat('س', 100);
        $text = str_repeat('م', 1000);
        $body = ['title' => $name, 'description' => $text, 'phases' => [['name' => $name, 'description' => $text]]];
        $body['deadline'] = $this->plan['deadline'];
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
            unset($body['deadline']);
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
        $plan['phases'][0]['tasks'][1] = ['deadline' => now()->addDays(8)->toIso8601String()] + $this->task;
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
