<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class SupervisorAccountTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = '/api/v1/supervisor/profile';

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
    }

    public function test_profile_returns_the_signed_in_supervisors_own_work_and_contact_details(): void
    {
        $supervisor = $this->userWithRole('SUPERVISOR');
        $department = Department::factory()->create(['name' => 'Network Operations', 'location' => 'damascus']);
        Trainer::factory()->forUser($supervisor)->forDepartment($department)->create();

        $this->getJson(self::PROFILE)->assertUnauthorized();

        $this->withToken(JWTAuth::fromUser($supervisor))->getJson(self::PROFILE)
            ->assertOk()
            ->assertJsonPath('data.personal_information', ['name' => $supervisor->name])
            ->assertJsonPath('data.contact_information', [
                'email' => $supervisor->email,
                'phone_number' => $supervisor->phone_number,
            ])
            ->assertJsonPath('data.work_information', [
                'job_title' => null,
                'department' => $department->name,
                'department_location' => $department->location,
            ]);
    }

    public function test_supervisor_can_set_and_clear_only_their_own_job_title(): void
    {
        $user = $this->userWithRole('SUPERVISOR');
        $department = Department::factory()->create();
        Trainer::factory()->forUser($user)->forDepartment($department)->create();
        $other = Trainer::factory()->forUser(User::factory()->create())->forDepartment($department)->create();
        $this->withToken(JWTAuth::fromUser($user));
        $this->patchJson(self::PROFILE, ['job_title' => str_repeat('x', 151)])
            ->assertUnprocessable()->assertJsonValidationErrors('job_title');
        $this->patchJson(self::PROFILE, ['job_title' => '  مهندس شبكات  ', 'trainer_id' => $other->id])
            ->assertOk()->assertJsonPath('data.job_title', 'مهندس شبكات');
        $this->getJson(self::PROFILE)->assertJsonPath('data.work_information.job_title', 'مهندس شبكات');
        $this->assertNull($other->fresh()->job_title);
        $this->patchJson(self::PROFILE, ['job_title' => null])->assertOk();
        $this->assertNull($user->trainer()->firstOrFail()->job_title);
    }

    public function test_trainee_cannot_access_the_supervisor_profile_endpoint(): void
    {
        $trainee = $this->userWithRole('TRAINEE');

        $this->withToken(JWTAuth::fromUser($trainee))->getJson(self::PROFILE)->assertForbidden();
        $this->patchJson(self::PROFILE, ['job_title' => 'Lead'])->assertForbidden();
    }

    public function test_supervisor_can_change_their_password_with_the_current_password(): void
    {
        $supervisor = $this->userWithRole('SUPERVISOR');
        $this->withToken(JWTAuth::fromUser($supervisor));
        $passwordChange = [
            'current_password' => '12345678',
            'new_password' => 'Updated-password-2026',
            'new_password_confirmation' => 'Updated-password-2026',
        ];

        $this->postJson('/api/v1/auth/changePassword', ['current_password' => 'incorrect'] + $passwordChange)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        $this->assertTrue(Hash::check('12345678', $supervisor->fresh()->password));

        $this->postJson('/api/v1/auth/changePassword', $passwordChange)->assertOk();
        $this->assertTrue(Hash::check($passwordChange['new_password'], $supervisor->fresh()->password));
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }
}
