<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Services\Training\GuestApplicationSession;
use App\Models\ApplicationAnswer;
use App\Models\ApplicationForm;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\File\FileStorageService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ApplicationFormsTest extends TestCase
{
    use RefreshDatabase;

    private const APPLY = '/api/v1/application';

    private const OPEN_PROGRAM = '/api/v1/training_program/openProgram';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2030, 1, 1)->startOfDay());
        Storage::fake('private');
    }

    private function program(int $daysUntilOpen = 5): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => today()->addDays($daysUntilOpen),
            'application_end_date' => today()->addDays($daysUntilOpen + 5),
            'start_date' => today()->addDays($daysUntilOpen + 6),
            'end_date' => today()->addDays($daysUntilOpen + 25),
            'status' => 'Closed',
        ]);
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
        return "/api/v1/training_program/{$program->id}/application-form";
    }

    private function saveForm(TrainingProgram $program, array $questions, int $revision = 0): array
    {
        return $this->putJson($this->url($program), [
            'expected_revision' => $revision,
            'questions' => $questions,
        ])->assertOk()->json('data');
    }

    private function publishedForm(TrainingProgram $program, array $questions): array
    {
        $this->login();
        $draft = $this->saveForm($program, $questions);

        return $this->postJson($this->url($program).'/publish', [
            'expected_revision' => $draft['revision'],
        ])->assertOk()->assertJsonPath('data.can_edit', false)->json('data.form');
    }

    private static function question(string $type, array $properties = []): array
    {
        return $properties + ['prompt' => "Answer for $type", 'type' => $type, 'required' => true];
    }

    private function fixedFields(TrainingProgram $program): array
    {
        $pdf = fn () => \Tests\Support\PdfUpload::make('document.pdf');

        return [
            'training_program_id' => $program->id,
            'full_name' => 'Test Applicant',
            'email' => 'applicant@example.net',
            'phone_number' => '0945123456',
            'birth_date' => '2000-01-01',
            'city' => 'damascus',
            'year_of_study' => 'graduated',
            'gpa' => 90,
            'commitment' => true,
            'previous_training' => false,
            'how_heard' => 'social media',
            'home_address' => 'Damascus',
            'university' => 'Damascus University',
            'field_of_study' => 'IT & Software Engineering',
            'academic_major' => 'IT',
            'technical_skills' => 'Programming',
            'national_id_number' => '12345678901',
            'cv' => $pdf(),
            'national_id' => $pdf(),
            'academic_qualification' => $pdf(),
            'personal_photo' => $pdf(),
        ];
    }

    private function getApplicationForm()
    {
        return $this->getJson(self::OPEN_PROGRAM.'?include=application_form', [
            'X-Application-Session' => GuestApplicationSession::issue(),
        ]);
    }

    private function submit(TrainingProgram $program, array $data = [])
    {
        $this->withHeader('X-Application-Session', GuestApplicationSession::issue());
        return $this->post(self::APPLY, $data + $this->fixedFields($program), ['Accept' => 'application/json']);
    }

    public function test_a5_guest_submission_consumes_the_session_without_an_account(): void
    {
        $program = $this->program(0);
        $headers = ['X-Application-Session' => GuestApplicationSession::issue()];
        $this->assertGuest('api');
        $this->postJson(self::APPLY, $this->fixedFields($program), $headers)
            ->assertCreated()->assertExactJson(['message' => __('application.create'), 'data' => null]);
        $this->postJson(self::APPLY, $this->fixedFields($program), $headers)
            ->assertForbidden()->assertExactJson(['reason' => 'application_verification_required']);
        $this->assertDatabaseCount('applications', 1);
    }

    public function test_verified_application_contacts_are_unique_within_the_intake(): void
    {
        $program = $this->program(0);
        $other = $this->program();
        $fields = $this->fixedFields($program);
        Application::factory()->forProgram($other)->create([
            'email' => $fields['email'], 'phone_number' => $fields['phone_number'],
        ]);
        config(['services.turnstile' => ['secret' => 'test-secret', 'hostname' => 'guest.example.org']]);
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
            'success' => true, 'hostname' => 'guest.example.org', 'action' => 'trainee_register',
        ])]);
        $session = $this->postJson(self::APPLY.'/verify', ['cf-turnstile-response' => 'fresh'])
            ->assertOk()->json('session');
        $headers = ['X-Application-Session' => $session];
        $this->postJson(self::APPLY, [], $headers)->assertUnprocessable();
        $this->postJson(self::APPLY, $fields, $headers)->assertCreated();
        $this->postJson(self::APPLY, [], $headers)->assertForbidden();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['secret'] === 'test-secret' && $request['response'] === 'fresh');

        $this->submit($program, [
            'email' => strtoupper($fields['email']), 'national_id_number' => '98765432101',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone_number']);
    }

    public function test_guest_cannot_reuse_a_national_id_across_intakes(): void
    {
        $program = $this->program(0);
        $source = Application::factory()->forProgram($this->program())->create(['national_id_number' => '01234567890']);
        $this->submit($program, [
            'national_id_number' => $source->national_id_number,
            'applicant_identity_id' => $source->applicant_identity_id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['national_id_number']);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('applicant_identities', 1);
    }

    public function test_intake_lock_rechecks_contacts_before_inserting(): void
    {
        $program = $this->program(0);
        $fields = $this->fixedFields($program);
        Application::factory()->forProgram($program)->create(['email' => strtoupper($fields['email'])]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\Training\ApplicationService::class)->create($fields, GuestApplicationSession::issue());
    }

    public function test_guest_birth_date_has_an_upper_age_limit_and_keeps_the_existing_minimum(): void
    {
        $program = $this->program(0);

        $this->withHeader('Accept-Language', 'en')->submit($program, ['birth_date' => '1580-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('birth_date')
            ->assertJsonPath('errors.birth_date.0', 'Enter a date of birth within the last 120 years.');
        $this->withHeader('Accept-Language', 'ar')->submit($program, ['birth_date' => '1909-12-31'])
            ->assertUnprocessable()->assertJsonPath('errors.birth_date.0', 'أدخل تاريخ ميلاد يقع ضمن السنوات الـ120 الماضية.');
        $this->withHeader('Accept-Language', 'en')->submit($program, ['birth_date' => '2010-01-01'])
            ->assertUnprocessable()->assertJsonPath('errors.birth_date.0', 'Applicants must be older than 20 years.');
        $this->submit($program, ['birth_date' => '2030-01-02'])
            ->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        $this->submit($program, ['birth_date' => '1909-12-31T23:59:59-12:00'])
            ->assertUnprocessable()->assertJsonPath('errors.birth_date.0', 'Enter a valid date of birth.');
        $this->assertDatabaseCount('applications', 0);

        $this->travel(1)->minute();
        $this->submit($program, ['birth_date' => '1910-01-01'])->assertCreated();
        $this->assertDatabaseCount('applications', 1);
    }

    public function test_guest_submission_and_hr_history_use_the_original_form_and_all_four_value_shapes(): void
    {
        $program = $this->program();
        $form = $this->publishedForm($program, [
            self::question('number', ['min_value' => '0']),
            self::question('text'),
            self::question('single_choice', ['options' => ['One', 'Two']]),
            self::question('multiple_choice', ['options' => ['Alpha', 'Beta', 'Gamma']]),
            self::question('text', ['prompt' => 'Optional', 'required' => false]),
        ]);
        [$number, $text, $single, $multiple] = $form['questions'];
        $this->getApplicationForm()->assertNotFound();
        $this->travelTo($program->application_start_date);
        $this->getJson(self::OPEN_PROGRAM)->assertOk()->assertJsonMissingPath('data.application_form');
        $this->getApplicationForm()->assertOk()
            ->assertJsonPath('data.application_form', $form);

        $data = [
            'application_form_id' => $form['id'],
            'answers' => json_encode([
                ['question_id' => $number['id'], 'numeric_value' => '0'],
                ['question_id' => $text['id'], 'text_value' => '  A meaningful answer  '],
                ['question_id' => $single['id'], 'option_ids' => [$single['options'][1]['id']]],
                ['question_id' => $multiple['id'], 'option_ids' => [$multiple['options'][2]['id'], $multiple['options'][0]['id']]],
            ], JSON_THROW_ON_ERROR),
        ];
        $response = $this->submit($program, $data + [
            'training_program_id' => (string) $program->id,
            'gpa' => '90.50',
            'commitment' => '1',
            'previous_training' => '0',
        ])->assertCreated();
        $response->assertExactJson(['message' => __('application.create'), 'data' => null]);
        $application = Application::sole();
        $this->assertEquals(1, $application->commitment);
        $this->assertEquals(0, $application->previous_training);
        $this->assertSame($form['id'], $application->application_form_id);
        $this->assertSame($program->id, $application->training_program_id);
        $this->assertSame('Test Applicant', $application->full_name);
        $this->assertEquals(90.50, $application->gpa);
        $this->assertSame('pending', $application->status->value);
        Storage::disk('private')->assertExists($application->cv);
        $attachment = self::APPLY."/{$application->id}/attachments/cv";
        Auth::forgetGuards();
        $this->getJson($attachment)->assertUnauthorized();
        $this->login();
        $this->get($attachment)->assertOk();
        $answers = $application->answers()->get()->keyBy('form_question_id');
        $this->assertCount(4, $answers);
        $this->assertSame('0.0000', $answers[$number['id']]->numeric_value);
        $this->assertNull($answers[$number['id']]->text_value);
        $this->assertSame('A meaningful answer', $answers[$text['id']]->text_value);
        $this->assertNull($answers[$text['id']]->numeric_value);
        foreach ([$single, $multiple] as $choice) {
            $this->assertNull($answers[$choice['id']]->text_value);
            $this->assertNull($answers[$choice['id']]->numeric_value);
        }
        $this->assertEquals([$single['options'][1]['id']], $answers[$single['id']]->options->modelKeys());
        $this->assertEquals([$multiple['options'][0]['id'], $multiple['options'][2]['id']], $answers[$multiple['id']]->options->modelKeys());
        $this->assertDatabaseCount('answer_options', 3);

        $history = self::APPLY."/{$application->id}/answers";
        $this->getJson($history)->assertOk()
            ->assertJsonPath('data.answers.0.prompt', $number['prompt'])
            ->assertJsonPath('data.answers.2.options.0.label', 'Two')
            ->assertJsonPath('data.answers.3.options.1.label', 'Gamma');
        $this->getJson(self::APPLY."/{$application->id}")->assertOk()->assertJsonMissingPath('data.answers');
        $this->login('SUPERVISOR');
        $this->getJson($history)->assertForbidden();
        $this->getJson(self::APPLY."/{$application->id}")->assertForbidden();
        $this->submit($program, $data)->assertUnprocessable()->assertJsonValidationErrors(['national_id_number', 'email']);

        $this->login();
        $this->deleteJson(self::APPLY."/{$application->id}")->assertOk();
        $this->assertDatabaseCount('application_answers', 0);
        $this->assertDatabaseCount('answer_options', 0);
        $this->assertDatabaseHas('application_forms', ['id' => $form['id']]);
    }

    public function test_applicant_details_answers_and_attachments_follow_the_current_review_assignment(): void
    {
        $program = $this->program();
        $form = $this->publishedForm($program, [
            self::question('single_choice', ['prompt' => 'Preferred topic', 'options' => ['Networks']]),
        ]);
        $question = $form['questions'][0];
        $this->travelTo($program->application_start_date);
        $this->submit($program, [
            'application_form_id' => $form['id'],
            'answers' => json_encode([[
                'question_id' => $question['id'],
                'option_ids' => [$question['options'][0]['id']],
            ]], JSON_THROW_ON_ERROR),
        ])->assertCreated();
        $id = Application::sole()->id;

        $department = Department::factory()->create();
        $firstSupervisor = $this->login('SUPERVISOR');
        $firstTrainer = Trainer::factory()->forUser($firstSupervisor)->forDepartment($department)->create();
        $secondSupervisor = $this->login('SUPERVISOR');
        $secondTrainer = Trainer::factory()->forUser($secondSupervisor)->forDepartment($department)->create();
        $details = self::APPLY."/$id";
        $history = $details.'/answers';
        $attachment = $details.'/attachments/cv?format=json';
        $reviewUrls = [$details, $history, $attachment, $details.'/attachments/national_id?format=json'];
        $assignedRequests = self::APPLY.'/trainer/assigned';
        foreach ($reviewUrls as $url) {
            $this->getJson($url)->assertForbidden();
        }

        $hr = $this->login();
        $this->getJson($details)->assertOk()->assertJsonPath('data.email', 'applicant@example.net');
        $this->getJson($history)->assertOk();
        $this->getJson($attachment)->assertOk();
        $this->getJson(self::APPLY."/$id/assign/{$firstTrainer->id}")->assertOk();
        $this->actingAs($firstSupervisor, 'api');
        $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson($details)->assertOk()->assertJsonPath('data.email', 'applicant@example.net');
        $this->getJson($history)->assertOk()
            ->assertJsonPath('data.answers.0.prompt', 'Preferred topic')
            ->assertJsonPath('data.answers.0.options.0.label', 'Networks');
        $this->getJson($attachment)->assertOk();

        $this->actingAs($secondSupervisor, 'api');
        foreach ($reviewUrls as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->login('TRAINEE');
        foreach ($reviewUrls as $url) {
            $this->getJson($url)->assertForbidden();
        }

        $this->actingAs($firstSupervisor, 'api');
        $this->getJson(self::APPLY."/trainer/$id/rejected")->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.email');
        $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.can_screen', false);
        foreach ($reviewUrls as $url) {
            $this->getJson($url)->assertOk();
        }

        $this->actingAs($hr, 'api');
        $this->getJson(self::APPLY."/$id/assign/{$secondTrainer->id}")->assertOk();

        $this->actingAs($firstSupervisor, 'api');
        $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data', []);
        foreach ($reviewUrls as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->getJson(self::APPLY."/trainer/$id/accepted")->assertForbidden();

        $this->actingAs($secondSupervisor, 'api');
        $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson($details)->assertOk()->assertJsonPath('data.email', 'applicant@example.net');
        $this->getJson($history)->assertOk()->assertJsonPath('data.answers.0.options.0.label', 'Networks');
        $this->getJson($attachment)->assertOk();
        $this->getJson(self::APPLY."/trainer/$id/accepted")->assertOk()->assertJsonPath('data.status', 'qualified');
        $this->getJson(self::APPLY."/trainer/$id/rejected")->assertBadRequest();
        $this->travelTo($program->start_date);
        $this->program(0); // A new registration window must not hide the in-progress assignment.
        foreach (['qualified', 'for interview', 'interviewed', 'accepted', 'active', 'completed', 'rejected', 'fired'] as $status) {
            Application::whereKey($id)->update(['status' => $status]);
            $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('data.0.status', $status)->assertJsonPath('data.0.can_screen', false);
            foreach ($reviewUrls as $url) {
                $this->getJson($url)->assertOk();
            }
        }

        $legacy = Application::factory()->forProgram($program)->create(['status' => 'pending']);
        $this->actingAs($hr, 'api')->getJson(self::APPLY."/{$legacy->id}/assign/{$secondTrainer->id}")->assertOk();
        $this->actingAs($secondSupervisor, 'api')->getJson(self::APPLY."/{$legacy->id}/answers")->assertOk()
            ->assertJsonPath('data.application_form_id', null)->assertJsonPath('data.answers', []);

        $this->getJson($assignedRequests)->assertJsonFragment(['can_screen' => true]);
        foreach ([['archived_at' => now()], ['archived_at' => null, 'completed_on' => today()]] as $state) {
            $program->forceFill($state)->save();
            $this->getJson($assignedRequests)->assertOk()->assertJsonPath('data', []);
            foreach ($reviewUrls as $url) {
                $this->getJson($url)->assertForbidden();
            }
            $this->getJson(self::APPLY."/trainer/{$legacy->id}/accepted")->assertConflict();
        }
    }

    public function test_hr_permissions_draft_revision_publication_and_intake_history(): void
    {
        $program = $this->program();
        $url = $this->url($program);
        $questions = [self::question('single_choice')];

        $this->getJson($url)->assertUnauthorized();
        $this->getJson(self::APPLY.'/1/answers')->assertUnauthorized();
        $this->login('TRAINEE');
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, ['expected_revision' => 0, 'questions' => $questions])->assertForbidden();
        $this->postJson($url.'/publish', ['expected_revision' => 1])->assertForbidden();

        $this->login();
        $program->forceFill(['archived_at' => now(), 'registration_has_opened' => null])->save();
        $this->putJson($url, ['expected_revision' => 0, 'questions' => $questions])
            ->assertConflict()->assertJsonPath('code', 'PROGRAM_ARCHIVED');
        $program->forceFill(['archived_at' => null, 'drafted_at' => now()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('data.requires_history_confirmation', true);
        $this->saveForm($program, $questions);
        $this->postJson($url.'/publish', ['expected_revision' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors('confirm_unopened');
        $this->postJson($url.'/publish', ['expected_revision' => 1, 'confirm_unopened' => true])->assertUnprocessable()
            ->assertJsonValidationErrors('questions.0.options');

        $questions[0]['options'] = ['A', 'B'];
        $this->saveForm($program, $questions, 1);
        $this->postJson($url.'/publish', ['expected_revision' => 1, 'confirm_unopened' => true])->assertConflict()
            ->assertJsonPath('data.reason', 'application_form_stale');
        $this->postJson($url.'/publish', ['expected_revision' => 2, 'confirm_unopened' => true])->assertOk();
        $this->putJson($url, ['expected_revision' => 2, 'questions' => []])->assertConflict();
        $this->postJson($url.'/publish', ['expected_revision' => 2, 'confirm_unopened' => true])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.form.questions.0.options.1.label', 'B');
        $this->travelTo($program->application_start_date);
        $this->getApplicationForm()->assertNotFound();
        $this->postJson("/api/v1/training_program/{$program->id}/restore", ['expected_revision' => $program->revision])->assertOk();
        $this->getApplicationForm()->assertOk()
            ->assertJsonPath('data.application_form.questions.0.options.1.label', 'B');
    }

    public function test_hr_can_edit_draft_questions_after_publishing_an_upcoming_training_program(): void
    {
        $this->login();
        $programId = $this->postJson('/api/v1/training_program', [
            'name' => 'Upcoming training',
            'draft' => true,
            'application_start_date' => '2030-01-06',
            'application_end_date' => '2030-01-10',
            'start_date' => '2030-01-11',
            'end_date' => '2030-01-24',
        ])->assertCreated()->json('data.0.id');
        $program = TrainingProgram::findOrFail($programId);
        $draft = $this->saveForm($program, [self::question('text')]);

        $this->postJson("/api/v1/training_program/{$program->id}/restore", ['expected_revision' => $program->revision])->assertOk()
            ->assertJsonPath('data.phase', 'upcoming');
        $this->getJson($this->url($program))->assertOk()
            ->assertJsonPath('data.can_edit', true)->assertJsonPath('data.published_at', null);

        $updated = $this->saveForm($program, [self::question('number', ['prompt' => 'Available hours'])], $draft['revision']);
        $this->assertSame('Available hours', $updated['form']['questions'][0]['prompt']);
        $this->assertTrue($updated['can_edit']);
        $this->assertNull($updated['published_at']);
    }

    public function test_open_intake_with_unpublished_draft_accepts_old_clients_and_keeps_legacy_reads_working(): void
    {
        $program = $this->program();
        $this->login();
        $draft = $this->saveForm($program, [self::question('text')]);
        $this->travelTo($program->application_start_date);
        $this->getApplicationForm()->assertOk()->assertJsonPath('data.application_form', null);
        $this->submit($program, ['application_form_id' => $draft['form']['id'], 'answers' => '[]'])
            ->assertConflict()->assertJsonPath('data.reason', 'application_form_changed');
        $this->postJson($this->url($program).'/publish', ['expected_revision' => 1])->assertConflict();
        $this->submit($program)->assertCreated();
        $id = Application::sole()->id;
        $this->getJson(self::APPLY."/$id/answers")->assertOk()->assertJsonPath('data.application_form_id', null)
            ->assertJsonPath('data.answers', []);
        $this->getJson(self::APPLY."/$id")->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson(self::APPLY)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseCount('application_answers', 0);
    }

    public function test_explicit_program_deletion_cleans_only_unpublished_drafts(): void
    {
        $program = $this->program();
        $other = $this->program(18);
        $form = $this->publishedForm($other, [self::question('text')]);
        $draft = $this->saveForm($program, [self::question('single_choice', ['options' => ['A']])]);
        $this->deleteJson("/api/v1/training_program/{$program->id}", ['expected_revision' => $program->revision])->assertOk();
        $this->assertDatabaseMissing('application_forms', ['id' => $draft['form']['id']]);
        $this->assertDatabaseCount('question_options', 0);
        $this->deleteJson("/api/v1/training_program/{$other->id}", ['expected_revision' => $other->revision])->assertConflict()
            ->assertJsonPath('data.reason', 'published_form');
        $this->assertDatabaseHas('application_forms', ['id' => $form['id']]);
    }

    public function test_wrong_forms_types_questions_and_selections_are_rejected(): void
    {
        $program = $this->program();
        $other = $this->program(30);
        $otherForm = $this->publishedForm($other, [self::question('text')]);
        $form = $this->publishedForm($program, [
            self::question('text'),
            self::question('single_choice', ['required' => false, 'options' => ['A']]),
            self::question('multiple_choice', ['required' => false, 'options' => ['B', 'C']]),
        ]);
        [$text, $single, $multiple] = $form['questions'];
        $textRow = ['question_id' => $text['id'], 'text_value' => 'A valid answer'];
        $this->travelTo($program->application_start_date);

        $this->submit($program)->assertConflict()->assertJsonPath('data.reason', 'application_form_changed');
        $this->submit($program, ['application_form_id' => $otherForm['id']])->assertConflict();
        $this->submit($program, ['application_form_id' => true])->assertUnprocessable()
            ->assertJsonValidationErrors('application_form_id');
        $this->submit($program, ['application_form_id' => $form['id'], 'answers' => '{"0":{}}'])
            ->assertUnprocessable()->assertJsonValidationErrors('answers');
        foreach ([
            [[], "questions.{$text['id']}"],
            [[['question_id' => $text['id'], 'text_value' => '   ']], "questions.{$text['id']}"],
            [[['question_id' => $text['id'], 'text_value' => str_repeat('a', 101)]], 'answers.0.text_value'],
            [[['question_id' => $text['id'], 'option_ids' => [$single['options'][0]['id']]]], 'answers.0.text_value'],
            [[$textRow, $textRow], 'answers.1.question_id'],
            [[['question_id' => (float) $text['id'], 'text_value' => 'Float ID']], 'answers.0.question_id'],
            [[$textRow, ['question_id' => $otherForm['questions'][0]['id'], 'text_value' => 'Other']], 'answers.1.question_id'],
            [[$textRow, ['question_id' => 999999, 'text_value' => 'Unknown']], 'answers.1.question_id'],
            [[$textRow, ['question_id' => $single['id'], 'option_ids' => [$single['options'][0]['id'], $multiple['options'][0]['id']]]], 'answers.1.option_ids'],
            [[$textRow, ['question_id' => $single['id'], 'option_ids' => [$multiple['options'][0]['id']]]], 'answers.1.option_ids'],
            [[$textRow, ['question_id' => $multiple['id'], 'option_ids' => [$multiple['options'][0]['id'], $multiple['options'][0]['id']]]], 'answers.1.option_ids'],
            [[$textRow, ['question_id' => $multiple['id'], 'option_ids' => []]], 'answers.1.option_ids'],
            [[$textRow, ['question_id' => $multiple['id'], 'option_ids' => ' ']], 'answers.1.option_ids'],
            [[$textRow, ['question_id' => $multiple['id'], 'option_ids' => [true]]], 'answers.1.option_ids.0'],
        ] as [$entries, $error]) {
            $this->travel(1)->minute();
            $this->submit($program, ['application_form_id' => $form['id'], 'answers' => json_encode($entries, JSON_PRESERVE_ZERO_FRACTION)])
                ->assertUnprocessable()->assertJsonValidationErrors($error);
        }
        $this->assertDatabaseCount('applications', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('applications'));
    }

    public static function numbers(): array
    {
        return [
            'unbounded zero' => [null, null, 0, true],
            'unbounded negative extreme' => [null, null, '-99999999.9999', true],
            'unbounded positive extreme' => [null, null, '99999999.9999', true],
            'minimum only exact' => ['0', null, '0.0000', true],
            'minimum only below' => ['0', null, '-0.0001', false],
            'maximum only exact' => [null, '0.50', '.5000', true],
            'maximum only above' => [null, '0.50', '0.5001', false],
            'two bounds minimum' => ['-12.01', '22', '-12.01', true],
            'two bounds maximum' => ['-12.01', '22', '22', true],
            'two bounds above' => ['-12.01', '22', '22.0001', false],
            'too large' => [null, null, '100000000', false],
            'too precise' => [null, null, '0.00001', false],
            'exponent' => [null, null, '1e3', false],
            'bad token' => [null, null, 'abc', false],
            'boolean' => [null, null, true, false],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numeric_answers_use_exact_precision_and_optional_inclusive_bounds(?string $min, ?string $max, mixed $value, bool $valid): void
    {
        $program = $this->program();
        $form = $this->publishedForm($program, [self::question('number', ['min_value' => $min, 'max_value' => $max])]);
        $this->travelTo($program->application_start_date);
        $response = $this->submit($program, [
            'application_form_id' => $form['id'],
            'answers' => json_encode([['question_id' => $form['questions'][0]['id'], 'numeric_value' => $value]]),
        ]);
        if ($valid) {
            $response->assertCreated();
            $this->assertNotNull(ApplicationAnswer::sole()->numeric_value);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('answers.0.numeric_value');
            $this->assertDatabaseCount('applications', 0);
        }
    }

    public function test_hr_rejects_inverted_bounds_and_invalid_definition_values(): void
    {
        $this->login();
        $url = $this->url($this->program());
        $this->putJson($url, ['expected_revision' => 0, 'questions' => [
            self::question('number', ['min_value' => '2', 'max_value' => '1']),
            self::question('number', ['min_value' => '1.23456', 'options' => ['A']]),
            self::question('text', ['max_value' => 0]),
        ]])->assertUnprocessable()->assertJsonValidationErrors([
            'questions.0.max_value', 'questions.1.min_value', 'questions.1.options', 'questions.2.max_value',
        ]);
        $this->putJson($url, [
            'expected_revision' => 0,
            'questions' => [self::question('number', ['min_value' => '1.00001'])],
        ], ['Accept-Language' => 'ar'])->assertUnprocessable()->assertJsonFragment([
            'questions.0.min_value' => [__('application_form.number_format', [], 'ar')],
        ]);
        $this->assertSame('en', app()->getLocale());
        $this->assertDatabaseCount('application_forms', 0);
    }

    public function test_failed_answer_write_rolls_back_application_prior_selection_and_uploads_and_allows_retry(): void
    {
        $program = $this->program();
        $form = $this->publishedForm($program, [
            self::question('single_choice', ['options' => ['A']]),
            self::question('text'),
        ]);
        [$choice, $text] = $form['questions'];
        $this->travelTo($program->application_start_date);
        $data = ['application_form_id' => $form['id'], 'answers' => json_encode([
            ['question_id' => $choice['id'], 'option_ids' => [$choice['options'][0]['id']]],
            ['question_id' => $text['id'], 'text_value' => 'Second answer'],
        ])];
        $fail = true;
        Event::listen('eloquent.creating: '.ApplicationAnswer::class, function (ApplicationAnswer $answer) use (&$fail, $text) {
            if ($fail && $answer->form_question_id === $text['id']) {
                throw new RuntimeException('Simulated answer insert failure');
            }
        });

        $this->submit($program, $data)->assertServerError();
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('application_answers', 0);
        $this->assertDatabaseCount('answer_options', 0);
        $this->assertFalse($program->fresh()->registration_has_opened);
        $this->assertSame([], Storage::disk('private')->allFiles('applications'));

        $fail = false;
        $this->submit($program, $data)->assertCreated();
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('application_answers', 2);
        $this->assertDatabaseCount('answer_options', 1);
        $this->assertCount(4, Storage::disk('private')->allFiles('applications'));
    }

    public function test_photo_limit_is_localized_and_no_files_are_staged_on_rejection(): void
    {
        $program = $this->program(0);
        $this->withHeader('Accept-Language', 'ar')->submit($program, [
            'personal_photo' => \Tests\Support\PdfUpload::make(pages: 2),
        ])->assertUnprocessable()->assertJsonPath('errors.personal_photo.0', __('uploads.pages', ['limit' => 1], 'ar'));
        $this->assertDatabaseCount('applications', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('applications'));
        $this->submit($program, [
            'personal_photo' => UploadedFile::fake()->image('photo.jpg'),
            'national_id' => UploadedFile::fake()->image('id.png'),
        ])->assertCreated();
    }

    public function test_failed_upload_removes_previously_staged_files(): void
    {
        $program = $this->program(0);
        $attempt = 0;
        $this->partialMock(FileStorageService::class, function (MockInterface $storage) use (&$attempt) {
            $storage->shouldReceive('store')->twice()->andReturnUsing(function (UploadedFile $file, string $directory) use (&$attempt) {
                return ++$attempt === 2 ? '' : $file->store($directory, 'private');
            });
        });

        $this->submit($program)->assertServerError();
        $this->assertDatabaseCount('applications', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('applications'));
    }

    public function test_database_membership_constraints_guard_both_composite_joins(): void
    {
        $program = $this->program();
        $other = $this->program(20);
        $form = $this->publishedForm($program, [
            self::question('single_choice', ['options' => ['A']]),
            self::question('single_choice', ['options' => ['B']]),
        ]);
        $otherForm = $this->publishedForm($other, [self::question('text')]);
        $first = $form['questions'][0];
        $second = $form['questions'][1];
        $application = Application::factory()->forProgram($program)->create(['application_form_id' => $form['id']]);
        if (DB::getDriverName() === 'mysql') {
            $this->assertThrows(fn () => $application->update(['application_form_id' => $otherForm['id']]), QueryException::class);
        }
        $this->assertThrows(fn () => $application->answers()->create([
            'form_question_id' => $otherForm['questions'][0]['id'], 'application_form_id' => $form['id'],
        ]), QueryException::class);
        $this->assertThrows(fn () => $application->answers()->create([
            'form_question_id' => $otherForm['questions'][0]['id'], 'application_form_id' => $otherForm['id'],
        ]), QueryException::class);

        $answer = $application->answers()->create(['form_question_id' => $first['id'], 'application_form_id' => $form['id']]);
        $this->assertThrows(fn () => $application->answers()->create([
            'form_question_id' => $first['id'], 'application_form_id' => $form['id'],
        ]), QueryException::class);
        $this->assertThrows(fn () => $answer->options()->attach($second['options'][0]['id'], [
            'form_question_id' => $first['id'],
        ]), QueryException::class);
        $answer->options()->attach($first['options'][0]['id'], ['form_question_id' => $first['id']]);
        $this->assertThrows(fn () => $answer->options()->attach($first['options'][0]['id'], [
            'form_question_id' => $first['id'],
        ]), QueryException::class);
        $this->assertThrows(fn () => ApplicationForm::findOrFail($form['id'])->delete(), QueryException::class);
    }

    public function test_guest_application_accepts_long_valid_emails_and_rejects_invalid_emails(): void
    {
        $program = $this->program(0);
        $longEmail = str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.ee.net';
        $tooLongEmail = str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.eee.net';
        $this->assertSame(254, strlen($longEmail));
        $this->assertSame(255, strlen($tooLongEmail));

        $this->submit($program, ['email' => 'not-an-email'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->submit($program, ['email' => $tooLongEmail])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->submit($program, ['email' => $longEmail])->assertCreated();
        $this->assertDatabaseHas('applications', ['email' => $longEmail]);
    }

    public function test_hr_can_read_application_questions_for_completed_and_archived_programs(): void
    {
        $program = $this->program();
        $this->publishedForm($program, [
            self::question('single_choice', ['prompt' => 'Preferred track', 'options' => ['Networks', 'Software']]),
        ]);

        $this->travelTo($program->completionAt());
        $this->getJson($this->url($program))->assertOk()
            ->assertJsonPath('data.can_edit', false)
            ->assertJsonPath('data.form.questions.0.prompt', 'Preferred track')
            ->assertJsonPath('data.form.questions.0.options.1.label', 'Software');

        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($this->url($program))->assertOk()
            ->assertJsonPath('data.can_edit', false)
            ->assertJsonPath('data.form.questions.0.prompt', 'Preferred track');
    }
}
