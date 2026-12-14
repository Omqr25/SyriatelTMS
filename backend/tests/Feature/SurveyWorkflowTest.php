<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Jobs\CompleteTraineesJob;
use App\Jobs\DeliverInboxPush;
use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Support\FailsAuditInsert;
use Tests\TestCase;

class SurveyWorkflowTest extends TestCase
{
    use FailsAuditInsert;
    use RefreshDatabase;

    private const HR = '/api/v1/hr/surveys';

    private const TRAINEE = '/api/v1/trainee/surveys';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-survey-secret-', 8)]);
        Bus::fake([DeliverInboxPush::class]);
        $this->travelTo(now()->startOfHour());
    }

    public function test_hr_can_publish_anonymous_cohort_survey_and_reuse_its_frozen_form(): void
    {
        $program = TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addMonth()]);
        $otherProgram = TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addMonth()]);
        $hr = $this->user('HR');
        $trainee = $this->enroll($program);
        $otherTrainee = $this->enroll($otherProgram);
        $lateResponder = $this->enroll($program);
        $this->enroll($program, overrides: ['status' => UserStatus::INACTIVE]);

        $this->actingAs($otherTrainee, 'api')->getJson(self::HR)->assertForbidden();
        $this->actingAs($hr, 'api')->getJson(self::HR.'/eligible-count?training_program_id='.$program->id)
            ->assertOk()->assertJsonPath('data.eligible_count', 2);
        $form = [
            'training_program_id' => $program->id,
            'title' => 'Workshop check-in',
            'is_anonymous' => true,
            'duration_value' => 6,
            'duration_unit' => 'h',
            'questions' => [
                ['prompt' => 'What helped?', 'type' => 'text', 'required' => true],
                ['prompt' => 'How clear was it?', 'type' => 'single_choice', 'required' => true,
                    'options' => [['label' => 'Very clear'], ['label' => 'Needs examples']]],
            ],
        ];
        $draft = $this->postJson(self::HR, $form)->assertCreated()->json('data');
        $hrUrl = self::HR.'/'.$draft['id'];
        $traineeUrl = self::TRAINEE.'/'.$draft['id'];
        [$text, $choice] = $draft['questions'];

        $this->putJson($hrUrl, $form + ['expected_revision' => $draft['revision'] + 1])
            ->assertConflict()->assertJsonPath('reason', 'survey_stale');
        $this->postJson($hrUrl.'/publish', ['expected_revision' => $draft['revision'], 'start_mode' => 'now'])
            ->assertOk()->assertJsonPath('data.status', 'open');

        $this->assertDatabaseHas('announcements', [
            'survey_id' => $draft['id'],
            'training_program_id' => $program->id,
        ]);
        $this->assertDatabaseCount('survey_recipients', 2);
        $this->actingAs($otherTrainee, 'api')->getJson($traineeUrl)->assertNotFound();
        $this->actingAs($trainee, 'api')->getJson($traineeUrl)->assertOk();

        $answers = [['question_id' => $text['id'], 'text_value' => 'Hands-on practice']];
        $this->putJson($traineeUrl.'/draft', ['answers' => $answers])->assertOk();
        $draftResponseId = Survey::findOrFail($draft['id'])->responses()->sole()->id;
        $this->postJson($traineeUrl.'/submit', ['answers' => $answers])->assertUnprocessable();
        $answers[] = ['question_id' => $choice['id'], 'option_ids' => [$choice['options'][0]['id']]];
        $this->postJson($traineeUrl.'/submit', ['answers' => $answers])->assertOk();
        $this->postJson($traineeUrl.'/submit', ['answers' => $answers])->assertConflict();
        $this->assertDatabaseHas('survey_responses', [
            'survey_id' => $draft['id'], 'trainee_id' => null, 'status' => 'submitted',
        ]);
        $this->assertDatabaseMissing('survey_responses', ['id' => $draftResponseId]);

        $this->travelTo(Survey::findOrFail($draft['id'])->closes_at);
        $this->actingAs($lateResponder, 'api')->putJson($traineeUrl.'/draft', ['answers' => []])->assertConflict();

        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->actingAs($hr, 'api')->getJson($hrUrl.'/analytics')
            ->assertOk()->assertJsonPath('data.submitted', 1)->assertJsonPath('data.response_rate', 50);
        $this->getJson(self::HR.'/history?scope=same&training_program_id='.$program->id)
            ->assertOk()->assertJsonPath('per_page', 10)->assertJsonPath('data.0.id', $draft['id']);
        $this->assertDatabaseMissing('security_audit_events', ['resource_type' => 'survey']);
        $this->assertAuditRollback(fn () => $this->getJson($hrUrl.'/responses'));
        $this->assertAuditRollback(fn () => $this->getJson($hrUrl.'/export?format=xlsx'));
        $this->getJson($hrUrl.'/responses')->assertOk()->assertJsonPath('data.0.trainee_id', null);
        $this->get($hrUrl.'/export?format=xlsx')->assertOk()->assertDownload();
        foreach (['view', 'download'] as $action) {
            $this->assertDatabaseHas('security_audit_events', [
                'action' => $action, 'resource_type' => 'survey', 'resource_id' => $draft['id'],
                'actor_id' => $hr->id, 'program_id' => $program->id, 'metadata' => '{}',
            ]);
        }

        $otherContext = ['X-Training-Program' => (string) $otherProgram->id];
        $this->getJson($hrUrl, $otherContext)->assertConflict();
        $this->getJson(self::HR.'/history/'.$draft['id'], $otherContext)
            ->assertOk()->assertJsonPath('data.id', $draft['id']);

        $clone = $this->postJson($hrUrl.'/clone', ['training_program_id' => $otherProgram->id], $otherContext)
            ->assertCreated()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.training_program_id', $otherProgram->id)
            ->assertJsonPath('data.source_survey_id', $draft['id'])->json('data');
        $this->assertNotSame($text['id'], $clone['questions'][0]['id']);
        $this->assertSame($text['id'], $clone['questions'][0]['origin_question_id']);
        $this->assertDatabaseCount('survey_responses', 1);
    }

    public function test_only_active_completed_trainees_with_open_exit_surveys_can_sign_in_to_surveys(): void
    {
        $program = TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addWeek()]);
        $hr = $this->user('HR');
        $alumnus = $this->enroll($program, TraineeStatus::COMPLETED);
        $inactive = $this->enroll($program, TraineeStatus::COMPLETED, ['status' => UserStatus::INACTIVE]);
        $form = [
            'training_program_id' => $program->id,
            'title' => 'Exit survey',
            'include_completed_trainees' => true,
            'questions' => [['prompt' => 'What helped?', 'type' => 'text', 'required' => true]],
        ];
        $draft = $this->actingAs($hr, 'api')->postJson(self::HR, $form)->assertCreated()->json('data');
        $this->postJson(self::HR.'/'.$draft['id'].'/publish', [
            'expected_revision' => $draft['revision'],
            'start_mode' => 'now',
        ])->assertOk();
        $this->assertDatabaseMissing('survey_recipients', ['user_id' => $inactive->id]);

        $login = '/api/v1/auth/login';
        $this->postJson($login, ['email' => $inactive->email, 'password' => '12345678'])->assertUnauthorized();

        $token = $this->postJson($login, ['email' => $alumnus->email, 'password' => '12345678'])
            ->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson(self::TRAINEE.'/'.$draft['id'])->assertOk();
        $this->getJson('/api/v1/notification/myNotifications')
            ->assertUnauthorized()->assertJsonPath('data.reason', 'training_program_ended');
    }

    public function test_exit_surveys_continue_after_program_completion_with_survey_only_access(): void
    {
        config(['app.key' => 'survey-workflow-test-key']);
        $program = TrainingProgram::factory()->create([
            'application_end_date' => today()->subDays(3),
            'start_date' => today()->subDay(),
            'end_date' => today(),
        ]);
        $hr = $this->user('HR');
        $alumnus = $this->enroll($program);
        $alreadyInactive = $this->enroll($program, overrides: ['status' => UserStatus::INACTIVE]);
        $form = [
            'training_program_id' => $program->id,
            'title' => 'Exit survey',
            'include_completed_trainees' => true,
            'questions' => [['prompt' => 'What helped?', 'type' => 'text', 'required' => true]],
        ];
        $this->actingAs($hr, 'api');
        $draft = $this->postJson(self::HR, $form)->assertCreated()->json('data');
        $this->postJson(self::HR.'/'.$draft['id'].'/publish', [
            'expected_revision' => $draft['revision'],
            'start_mode' => 'scheduled',
            'opens_at' => $program->completionAt()->addHour()->toIso8601String(),
        ])->assertOk();

        $this->travelTo($program->completionAt()->addHours(2));
        (new CompleteTraineesJob($program))->handle();
        $this->assertSame(UserStatus::INACTIVE, $alumnus->fresh()->status);
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->assertSame('open', Survey::findOrFail($draft['id'])->status->value);
        $this->assertDatabaseMissing('survey_recipients', ['user_id' => $alreadyInactive->id]);

        $this->postJson(self::HR, $form)->assertCreated();
        $this->postJson(self::HR, array_replace($form, ['include_completed_trainees' => false]))->assertConflict();
        $this->app['auth']->forgetGuards();

        $login = '/api/v1/auth/login';
        $this->postJson($login, ['email' => $alreadyInactive->email, 'password' => '12345678'])->assertUnauthorized();
        $token = $this->postJson($login, ['email' => $alumnus->email, 'password' => '12345678'])
            ->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/notification/myNotifications')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->postJson(self::TRAINEE.'/'.$draft['id'].'/submit', [
            'answers' => [['question_id' => $draft['questions'][0]['id'], 'text_value' => 'Practice']],
        ])->assertOk()->assertJsonPath('data.participation_status', 'submitted');
    }

    private function user(string $role, array $overrides = []): User
    {
        $user = User::factory()->create($overrides);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }

    private function enroll(TrainingProgram $program, TraineeStatus $status = TraineeStatus::ACTIVE, array $overrides = []): User
    {
        $user = $this->user('TRAINEE', $overrides);
        $application = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::ACTIVE]);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->for($department)->for($this->user('SUPERVISOR'))->create();
        Trainee::factory()->for($user)->for($application)->for($department)->for($trainer)->create(['status' => $status]);

        return $user;
    }
}
