<?php

namespace Tests\Feature;

use App\Models\{Application, Department, Role, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrTraineeSearchTest extends TestCase
{
    use RefreshDatabase;

    private Trainer $trainer;
    private TrainingProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $this->trainer = Trainer::factory()->create([
            'user_id' => User::factory()->create()->id,
            'department_id' => Department::factory()->create()->id,
        ]);
        $this->program = TrainingProgram::factory()->create([
            'status' => 'Closed',
            'application_start_date' => today()->subDays(20),
            'application_end_date' => today()->subDays(10),
            'start_date' => today()->subDay(),
            'end_date' => today()->addDays(20),
        ]);
    }

    private function enroll(string $name, string $status = 'active', ?TrainingProgram $program = null): Trainee
    {
        return Trainee::factory()->create([
            'user_id' => User::factory()->create(['name' => $name])->id,
            'trainer_id' => $this->trainer->id,
            'department_id' => $this->trainer->department_id,
            'application_id' => Application::factory()->forProgram($program ?? $this->program)->create()->id,
            'status' => $status,
        ]);
    }

    public function test_search_works_after_registration_closes_and_across_active_cohorts(): void
    {
        $trainee = $this->enroll('UniqueSearch Person');
        $otherProgram = TrainingProgram::factory()->create(['status' => 'Open']);
        $other = $this->enroll('UniqueSearch Other', 'active', $otherProgram);
        $this->enroll('UniqueSearch Fired', 'fired');
        $this->enroll('UniqueSearch Completed', 'completed');

        $this->getJson('/api/v1/trainee?search=UniqueSearch')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/trainee?search='.urlencode($trainee->user->email))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trainee->id);
        $this->getJson('/api/v1/trainee?search='.$other->id)
            ->assertOk()->assertJsonFragment(['id' => $other->id]);
        $this->getJson('/api/v1/trainee?search=NoSuchTrainee98765')
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);

        $otherProgram->update(['status' => 'Closed']);
        $this->getJson('/api/v1/trainee?search=UniqueSearch')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_sorting_uses_display_fields_before_pagination_and_rejects_unknown_fields(): void
    {
        $first = $this->enroll('Alpha');
        $second = $this->enroll('Zulu');
        $url = '/api/v1/trainee?limit=1';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $second->id);
        $this->getJson("$url&sort=name&direction=asc")->assertOk()->assertJsonPath('data.0.id', $first->id);
        $this->getJson("$url&sort=name&direction=desc&page=2")->assertOk()->assertJsonPath('data.0.id', $first->id);
        foreach (['email', 'department', 'supervisor', 'status', 'id'] as $field) {
            $this->getJson("$url&sort=$field&direction=asc")->assertOk()->assertJsonCount(1, 'data');
        }
        $this->getJson("$url&sort=password&direction=invalid")->assertJsonValidationErrors(['sort', 'direction']);
    }

    public function test_search_pagination_is_stable_and_validated(): void
    {
        foreach (range(1, 12) as $index) {
            $this->enroll('PageTest '.$index);
        }
        $first = $this->getJson('/api/v1/trainee?search=PageTest&page=1')
            ->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.total_pages', 2)->json('data');
        $second = $this->getJson('/api/v1/trainee?search=PageTest&page=2')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.current_page', 2)->json('data');
        $this->assertEmpty(array_intersect(array_column($first, 'id'), array_column($second, 'id')));
        $this->getJson('/api/v1/trainee?search=PageTest&limit=101')->assertUnprocessable();
        $this->getJson('/api/v1/trainee?page=0')->assertUnprocessable();
    }
}
