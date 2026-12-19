<?php

namespace Tests\Feature;

use App\Jobs\IngestApplicationCvJob;
use App\Models\Application;
use App\Models\ApplicationReassignment;
use App\Models\Department;
use App\Models\Interview;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Matching\CandidateMetadata;
use App\Services\Training\ApplicantExport\ExportStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplicantReuseTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/application';
    private const PREVIOUS = '/api/v1/hr/current/previous-applicants';

    private User $hr;
    private Trainer $trainer;
    private TrainingProgram $past;
    private TrainingProgram $destination;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2030, 1, 1)->setTime(8, 0));
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        Mail::fake();
        Storage::fake('private');
        $this->hr = User::factory()->create();
        $this->hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->trainer = Trainer::factory()->for(User::factory())->for(Department::factory())->create();
        $this->trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        Role::firstOrCreate(['role' => 'TRAINEE']);
        $this->actingAs($this->hr, 'api');
        $this->past = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(90), 'application_end_date' => today()->subDays(80),
            'start_date' => today()->subDays(70), 'end_date' => today()->subDay(), 'archived_at' => now(),
        ]);
        $this->destination = TrainingProgram::factory()->create([
            'application_start_date' => today(), 'application_end_date' => today()->addDays(6),
            'start_date' => today()->addDays(7), 'end_date' => today()->addDays(60),
        ]);
    }

    private function source(string $status = 'pending', array $attributes = []): Application
    {
        return Application::factory()->forProgram($this->past)->create($attributes + [
            'birth_date' => '2000-01-01', 'status' => $status, 'english_test_score' => 80,
        ]);
    }

    private function interview(Application $application, ?string $recommendation, bool $cancelled = false): Interview
    {
        return $application->interviews()->create([
            'time' => now()->subDays(30), 'location' => 'HQ', 'trainer_id' => $this->trainer->id,
            'evaluation' => $recommendation ? 88 : null, 'cancelled_at' => $cancelled ? now() : null,
            'evaluation_feedback' => $recommendation ? ['recommendation' => $recommendation] : null,
        ]);
    }

    private function reuse(Application $source)
    {
        return $this->postJson(self::API."/{$source->id}/reuse", ['training_program_id' => $this->destination->id]);
    }

    public function test_list_and_write_share_history_and_fixed_eligibility_checks(): void
    {
        $eligible = [];
        foreach (['pending', 'assigned', 'qualified', 'for interview'] as $status) {
            $eligible[] = $this->source($status);
        }
        $this->interview(end($eligible), null);
        $positive = $this->source('interviewed');
        $this->interview($positive, 'accepted');
        $this->interview($positive, 'not_accepted', true);
        $eligible[] = $positive;
        foreach (['rejected', 'accepted', 'active', 'completed', 'fired', 'interviewed'] as $status) {
            $this->reuse($this->source($status))->assertConflict();
        }
        foreach ([['previous_training' => true], ['commitment' => false], ['birth_date' => '2011-01-01'],
            ['email' => $this->hr->email], ['academic_qualification' => null]] as $invalid) {
            $this->reuse($this->source('pending', $invalid))->assertConflict();
        }
        foreach (['not_accepted', null] as $last) {
            $source = $this->source('interviewed');
            $this->interview($source, 'accepted');
            $this->interview($source, $last);
            $this->reuse($source)->assertConflict();
        }
        $completed = $this->source('for interview');
        $this->interview($completed, 'accepted');
        $this->reuse($completed)->assertConflict();

        $this->assertEqualsCanonicalizing(array_column($eligible, 'id'), $this->getJson(self::PREVIOUS)->assertOk()->json('data.*.id'));
        $this->getJson(self::PREVIOUS.'?status=assigned&limit=1')->assertOk()->assertJsonPath('meta.total', 1);
        foreach ($eligible as $source) {
            $this->reuse($source)->assertCreated()->assertJsonPath('data.status', $source === $positive ? 'interviewed' : 'pending');
            $this->reuse($source)->assertConflict();
        }
        $this->getJson(self::PREVIOUS)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_older_outcomes_and_current_recruitment_cannot_be_bypassed(): void
    {
        foreach (['rejected', 'active', 'accepted', 'completed', 'fired', 'pending'] as $status) {
            $first = $this->source($status);
            $cycle = $this->past->replicate();
            if ($status === 'pending') {
                $cycle->archived_at = null;
                $cycle->end_date = today()->addDay();
            }
            $cycle->save();
            $later = Application::factory()->forProgram($cycle)->create($first->applicantIdentity->snapshot() + [
                'applicant_identity_id' => $first->applicant_identity_id, 'status' => 'pending',
            ]);
            $this->reuse($first)->assertConflict();
            $this->reuse($later)->assertConflict();
        }
        $this->assertDatabaseCount('application_reassignments', 0);
    }

    public function test_only_hr_can_reuse_and_only_while_registration_is_open(): void
    {
        $source = $this->source();
        $this->actingAs($this->trainer->user, 'api')->getJson(self::PREVIOUS)->assertForbidden();
        $this->reuse($source)->assertForbidden();
        $this->actingAs($this->hr, 'api');
        $this->postJson(self::API."/{$source->id}/reuse", ['training_program_id' => $this->destination->id],
            ['X-Training-Program' => $this->past->id])->assertConflict();
        $this->destination->update(['application_end_date' => today()->subDay()]);
        $this->reuse($source)->assertConflict();
        $this->getJson(self::PREVIOUS)->assertOk()->assertJsonPath('data', []);
        $this->assertDatabaseCount('applications', 1);
    }

    public function test_latest_submission_wins_even_when_an_older_record_was_imported_later(): void
    {
        $latest = $this->source('qualified', ['created_at' => now()->subDays(90), 'english_test_score' => '81.25']);
        $earlierProgram = $this->past->replicate();
        $earlierProgram->save();
        $imported = Application::factory()->forProgram($earlierProgram)->create($latest->applicantIdentity->snapshot() + [
            'applicant_identity_id' => $latest->applicant_identity_id, 'created_at' => now()->subYear(), 'status' => 'assigned',
            'english_test_score' => '70.00',
        ]);
        $this->reuse($imported)->assertConflict();
        $this->getJson(self::PREVIOUS)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $latest->id);
        $id = $this->reuse($latest)->assertCreated()->json('data.id');
        $this->assertSame('81.25', Application::findOrFail($id)->english_test_score);
        $this->assertSame('81.25', $latest->fresh()->english_test_score);
        $this->assertSame('70.00', $imported->fresh()->english_test_score);
    }

    public function test_reuse_preserves_a_missing_english_score(): void
    {
        $source = $this->source('pending', ['english_test_score' => null]);
        $id = $this->reuse($source)->assertCreated()->json('data.id');
        $this->assertNull(Application::findOrFail($id)->english_test_score);
        $this->assertNull($source->fresh()->english_test_score);
    }

    public function test_destination_contact_collisions_do_not_create_ambiguous_applications(): void
    {
        $existing = Application::factory()->forProgram($this->destination)->create(['email' => ' Existing@example.test ']);
        $this->reuse($this->source('qualified', ['email' => 'existing@example.test']))->assertConflict();
        $this->reuse($this->source('pending', ['phone_number' => $existing->phone_number]))->assertConflict();
        $this->getJson(self::PREVIOUS)->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('application_reassignments', 0);
    }

    public function test_recognition_is_rechecked_for_admission_and_activation(): void
    {
        $source = $this->source('interviewed');
        $interview = $this->interview($source, 'accepted');
        $id = $this->reuse($source)->assertCreated()->json('data.id');
        $url = self::API."/$id/admit-recognized";
        $selection = ['training_supervisor_id' => $this->trainer->id];
        $this->actingAs($this->trainer->user, 'api')->postJson($url, $selection)->assertForbidden();
        $this->actingAs($this->hr, 'api');
        $this->trainer->forceFill(['current_profile' => false])->save();
        $this->postJson($url, $selection)->assertConflict();
        $this->trainer->forceFill(['current_profile' => true])->save();
        $this->postJson($url, $selection)->assertOk();
        $interview->forceFill(['cancelled_at' => now()])->save();
        $this->getJson(self::API."/activateTrainee/$id")->assertConflict();
        $this->assertDatabaseCount('trainees', 0);
    }

    public function test_recognition_keeps_interview_and_documents_on_the_source_and_activates_destination(): void
    {
        $source = $this->source('interviewed');
        Bus::fake([IngestApplicationCvJob::class]);
        config(['services.matching.url' => 'http://matching.test', 'services.matching.api_key' => 'testing']);
        Storage::disk('private')->put($source->cv, 'original');
        $interview = $this->interview($source, 'accepted');
        $original = $source->fresh()->getAttributes();
        $linkId = $this->reuse($source)->assertCreated()->json('data.id');
        Bus::assertDispatched(IngestApplicationCvJob::class, fn ($job) => $job->applicationId === $linkId && $job->afterCommit);
        $link = ApplicationReassignment::sole();
        $target = Application::findOrFail($linkId);
        $this->assertSame($source->applicant_identity_id, $target->applicant_identity_id);
        $this->assertSame($this->hr->id, $link->created_by);
        $this->assertSame($interview->id, $link->recognized_interview_id);
        $this->assertNull($target->commitment);
        $this->assertSame('80.00', $target->english_test_score);
        $this->assertSame($source->cv, $target->cv);
        $this->assertFalse(CandidateMetadata::for($target)['full_time_commitment']);
        $this->assertArrayNotHasKey('national_id_number', CandidateMetadata::for($target));
        $this->getJson(self::API."/$linkId")->assertOk()->assertJsonPath('data.reuse.recognized_interview.id', $interview->id);
        $this->getJson(self::API."/acceptOrRejectApplicant/$linkId/accepted")->assertConflict();
        $this->deleteJson(self::API."/$linkId")->assertStatus(400);
        $url = self::API."/$linkId/admit-recognized";
        $this->postJson($url, ['training_supervisor_id' => 999999])->assertConflict();
        $trainer = Trainer::factory()->for(User::factory())->for(Department::factory())->create();
        $trainer->user->roles()->attach(Role::firstWhere('role', 'SUPERVISOR'));
        $this->postJson($url, ['training_supervisor_id' => $trainer->id])->assertOk();
        $this->getJson(self::API."/activateTrainee/$linkId")->assertOk();
        $this->assertDatabaseHas('trainees', ['application_id' => $target->id, 'trainer_id' => $trainer->id,
            'department_id' => $trainer->department_id]);
        $this->assertTrue($this->destination->enrollments()->exists());
        $this->assertFalse($this->past->enrollments()->exists());
        $this->assertDatabaseCount('application_assigns', 0);
        $this->assertDatabaseCount('interviews', 1);
        $this->assertSame($original, $source->fresh()->getAttributes());
        $this->assertSame('original', Storage::disk('private')->get($source->cv));
        $export = ExportStore::request($this->destination, $this->hr->id, 'capture', true, null);
        $this->assertSame($target->id, ExportStore::rows($export)->sole()->application_id);
    }

    public function test_pending_reuse_follows_ordinary_screening_and_interview(): void
    {
        $source = $this->source('qualified');
        $id = $this->reuse($source)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/hr/current/applicants')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson(self::API."/$id/assign/{$this->trainer->id}")->assertOk();
        $this->actingAs($this->trainer->user, 'api')->getJson(self::API."/trainer/$id/accepted")->assertOk();
        $this->actingAs($this->hr, 'api')->postJson(self::API."/$id/interview", [
            'trainer_id' => $this->trainer->id, 'time' => '2030-01-02 10:00', 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $interview = Interview::sole();
        $this->travel(2)->days();
        $this->actingAs($this->trainer->user, 'api')->patchJson(self::API."/trainer/{$interview->id}/interview/result", [
            'evaluation' => 90,
            'feedback' => ['interviewer_position' => 'Lead', 'strengths' => 'Focus', 'weaknesses' => 'Experience',
                'recommendation' => 'accepted', 'reason' => 'Suitable', 'tour_all_units' => true],
        ])->assertOk();
        $this->actingAs($this->hr, 'api')->getJson(self::API."/acceptOrRejectApplicant/$id/accepted")->assertOk();
        $this->getJson(self::API."/activateTrainee/$id")->assertOk();
        $this->assertSame($id, $this->destination->enrollments()->sole()->application_id);
        $this->assertSame('qualified', $source->fresh()->status->value);
    }

    public function test_destination_answers_are_optional_append_only_scoped_and_attributed(): void
    {
        $old = $this->past->applicationForm()->create(['published_at' => now()->subDays(100)]);
        $original = $old->questions()->create(['prompt' => 'Original', 'type' => 'text', 'display_order' => 0, 'required' => true]);
        $source = $this->source('interviewed', ['application_form_id' => $old->id]);
        $this->interview($source, 'accepted');
        $source->answers()->create(['application_form_id' => $old->id, 'form_question_id' => $original->id, 'text_value' => 'History']);
        $form = $this->destination->applicationForm()->create(['published_at' => now()]);
        foreach (['text', 'number', 'single_choice', 'multiple_choice'] as $index => $type) {
            $questions[] = $form->questions()->create([
                'prompt' => $type, 'display_order' => $index, 'type' => $type, 'required' => true,
                'min_value' => $type === 'number' ? 0 : null, 'max_value' => $type === 'number' ? 10 : null,
            ]);
        }
        [$text, $number, $single, $multi] = $questions;
        $singleOption = $single->options()->create(['label' => 'A', 'display_order' => 0]);
        $options = $multi->options()->createMany([['label' => 'B', 'display_order' => 0], ['label' => 'C', 'display_order' => 1]]);
        $id = $this->reuse($source)->assertCreated()->json('data.id');
        $url = self::API."/$id/answers";
        $this->getJson($url)->assertOk()->assertJsonPath('data.application_form_id', $form->id)
            ->assertJsonPath('data.answers', [])->assertJsonCount(4, 'data.missing_questions');
        $this->getJson('/api/v1/hr/current/applicants')->assertOk()->assertJsonPath('data.0.missing_questions_count', 4);
        $this->assertDatabaseCount('application_answers', 1);
        $this->postJson(self::API."/$id/admit-recognized", ['training_supervisor_id' => $this->trainer->id])->assertOk();
        $valid = ['verification_source' => 'phone', 'answers' => [
            ['question_id' => $number->id, 'numeric_value' => '0'],
            ['question_id' => $single->id, 'option_ids' => [$singleOption->id]],
            ['question_id' => $multi->id, 'option_ids' => $options->modelKeys()],
        ]];
        $this->actingAs($this->trainer->user, 'api')->postJson($url, $valid)->assertForbidden();
        $this->actingAs($this->hr, 'api')->postJson(self::API."/{$source->id}/answers", $valid)->assertConflict();
        $this->postJson($url, ['verification_source' => 'unknown'] + $valid)->assertUnprocessable();
        $this->postJson($url, ['answers' => $valid['answers']])->assertUnprocessable();
        foreach ([
            ['question_id' => $original->id, 'text_value' => 'overwrite'],
            ['question_id' => $single->id, 'option_ids' => $options->modelKeys()],
            ['question_id' => $multi->id, 'option_ids' => [$singleOption->id]],
            ['question_id' => $text->id, 'numeric_value' => '1'],
            ['question_id' => $text->id, 'text_value' => '   '],
            ['question_id' => $number->id, 'numeric_value' => '10.0001'],
        ] as $invalid) {
            $this->postJson($url, ['answers' => [$invalid]] + $valid)->assertUnprocessable();
        }
        $this->postJson($url, $valid)->assertOk()->assertJsonCount(3, 'data.answers')
            ->assertJsonPath('data.missing_questions.0.id', $text->id);
        $this->postJson($url, $valid)->assertConflict();
        $this->getJson('/api/v1/hr/current/applicants')->assertOk()->assertJsonPath('data.0.missing_questions_count', 1);
        $this->assertDatabaseHas('application_answers', ['application_id' => $id, 'form_question_id' => $number->id,
            'supplemented_by' => $this->hr->id, 'verification_source' => 'phone', 'created_at' => now(), 'numeric_value' => 0]);
        $this->assertSame('History', $source->answers()->sole()->text_value);
        $this->assertDatabaseCount('answer_options', 3);
        $this->assertDatabaseHas('security_audit_events', ['action' => 'answers_supplemented', 'actor_id' => $this->hr->id]);
        $this->destination->forceFill(['completed_on' => today()])->save();
        $this->postJson($url, ['answers' => [['question_id' => $text->id, 'text_value' => 'too late']]] + $valid)->assertConflict();
    }
}
