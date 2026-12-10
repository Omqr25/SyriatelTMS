<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Jobs\DeliverInboxPush;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Department;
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
