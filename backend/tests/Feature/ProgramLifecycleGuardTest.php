<?php

namespace Tests\Feature;

use App\Enums\TrainingProgramOperation as Operation;
use App\Enums\TrainingProgramPhase as Phase;
use App\Exceptions\ProgramLifecycleConflict;
use App\Models\Application;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\ProgramLifecycleGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\TestCase;

class ProgramLifecycleGuardTest extends TestCase
{
    use UsesIsolatedForwardMigrations;

    private const DATES = [
        'application_start_date' => '2030-01-10',
        'application_end_date' => '2030-01-20',
        'start_date' => '2030-02-01',
        'end_date' => '2030-02-28',
    ];

    public static function calendar(): array
    {
        return [
            ['2030-01-09 20:59:59', Phase::Upcoming, [Operation::Setup, Operation::EditCalendar, Operation::Prepare]],
            ['2030-01-09 21:00:00', Phase::RegistrationOpen, [Operation::Setup, Operation::EditCalendar, Operation::Apply, Operation::Recruit]],
            ['2030-01-20 20:59:59', Phase::RegistrationOpen, [Operation::Setup, Operation::EditCalendar, Operation::Apply, Operation::Recruit]],
            ['2030-01-20 21:00:00', Phase::RegistrationClosed, [Operation::Setup, Operation::EditCalendar, Operation::Recruit]],
            ['2030-01-31 21:00:00', Phase::InProgress, [Operation::Setup, Operation::EditCalendar, Operation::Recruit, Operation::Train]],
            ['2030-02-28 20:59:59', Phase::InProgress, [Operation::Setup, Operation::EditCalendar, Operation::Recruit, Operation::Train]],
            ['2030-02-28 21:00:00', Phase::Completed, []],
        ];
    }

    #[DataProvider('calendar')]
    public function test_operations_follow_the_damascus_calendar(string $utcTime, Phase $phase, array $allowed): void
    {
        $this->travelTo(CarbonImmutable::parse($utcTime, 'UTC'));
        $program = new TrainingProgram(self::DATES);
        $guard = app(ProgramLifecycleGuard::class);
        $this->assertSame($phase, $program->lifecyclePhase());

        foreach (Operation::cases() as $operation) {
            $expected = in_array($operation, $allowed, true)
                ? null
                : ($phase === Phase::Completed ? 'PROGRAM_COMPLETED' : 'INVALID_PROGRAM_PHASE');
            $this->assertSame($expected, $guard->denial($program, $operation));
        }
    }

    public function test_guard_distinguishes_draft_archive_and_context_mismatch(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-15', TrainingProgram::TIMEZONE));
        $program = new TrainingProgram(self::DATES);
        $program->id = 10;
        $guard = app(ProgramLifecycleGuard::class);

        $program->drafted_at = now();
        $guard->ensureAllowed($program, Operation::Prepare, 10);
        $this->assertSame('INVALID_PROGRAM_PHASE', $guard->denial($program, Operation::Apply, 10));
        $program->drafted_at = null;
        $program->archived_at = now();
        $this->assertSame(Phase::RegistrationOpen, $program->lifecyclePhase());
        $this->assertSame('PROGRAM_ARCHIVED', $guard->denial($program, Operation::Apply, 10));

        $this->expectException(ProgramLifecycleConflict::class);
        $this->expectExceptionMessage(__('training_program.lifecycle_program_context_mismatch'));
        $guard->ensureAllowed($program, Operation::Apply, 20);
    }

    public function test_cutoff_is_persisted_without_enrollments_and_survives_archive_restore(): void
    {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2030-02-28 23:59:59', TrainingProgram::TIMEZONE));
        $program = TrainingProgram::factory()->create(self::DATES + ['status' => 'Closed']);
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertNull($program->fresh()->completed_on);

        $this->travel(1)->seconds();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertSame('2030-03-01', $program->fresh()->completed_on->toDateString());

        // Simulate a later data repair outside normal calendar editing.
        $program->update(['end_date' => '2030-03-31']);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $url = '/api/v1/training_program/'.$program->id;
        $this->travelTo(CarbonImmutable::parse('2030-03-07 23:59:59', TrainingProgram::TIMEZONE));
        $this->getJson($url.'/archive-readiness')->assertOk()
            ->assertJsonPath('data.can_archive', false)
            ->assertJsonPath('data.blockers', ['EVALUATION_WINDOW_OPEN']);
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertConflict();
        $this->travel(1)->seconds();
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.can_archive', true);
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertOk()
            ->assertJsonPath('data.phase', 'archived')
            ->assertJsonPath('data.lifecycle_phase', 'completed')
            ->assertJsonPath('data.evaluation_closes_at', '2030-03-08T00:00:00+03:00');
        $this->postJson($url.'/restore', ['expected_revision' => 2])->assertOk()
            ->assertJsonPath('data.phase', 'completed')
            ->assertJsonPath('data.completion_at', '2030-03-01T00:00:00+03:00');
    }

    public function test_legacy_activation_route_uses_the_applications_program_and_localizes_archive_denial(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-21', TrainingProgram::TIMEZONE));
        Queue::fake();
        $program = TrainingProgram::factory()->create(self::DATES + ['archived_at' => now()]);
        TrainingProgram::factory()->create(self::DATES);
        $target = Application::factory()->accepted()->forProgram($program)->create();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));

        $this->actingAs($hr, 'api')->getJson('/api/v1/application/activateTrainee/'.$target->id, ['Accept-Language' => 'ar'])
            ->assertConflict()->assertJsonPath('code', 'PROGRAM_ARCHIVED')
            ->assertJsonPath('message', __('training_program.lifecycle_program_archived', locale: 'ar'));
        $this->assertDatabaseMissing('trainees', ['application_id' => $target->id]);
        $this->assertDatabaseMissing('users', ['email' => $target->email]);
    }
}
