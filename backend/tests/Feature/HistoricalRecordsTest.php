<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Absence;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Survey;
use App\Services\Certificate\CertificateRoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class HistoricalRecordsTest extends TestCase
{
    use AttendanceFixtures, RefreshDatabase;

    private function path(int $programId): string
    {
        return "/api/v1/hr/historical-records/$programId";
    }

    public function test_record_sorts_are_scoped_to_the_fields_in_each_view(): void
    {
        $program = $this->attendanceTrainee()->application->trainingProgram;
        $this->travelTo($program->completionAt());
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $path = $this->path($program->id);
        foreach ([
            'applicants' => ['email'], 'trainees' => ['name', 'supervisor', 'department'],
            'attendance' => ['total_absences', 'approved_leaves'], 'absences' => ['classification', 'trainee_name'],
            'leave' => ['trainee'], 'interviews' => ['status', 'name'], 'announcements' => ['publisher', 'audience_count'],
            'evaluations' => ['potential_for_hiring', 'name'], 'certificates' => ['name'], 'certificate-events' => ['reason'],
        ] as $kind => $fields) {
            foreach ($fields as $field) {
                $this->getJson("$path/$kind?sort=$field&direction=asc")->assertOk();
            }
        }
        $this->getJson("$path/trainees?sort=gpa")->assertJsonValidationErrors('sort');
    }

    public function test_history_requires_hr_and_a_completed_or_archived_program(): void
    {
        $trainee = $this->attendanceTrainee();
        $program = $trainee->application->trainingProgram;
        $path = $this->path($program->id);

        $this->travelTo($program->completionAt()->subSecond());
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($trainee->trainer->user, 'api')->getJson($path)->assertForbidden();
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api')->getJson($path)->assertNotFound();

        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($path)->assertOk();
        $program->forceFill(['drafted_at' => now()])->save();
        $this->getJson($path)->assertNotFound();
        $program->forceFill(['archived_at' => null, 'drafted_at' => null])->save();

        $this->travelTo($program->completionAt());
        $this->getJson($path)->assertOk()->assertJsonPath('program.lifecycle_phase', 'completed');
        $this->postJson($path.'/applicants')->assertMethodNotAllowed();
    }

    public function test_overview_counts_only_linked_surveys_including_archived_records(): void
    {
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $program = $this->attendanceTrainee()->application->trainingProgram;
        $other = $this->attendanceTrainee()->application->trainingProgram;
        $this->travelTo($program->completionAt());
        $this->actingAs($hr, 'api');
        $this->getJson($this->path($program->id))->assertOk()->assertJsonPath('survey_count', 0);
        foreach (['draft', 'scheduled', 'open', 'closed', 'archived'] as $status) {
            Survey::create(['training_program_id' => $program->id, 'created_by' => $hr->id, 'title' => $status, 'status' => $status]);
        }
        Survey::create(['training_program_id' => $other->id, 'created_by' => $hr->id, 'title' => 'Other']);
        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($this->path($program->id))->assertOk()->assertJsonPath('survey_count', 5);
        $this->getJson($this->path($other->id))->assertOk()->assertJsonPath('survey_count', 1);
    }

    public function test_issuance_link_supports_individual_exceptions_and_failed_recovery_only_while_unarchived(): void
    {
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $trainee = $this->attendanceTrainee();
        $program = $trainee->application->trainingProgram;
        $path = $this->path($program->id);
        $this->travelTo($program->completionAt());
        $this->actingAs($hr, 'api');
        $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', true);
        $roster = app(CertificateRoster::class);
        $roster->setExcluded($hr, $program, $trainee, true, 'Documented exclusion');
        $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', true);
        $roster->setExcluded($hr, $program, $trainee, false, 'Exclusion withdrawn');
        $trainee->forceFill(['status' => 'fired'])->save();
        $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', true);
        $certificate = Certificate::factory()->create([
            'training_program_id' => $program->id, 'trainee_id' => $trainee->id, 'state' => 'failed',
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', true);
        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', false);
        $program->forceFill(['archived_at' => null])->save();
        foreach (['queued', 'generating', 'issued'] as $state) {
            $certificate->forceFill(['state' => $state])->save();
            $this->getJson($path)->assertOk()->assertJsonPath('can_issue_certificates', false);
        }
    }

    public function test_details_and_downloads_are_program_scoped_and_zero_is_recorded(): void
    {
        Storage::fake('private');
        Storage::fake('local');
        $trainee = $this->attendanceTrainee();
        $applicant = $trainee->application;
        $program = $applicant->trainingProgram;
        $other = $this->attendanceTrainee();
        $form = $program->applicationForm()->create(['published_at' => now()]);
        $question = $form->questions()->create(['type' => 'text', 'prompt' => 'Preferred subject', 'display_order' => 1, 'required' => true]);
        $applicant->forceFill(['english_test_score' => 0, 'application_form_id' => $form->id])->save();
        $applicant->answers()->create([
            'form_question_id' => $question->id, 'application_form_id' => $form->id, 'text_value' => 'Networks',
        ]);
        Application::factory()->forProgram($program)->create(['english_test_score' => null]);
        Storage::disk('private')->put($applicant->cv, 'synthetic applicant document');
        $certificate = Certificate::factory()->create([
            'trainee_id' => $trainee->id, 'training_program_id' => $program->id, 'path' => 'certificates/sample.pdf',
        ]);
        Storage::disk('local')->put($certificate->path, '%PDF-test');
        $evaluation = Evaluation::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id]);
        $interview = Interview::factory()->create(['application_id' => $applicant->id, 'trainer_id' => $trainee->trainer_id]);
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $announcement = Announcement::factory()->create(['training_program_id' => $program->id, 'publisher_id' => $hr->id]);
        Announcement::factory()->create(['training_program_id' => null, 'publisher_id' => $hr->id]);

        $this->travelTo($program->completionAt());
        $this->actingAs($hr, 'api');
        $path = $this->path($program->id);
        $this->getJson($path)->assertOk()->assertJsonPath('english_recorded', 1)->assertJsonPath('english_missing', 1);
        $this->getJson($path.'/applicants')->assertOk()->assertJsonPath('total', 2);
        $this->getJson($path.'/applicants?english_eligibility=not_eligible&sort=english_test_score')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $applicant->id);
        $this->getJson($path.'/applicants/'.$applicant->id)->assertOk()->assertJsonPath('data.details.applicant.id', $applicant->id)
            ->assertJsonPath('data.details.answers.0.text_value', 'Networks')->assertJsonFragment(['attachments' => ['cv', 'national_id', 'academic_qualification', 'personal_photo']]);
        $this->getJson($path.'/applicants/'.$applicant->id.'/attachments/cv?format=json')->assertOk()
            ->assertJsonPath('content', base64_encode('synthetic applicant document'));
        $this->getJson($path.'/applicants/'.$other->application_id)->assertNotFound();
        $this->getJson($path.'/applicants/'.$other->application_id.'/attachments/cv')->assertNotFound();
        $this->getJson($path.'/trainees/'.$trainee->id)->assertOk()->assertJsonPath('data.details.application_id', $applicant->id);
        $this->getJson($path.'/trainees/'.$other->id)->assertNotFound();
        $this->getJson($path.'/interviews/'.$interview->id)->assertOk();
        $this->getJson($path.'/evaluations/'.$evaluation->id)->assertOk()->assertJsonPath('data.details.id', $evaluation->id);
        $this->getJson($path.'/announcements')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $announcement->id);
        $this->getJson($path.'/surveys')->assertOk();
        $this->getJson($path.'/certificates/'.$certificate->id.'/file/download?format=json')->assertOk()
            ->assertJsonPath('content', base64_encode('%PDF-test'));
        $this->getJson($this->path($other->application->training_program_id).'/certificates/'.$certificate->id.'/file/preview')->assertNotFound();
        $this->assertSame(6, \Illuminate\Support\Facades\DB::table('security_audit_events')->where('outcome', 'success')->count());
        $this->assertSame(4, \Illuminate\Support\Facades\DB::table('security_audit_events')->where('action', 'scoped_lookup')->count());
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'download', 'resource_type' => 'certificate', 'resource_id' => $certificate->id,
            'actor_id' => $hr->id, 'program_id' => $program->id,
        ]);
        \Illuminate\Support\Facades\DB::connection()->beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'insert into') && str_contains($sql, 'security_audit_events')) {
                throw new \RuntimeException('private-diagnostic');
            }
        });
        $this->getJson($path.'/applicants')->assertOk();
        foreach (['/applicants/'.$applicant->id, '/applicants/'.$applicant->id.'/attachments/cv?format=json',
            '/certificates/'.$certificate->id.'/file/download'] as $suffix) {
            $this->getJson($path.$suffix)->assertStatus(503)->assertHeaderMissing('Content-Disposition')
                ->assertExactJson(['message' => __('messages.error.server_error')]);
        }
    }

    public function test_historical_attendance_only_returns_accepted_leave(): void
    {
        $trainee = $this->attendanceTrainee();
        $other = $this->attendanceTrainee();
        $accepted = $this->attendanceLeave($trainee, ['status' => 'accepted']);
        $pending = $this->attendanceLeave($trainee, ['status' => 'pending']);
        $this->attendanceLeave($trainee, ['status' => 'rejected']);
        $this->attendanceLeave($other, ['status' => 'accepted']);
        $absence = Absence::factory()->create([
            'trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'date' => $accepted->start_date,
        ]);
        $program = $trainee->application->trainingProgram;
        $this->travelTo($program->completionAt());
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $path = $this->path($program->id);

        $this->getJson($path.'/leave?status=pending')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $accepted->id)->assertJsonMissing(['id' => $pending->id]);
        $this->getJson($path.'/leave/'.$pending->id)->assertNotFound();
        $this->getJson($path.'/absences')->assertOk()->assertJsonPath('data.0.id', $absence->id)
            ->assertJsonPath('data.0.classification', 'excused');
        $this->getJson($path.'/attendance')->assertOk()->assertJsonPath('data.0.approved_leaves', 1);
        $this->getJson('/api/v1/attendance/leaves?training_program_id='.$program->id.'&trainee_id='.$trainee->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $accepted->id);
    }

    public function test_historical_application_form_is_readable_for_completed_and_archived_programs(): void
    {
        $trainee = $this->attendanceTrainee();
        $program = $trainee->application->trainingProgram;
        $form = $program->applicationForm()->create(['published_at' => now()]);
        $question = $form->questions()->create([
            'type' => 'single_choice',
            'prompt' => 'Preferred track',
            'display_order' => 0,
            'required' => true,
        ]);
        $question->options()->create(['label' => 'Backend', 'display_order' => 0]);

        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $path = $this->path($program->id);

        $this->travelTo($program->completionAt()->subSecond());
        $this->actingAs($hr, 'api')->getJson($path.'/application-form')->assertNotFound();

        $this->travelTo($program->completionAt());
        $this->getJson($path)->assertOk()->assertJsonPath('application_questions_count', 1);
        $this->getJson($path.'/application-form')->assertOk()
            ->assertJsonPath('form.questions.0.prompt', 'Preferred track')
            ->assertJsonPath('form.questions.0.options.0.label', 'Backend');

        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($path.'/application-form')->assertOk()
            ->assertJsonPath('form.questions.0.prompt', 'Preferred track');

        $program->forceFill(['drafted_at' => now()])->save();
        $this->getJson($path.'/application-form')->assertNotFound();
    }
}
