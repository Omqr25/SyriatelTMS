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
            'start_date' => today()->toDateString(),
            'title' => 'Plan', 'description' => 'Training', 'deadline' => today()->addDays(7)->toDateString(),
            'phases' => [['name' => 'First', 'description' => 'Practice', 'tasks' => [$this->task]]],
        ];
    }

    private function range(int $start, int $end): array
    {
        return [
            'start_date' => today()->addDays($start)->toDateString(),
            'deadline' => today()->addDays($end)->toDateString(),
            'phases' => [['name' => 'Practice', 'description' => 'Test phase']],
        ] + $this->plan;
    }

    public function test_inclusive_ranges_are_validated_on_create_and_partial_edits(): void
    {
        $url = '/api/v1/program';
        $missing = $this->range(2, 4);
        unset($missing['start_date']);
        $this->postJson($url, $missing)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        foreach ([[-1, 2], [4, 3], [0, 0], [1, 12]] as [$start, $end]) {
            $this->postJson($url, $this->range($start, $end))->assertUnprocessable();
        }
        $first = $this->postJson($url, $this->range(2, 4))->assertOk()->json('data.id');
        foreach ([[0, 2], [4, 5], [2, 4], [3, 3], [1, 6]] as [$start, $end]) {
            $this->postJson($url, $this->range($start, $end))->assertUnprocessable()
                ->assertJsonPath('errors.start_date.0', __('plan_validation.overlap'));
        }
        $this->postJson($url, $this->range(0, 1))->assertOk();
        $this->postJson($url, $this->range(5, 5))->assertOk();
        $this->postJson($url, $this->range(6, 11))->assertOk();
        $fields = ['title' => 'Revised', 'description' => 'Training'];
        $this->putJson("$url/$first", $fields + ['deadline' => $this->range(2, 5)['deadline']])->assertUnprocessable();
        $this->putJson("$url/$first", $fields + ['start_date' => $this->range(1, 4)['start_date']])->assertUnprocessable();
        $this->travel(3)->days();
        $this->putJson("$url/$first", $fields + ['start_date' => today()->subDay()->toDateString()])->assertOk();
        $this->assertDatabaseCount('programs', 4);
    }

    public function test_cycle_picker_prefers_training_then_open_registration_and_preserves_old_links(): void
    {
        $url = '/api/v1/program/ownedPrograms';
        $id = $this->postJson('/api/v1/program', $this->range(2, 4))->assertOk()->json('data.id');
        $this->withoutHeader('X-Training-Program');
        $registration = TrainingProgram::factory()->recruiting()->create();
        TrainingProgram::factory()->recruiting()->create(['application_start_date' => today()->addDay()]);
        TrainingProgram::factory()->recruiting()->create(['application_end_date' => today()->subDay()]);
        TrainingProgram::factory()->recruiting()->create(['drafted_at' => now()]);
        TrainingProgram::factory()->recruiting()->create(['archived_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonPath('cycle_id', $this->cycle->id)
            ->assertJsonCount(2, 'cycles')->assertJsonPath('data.0.id', $id);
        $this->getJson("$url?training_program_id=$registration->id")->assertOk()
            ->assertJsonPath('cycle_id', $registration->id)->assertJsonCount(0, 'data');

        $this->cycle->forceFill(['completed_on' => today()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('cycle_id', $registration->id)
            ->assertJsonCount(1, 'cycles')->assertJsonPath('cycles.0.id', $registration->id);
        $this->getJson("$url?program=$id")->assertOk()->assertJsonPath('cycle.id', $this->cycle->id)
            ->assertJsonPath('data.0.id', $id)->assertJsonCount(1, 'cycles')
            ->assertJsonPath('cycles.0.id', $registration->id);
        $registration->forceFill(['archived_at' => now()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('cycle_id', null)
            ->assertJsonCount(0, 'cycles')->assertJsonCount(0, 'data')->assertJsonPath('can_create', false);
    }

    public function test_plans_are_scoped_by_owner_and_cycle_including_deep_links(): void
    {
        $url = '/api/v1/program';
        $id = $this->postJson($url, $this->range(2, 4))->assertOk()->json('data.id');
        $plan = Program::findOrFail($id);
        $other = TrainingProgram::factory()->create(['start_date' => today()->addDays(2), 'end_date' => today()->addDays(10)]);
        $this->withHeader('X-Training-Program', (string) $other->id);
        $this->postJson($url, $this->range(1, 4))->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $second = $this->postJson($url, $this->range(2, 4))->assertOk()->json('data.id');
        $this->getJson("$url/ownedPrograms")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second)->assertJsonPath('can_create', true);
        $this->getJson("$url/$id")->assertConflict();
        $this->putJson("$url/$id", $this->range(2, 4))->assertConflict();
        $this->deleteJson("$url/$id")->assertConflict();
        $this->withoutHeader('X-Training-Program')->getJson("$url/ownedPrograms?program=$second")
            ->assertOk()->assertJsonPath('cycle_id', $other->id);
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        Trainer::factory()->create(['user_id' => $user->id, 'department_id' => $plan->department_id]);
        $this->actingAs($user, 'api')->withHeader('X-Training-Program', (string) $this->cycle->id);
        $this->getJson("$url/$id")->assertForbidden();
        $this->getJson("$url/ownedPrograms")->assertJsonCount(0, 'data');
        $this->postJson($url, $this->range(2, 4))->assertOk();
    }

    public function test_active_plan_and_dashboard_roll_over_at_damascus_midnight_and_clear_in_gaps(): void
    {
        $first = $this->postJson('/api/v1/program', $this->plan)->assertOk()->json('data.id');
        $next = $this->postJson('/api/v1/program', $this->range(8, 9))->assertOk()->json('data.id');
        $third = $this->postJson('/api/v1/program', $this->range(11, 11))->assertOk()->json('data.id');
        $task = Task::sole();
        $trainee = Trainee::findOrFail($task->trainee_id);
        $this->actingAs($trainee->user, 'api');
        $midnight = today(TrainingProgram::TIMEZONE)->addDays(8);
        $this->travelTo($midnight->copy()->subSecond());
        $this->getJson('/api/v1/myProgram')->assertOk()->assertJsonPath('data.id', $first);
        $this->getJson('/api/v1/dashboard/trainee')->assertJsonPath('data.assigned_tasks_count', 1);
        $this->travelTo($midnight);
        $this->getJson('/api/v1/myProgram')->assertOk()->assertJsonPath('data.id', $next);
        $this->getJson('/api/v1/dashboard/trainee')->assertJsonPath('data.assigned_tasks_count', 0);
        $this->travelTo($midnight->copy()->addDays(2));
        $this->getJson('/api/v1/myProgram')->assertNotFound();
        $this->getJson('/api/v1/dashboard/trainee')->assertJsonPath('data.open_tasks_count', 0);
        $this->travelTo($midnight->copy()->addDays(3));
        $this->getJson('/api/v1/myProgram')->assertOk()->assertJsonPath('data.id', $third);
        $this->assertSame($first, $task->fresh()->milestone->program_id);
    }

    public function test_undated_legacy_plan_can_be_backfilled_without_moving_tasks(): void
    {
        $url = '/api/v1/program';
        $id = $this->postJson($url, $this->plan)->assertOk()->json('data.id');
        $task = Task::sole();
        Program::findOrFail($id)->update(['start_date' => null]);
        $this->postJson($url, $this->range(8, 10))->assertUnprocessable()
            ->assertJsonPath('errors.start_date.0', __('plan_validation.missing_dates'));
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('data.start_date', null);
        $fields = ['title' => 'Original', 'description' => 'Training'];
        $this->putJson("$url/$id", $fields + ['start_date' => today()->subDay()->toDateString()])->assertOk();
        $next = $this->postJson($url, $this->range(8, 10))->assertOk()->json('data.id');
        $this->deleteJson("$url/$next")->assertOk();
        $this->deleteJson("$url/$id")->assertUnprocessable();
        $this->assertSame($task->getRawOriginal('deadline'), $task->fresh()->getRawOriginal('deadline'));
        $this->assertSame($id, $task->fresh()->milestone->program_id);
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
        $body['start_date'] = $this->plan['start_date'];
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
}
