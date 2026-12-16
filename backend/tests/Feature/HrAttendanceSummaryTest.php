<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Absence;
use Tests\Support\AttendanceFixtures;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\TestCase;

class HrAttendanceSummaryTest extends TestCase
{
    use AttendanceFixtures, UsesIsolatedForwardMigrations;

    public function test_summary_counts_requests_not_days_and_preserves_existing_read_scopes(): void
    {
        // Exercise role checks during the fixture program, before expiry ends the trainee session.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 10:00:00', 'Asia/Damascus'));
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $trainee = $this->attendanceTrainee();
        $historical = $this->attendanceTrainee();
        $historical->update(['status' => 'completed']);
        $this->attendanceTrainee()->update(['status' => 'inactive']);
        $deleted = Absence::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'date' => '2026-11-26']);
        $deleted->delete();
        Absence::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'date' => '2026-11-25']);
        $this->attendanceLeave($trainee, ['status' => 'accepted', 'start_date' => '2026-11-23', 'end_date' => '2026-11-25']);
        $this->attendanceLeave($trainee, ['status' => 'accepted']);
        $this->attendanceLeave($trainee, ['status' => 'rejected']);
        $this->attendanceLeave($trainee, ['status' => 'pending']);
        $this->attendanceLeave($historical, ['status' => 'accepted']);

        $url = '/api/v1/attendance/summary';
        $this->actingAs($trainee->user, 'api')->getJson($url)->assertForbidden();
        $this->actingAs($trainee->trainer->user, 'api')->getJson($url)->assertForbidden();
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api')
            ->getJson("$url?sort=approved_leaves&direction=desc")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $trainee->id)
            ->assertJsonPath('data.0.total_absences', 1)
            ->assertJsonPath('data.0.approved_leaves', 2)
            ->assertJsonPath('data.1.id', $historical->id)
            ->assertJsonPath('data.1.approved_leaves', 1);
        $this->getJson("$url?record_type=leave&date=2026-11-24")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.approved_leaves', 2);
        $this->getJson("$url?record_type=absence&classification=excused&date=2026-11-25")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trainee->id);
        $this->getJson("$url?recorded=without&supervisor_id={$historical->trainer_id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $historical->id);
        $this->getJson("$url?search=".urlencode($trainee->user->email))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trainee->id);
        $this->getJson("$url?program_id={$historical->application->training_program_id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $historical->id);
        $this->getJson('/api/v1/attendance/trainees')->assertOk()->assertJsonMissingPath('data.0.approved_leaves');
        $this->getJson("/api/v1/attendance/leaves?trainee_id={$trainee->id}")->assertOk()->assertJsonCount(2, 'data');
    }
}
