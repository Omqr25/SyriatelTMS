<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Jobs\DeliverInboxPush;
use App\Models\Absence;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class CurrentHrProgramRecordsTest extends TestCase
{
    use AttendanceFixtures, RefreshDatabase;

    public function test_current_applicants_include_both_commitment_answers_only_without_previous_training(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12', 'UTC'));
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $applicants = Application::factory()->forProgram($this->program())->state(['status' => ApplicationStatus::PENDING]);
        $yes = $applicants->create(['commitment' => true, 'previous_training' => false]);
        $no = $applicants->create(['commitment' => false, 'previous_training' => false]);
        $applicants->create(['commitment' => true, 'previous_training' => true]);
        $applicants->create(['commitment' => false, 'previous_training' => true]);
        $applicants->create(['commitment' => null, 'previous_training' => false]);

        $ids = $this->getJson('/api/v1/hr/current/applicants')->assertOk()->json('data.*.id');
        $this->assertEqualsCanonicalizing([$yes->id, $no->id], $ids);
        $this->getJson('/api/v1/application')->assertOk()->assertJsonPath('data.*.id', [$yes->id]);
    }

    public function test_operational_lists_include_concurrent_programs_and_keep_history_separate(): void
    {
        Bus::fake([DeliverInboxPush::class]);
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $supervisor = $this->attendanceUser(UserRole::TRAINER);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->for($supervisor)->for($department)->create();
        $trainees = Trainee::factory()->for($trainer)->for($department);
        $current = [
            $this->program(['application_end_date' => '2030-07-15', 'start_date' => '2030-07-20']), // Registration.
            $this->program(['application_end_date' => '2030-07-12', 'start_date' => '2030-07-20']), // July 13 in Damascus.
            $this->program(['end_date' => '2030-07-13']), // Final day of training.
            $this->program(),
        ];
        $completed = $this->program(['end_date' => '2030-07-12']);
        $excluded = [
            $completed,
            $this->program(['completed_on' => '2030-07-13']),
            $this->program(['archived_at' => now()]),
            $this->program(['drafted_at' => now()]),
            $this->program([
                'application_start_date' => '2030-07-14',
                'application_end_date' => '2030-07-15',
                'start_date' => '2030-07-20',
            ]),
        ];

        foreach (array_merge($current, $excluded) as $index => $program) {
            $applicant = Application::factory()->forProgram($program)->create([
                'status' => ApplicationStatus::ACTIVE, 'full_name' => "Sample Applicant $index", 'gpa' => 80,
            ]);
            $trainee = $trainees->for(User::factory())->for($applicant)->create();
            $announcement = Announcement::factory()->for($hr, 'publisher')->for($program)->create();
            if (in_array($program, $current, true)) {
                $expectedApplicants[] = $applicant->id;
                $expectedTrainees[] = $trainee->id;
                $expectedAnnouncements[] = $announcement->id;
            }
        }

        Application::factory()->forProgram($current[0])->rejected()->create();
        $completedTrainee = $trainees->for(User::factory())->for(
            Application::factory()->forProgram($current[0])->create(['status' => ApplicationStatus::COMPLETED])
        )->create(['status' => TraineeStatus::COMPLETED]);
        Announcement::factory()->for($hr, 'publisher')->create(['training_program_id' => null]);
        Announcement::factory()->for(User::factory(), 'publisher')->for($current[0])->create();

        $headers = ['X-Training-Program' => (string) $completed->id];
        foreach (['applicants' => $expectedApplicants, 'trainees' => $expectedTrainees, 'announcements' => $expectedAnnouncements] as $list => $expected) {
            $path = "/api/v1/hr/current/$list";
            $this->actingAs($supervisor, 'api')->getJson($path)->assertForbidden();
            $payload = $this->actingAs($hr, 'api')->getJson($path."?training_program_id={$completed->id}", $headers)->assertOk();
            $this->assertEqualsCanonicalizing($expected, array_column($payload->json('data'), 'id'));
            $this->getJson("/api/v1/hr/historical-records/{$completed->id}/$list")->assertOk()
                ->assertJsonPath('total', 1);
        }

        $this->getJson('/api/v1/hr/current/applicants?search=Sample&gpa_eligibility=eligible&sort_by=name&limit=2&page=2')
            ->assertOk()->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.0.id', $expectedApplicants[2])->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/hr/current/trainees?status=completed')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $completedTrainee->id);

        $post = '/api/v1/announcement/hrSendAnnouncement';
        $content = ['title' => 'Schedule update', 'description' => 'Training begins at 9.'];
        $this->postJson($post, $content, ['X-Training-Program' => (string) $current[2]->id])
            ->assertConflict();
        $current[3]->update(['end_date' => '2030-07-12']);
        $this->postJson($post, $content, ['X-Training-Program' => (string) $current[1]->id])
            ->assertConflict()->assertJsonPath('code', 'INVALID_PROGRAM_PHASE');
        $created = $this->postJson($post, $content, ['X-Training-Program' => (string) $current[2]->id])
            ->assertOk()->assertJsonPath('data.training_program_id', $current[2]->id)
            ->assertJsonPath('data.audiences_count', 1)->json('data.id');
        $this->assertDatabaseHas('announcement_audiences', [
            'announcement_id' => $created,
            'audience_id' => Trainee::findOrFail($expectedTrainees[2])->user_id,
        ]);
    }

    public function test_recruitment_lists_and_feedback_use_all_recruiting_programs(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));
        $trainer = $this->attendanceTrainee()->trainer;
        $active = $this->program();
        $gap = $this->program(['start_date' => '2030-07-20']);
        $registration = $this->program(['application_end_date' => '2030-07-14', 'start_date' => '2030-07-20']);
        $ended = $this->program(['end_date' => '2030-07-12']);
        $archived = $this->program(['archived_at' => now()]);

        foreach ([$active, $gap, $registration, $ended, $archived] as $program) {
            $assigned[] = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::QUALIFIED])->id;
            $applicant = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::INTERVIEWED]);
            $interviewed[] = $applicant->id;
            $interviews[] = Interview::factory()->for($trainer)->for($applicant)->create();
        }
        $cancelled = Application::factory()->forProgram($active)->create(['status' => ApplicationStatus::FOR_INTERVIEW]);
        Interview::factory()->for($trainer)->for($cancelled)->create();
        Interview::factory()->for($trainer)->for($cancelled)->create(['cancelled_at' => now()]);

        $this->actingAs($trainer->user, 'api')->getJson('/api/v1/hr/current/interviews')->assertForbidden();
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $headers = ['X-Training-Program' => (string) $ended->id];
        foreach (['assigned-applications' => $assigned, 'interviews' => $interviewed] as $list => $ids) {
            $payload = $this->getJson("/api/v1/hr/current/$list?training_program_id={$ended->id}", $headers)->assertOk();
            $this->assertEqualsCanonicalizing(array_slice($ids, 0, 3), array_column($payload->json('data'), 'id'));
        }

        $this->getJson("/api/v1/hr/current/interviews/{$interviews[1]->id}/feedback")->assertOk();
        $this->getJson("/api/v1/hr/current/interviews/{$interviews[3]->id}/feedback")->assertNotFound();
        $this->getJson("/api/v1/hr/historical-records/{$ended->id}/interviews/{$interviews[3]->id}")->assertOk();
    }

    public function test_evaluations_follow_actual_grace_while_attendance_only_uses_current_programs(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));
        $trainer = $this->attendanceTrainee()->trainer;
        $programs = [
            $this->program(),
            $this->program(['end_date' => '2030-07-13']),
            $this->program(['start_date' => '2030-07-01', 'completed_on' => '2030-07-07']), // Last grace day.
            $this->program(['start_date' => '2030-07-01', 'end_date' => '2030-07-06']), // Same boundary without a completion marker.
            $this->program(['start_date' => '2030-07-01', 'completed_on' => '2030-07-06']), // Grace expired despite a later planned end.
            $this->program(['archived_at' => now()]),
        ];
        foreach ($programs as $index => $program) {
            $application = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::ACTIVE]);
            $trainees[] = $trainee = Trainee::factory()->for(User::factory()->state(['name' => "Sample Trainee $index"]))
                ->for($trainer)->for($trainer->department)->for($application)
                ->create(['status' => $program->hasEnded() ? TraineeStatus::COMPLETED : TraineeStatus::ACTIVE]);
            $evaluations[] = Evaluation::factory()->for($trainer)->for($trainee)->create()->id;
            $absences[] = Absence::factory()->for($trainer)->for($trainee)->create(['date' => '2030-07-10'])->id;
            $leaves[] = $this->attendanceLeave($trainee, ['status' => 'accepted', 'start_date' => '2030-07-11', 'end_date' => '2030-07-11'])->id;
        }
        $this->attendanceLeave($trainees[0], ['status' => 'pending']);
        $this->attendanceLeave($trainees[1], ['status' => 'rejected']);

        $evaluationPath = '/api/v1/hr/current/evaluations';
        $attendancePath = '/api/v1/hr/current/attendance';
        $this->actingAs($trainer->user, 'api')->getJson($evaluationPath)->assertForbidden();
        $this->getJson("$attendancePath/summary")->assertForbidden();
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $evaluationRows = $this->getJson($evaluationPath)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(array_slice($evaluations, 0, 4), array_column($evaluationRows, 'id'));
        $this->assertSame([false], array_values(array_unique(array_column($evaluationRows, 'historical'))));
        $this->travel(1)->days();
        $evaluationRows = $this->getJson($evaluationPath)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(array_slice($evaluations, 0, 2), array_column($evaluationRows, 'id'));
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));

        $historical = $programs[2]->id;
        $headers = ['X-Training-Program' => (string) $historical];
        $this->getJson("$attendancePath/summary?program_id=$historical&record_type=leave&date=2030-07-11&sort=name&direction=asc", $headers)
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $trainees[0]->id)
            ->assertJsonPath('data.0.approved_leaves', 1)->assertJsonPath('data.1.approved_leaves', 1);
        $this->getJson("$attendancePath/options", $headers)->assertOk()->assertJsonPath('data.programs', [])
            ->assertJsonPath('data.supervisors.0.id', $trainer->id);
        foreach (['absences' => $absences, 'leaves' => $leaves] as $list => $ids) {
            $payload = $this->getJson("$attendancePath/$list?program_id=$historical", $headers)->assertOk();
            $this->assertEqualsCanonicalizing(array_slice($ids, 0, 2), array_column($payload->json('data'), 'id'));
            $historyTab = $list === 'leaves' ? 'leave' : $list;
            $this->getJson("/api/v1/hr/historical-records/$historical/$historyTab")->assertOk()
                ->assertJsonPath('data.0.id', $ids[2]);
        }
        $this->getJson("$attendancePath/leaves?status=pending")->assertUnprocessable();
        $this->getJson("$attendancePath/trainees/{$trainees[0]->id}")->assertOk()->assertJsonPath('data.total_absences', 1);
        $this->getJson("$attendancePath/trainees/{$trainees[2]->id}")->assertNotFound();
        $this->getJson("/api/v1/hr/historical-records/$historical/evaluations/{$evaluations[2]}")->assertOk();
    }

    public function test_notification_rechecks_grace_and_requires_the_actual_recipient(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));
        $trainee = $this->attendanceTrainee();
        $program = $trainee->application->trainingProgram;
        $program->forceFill(['start_date' => '2030-07-01', 'end_date' => '2030-07-06', 'completed_on' => '2030-07-07'])->save();
        $evaluation = Evaluation::factory()->for($trainee)->for($trainee->trainer)->create();
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $notification = \App\Models\Notification::create([
            'type' => 'evaluation_completed', 'title' => 'Evaluation', 'description' => 'Saved',
            'metadata' => ['record_type' => 'evaluation', 'record_id' => $evaluation->id],
        ]);
        $notification->notified()->create(['notified_id' => $hr->id]);
        $path = "/api/v1/notification/{$notification->id}/destination";

        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api')->getJson($path)->assertNotFound();
        $this->actingAs($hr, 'api')->getJson('/api/v1/notification/myNotifications')->assertOk()
            ->assertJsonPath('data.0.destination_path', "/hr/notification/{$notification->id}");
        $this->getJson($path)->assertOk()->assertJsonPath('data.path', "/hr/trainees?tab=evaluations&record={$evaluation->id}");
        $this->travel(1)->days();
        $this->getJson($path)->assertOk()->assertJsonPath('data.path', "/hr/historical-records/{$program->id}?tab=evaluations&record={$evaluation->id}");

        $supervisor = $trainee->trainer->user;
        $interview = Interview::factory()->for($trainee->trainer)->for($trainee->application)->create();
        $notice = \App\Models\Notification::create([
            'type' => 'interview', 'title' => 'Interview', 'description' => 'Scheduled',
            'metadata' => ['interview_id' => $interview->id],
        ]);
        $notice->notified()->create(['notified_id' => $supervisor->id]);
        $this->actingAs($supervisor, 'api')->getJson("/api/v1/notification/{$notice->id}/destination")
            ->assertOk()->assertJsonPath('data.path', "/supervisor/interviews?record={$interview->id}");
    }

    public function test_current_trainees_are_filtered_by_trainer_before_pagination(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12'));
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $department = Department::factory()->create();
        [$trainer, $other] = Trainer::factory()->count(2)->for($department)->create(['user_id' => User::factory()]);
        $program = $this->program();
        $create = fn ($owner, $program, $status = TraineeStatus::ACTIVE) => Trainee::factory()
            ->for($owner)->for($department)->for(User::factory())
            ->for(Application::factory()->forProgram($program))->create(['status' => $status]);

        $first = $create($trainer, $program);
        $create($trainer, $program);
        $create($other, $program);
        $create($trainer, $program, TraineeStatus::COMPLETED);
        $create($trainer, $this->program(['archived_at' => now()]));

        $this->actingAs($hr, 'api')
            ->getJson("/api/v1/hr/current/trainees?trainer_id={$trainer->id}&status=active&limit=1&page=2")
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $first->id);
        $this->getJson('/api/v1/hr/current/trainees?trainer_id=invalid')->assertUnprocessable();
    }

    public function test_current_trainee_statuses_and_search_are_applied_before_pagination(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12'));
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $program = $this->program();
        $archived = $this->program(['archived_at' => now()]);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->for($department)->for(User::factory())->create();
        $create = fn ($program, $status, $name) => Trainee::factory()
            ->for($department)->for($trainer)
            ->for(User::factory()->state(['name' => $name]))
            ->for(Application::factory()->forProgram($program))
            ->create(['status' => $status]);

        foreach (TraineeStatus::cases() as $status) {
            $create($program, $status, 'Matching trainee');
            $create($archived, $status, 'Matching archived trainee');
        }
        $create($program, TraineeStatus::ACTIVE, 'Other trainee');

        $url = '/api/v1/hr/current/trainees';
        $this->actingAs($hr, 'api')->getJson($url)
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.status', 'active');
        $statuses = [];
        foreach ([1, 2] as $page) {
            $response = $this->getJson("$url?status=all&search=Matching&limit=2&page=$page")
                ->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.total_pages', 2)
                ->assertJsonPath('meta.current_page', $page)->assertJsonCount(2, 'data');
            array_push($statuses, ...array_column($response->json('data'), 'status'));
        }
        $this->assertEqualsCanonicalizing(array_column(TraineeStatus::cases(), 'value'), $statuses);

        foreach ($statuses as $status) {
            $this->getJson("$url?status=$status&search=Matching")
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', $status);
        }
        $this->getJson("$url?status=unknown")->assertUnprocessable();
    }

    public function test_hr_evaluation_employability_preserves_false_null_and_program_scope(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12', 'UTC'));
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api');
        $trainer = $this->attendanceTrainee()->trainer;
        $current = $this->program();
        $archive = $this->program(['archived_at' => now()]);
        $create = function (TrainingProgram $program, ?bool $answer, string $name) use ($trainer) {
            $trainee = Trainee::factory()->for(User::factory()->state(['name' => $name]))
                ->for($trainer)->for($trainer->department)->for(Application::factory()->forProgram($program))->create();

            return Evaluation::factory()->for($trainer)->for($trainee)->create(['potential_for_hiring' => $answer]);
        };

        $live = '/api/v1/hr/current/evaluations';
        $history = "/api/v1/hr/historical-records/{$archive->id}/evaluations";
        $answers = ['yes' => true, 'no' => false, 'unspecified' => null];
        foreach ([$live => $current, $history => $archive] as $path => $program) {
            foreach ($answers as $key => $answer) {
                $ids[$path][$key] = $create($program, $answer, "Sample $key")->id;
            }
        }

        foreach ([$live, $history] as $path) {
            $this->getJson($path)->assertOk()->assertJsonCount(3, 'data');
            $this->getJson("$path?employability=all")->assertOk()->assertJsonCount(3, 'data');
            foreach ($answers as $key => $answer) {
                $this->getJson("$path?employability=$key")->assertOk()->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.id', $ids[$path][$key])
                    ->assertJsonStructure(['data' => [['potential_for_hiring']]])
                    ->assertJsonPath('data.0.potential_for_hiring', $answer);
            }
            $this->getJson("$path?employability=invalid")->assertUnprocessable();
        }

        foreach (range(1, 21) as $index) {
            $last = $create($archive, false, "Matching $index");
        }
        $create($archive, true, 'Matching other');
        $this->getJson("$history?search=Matching&employability=no&direction=asc&page=2")
            ->assertOk()->assertJsonPath('total', 21)->assertJsonPath('current_page', 2)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $last->id)
            ->assertJsonPath('data.0.potential_for_hiring', false);
    }

    private function program(array $overrides = []): TrainingProgram
    {
        return TrainingProgram::factory()->create($overrides + [
            'application_start_date' => '2030-06-15',
            'application_end_date' => '2030-07-05',
            'start_date' => '2030-07-10',
            'end_date' => '2030-07-31',
        ]);
    }
}
