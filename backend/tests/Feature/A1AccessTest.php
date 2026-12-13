<?php

namespace Tests\Feature;

use App\Models\{Application, ApplicationAssign, Department, Evidence, Milestone, Program, Role, Task, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Storage};
use Tests\TestCase;

final class A1AccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        return $user;
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => '12345678',
        ])->assertOk()->json('data.token');
    }

    private function requestAs(string $token, string $url, string $method = 'GET')
    {
        // Separate requests must authenticate the bearer again, even in one PHP process.
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        return $this->json($method, '/api/v1/'.$url, [], ['Authorization' => 'Bearer '.$token]);
    }

    public function test_role_removal_and_foreign_records_with_real_bearers(): void
    {
        Storage::fake('private');
        $department = Department::factory()->create();
        $cycle = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(20), 'application_end_date' => today()->subDays(5),
            'start_date' => today()->subDay(), 'end_date' => today()->addMonth(),
        ]);
        $supervisor = $this->account('SUPERVISOR');
        $owner = $this->account('TRAINEE');
        $trainer = Trainer::factory()->create(['user_id' => $supervisor->id, 'department_id' => $department->id]);
        $team = ['trainer_id' => $trainer->id, 'department_id' => $department->id];
        $application = Application::factory()->create([
            'training_program_id' => $cycle->id, 'status' => 'assigned', 'cv' => 'private/owner.pdf',
        ]);
        ApplicationAssign::create(['application_id' => $application->id, 'trainer_id' => $trainer->id, 'status' => 'assigned']);
        $trainee = Trainee::factory()->create($team + ['user_id' => $owner->id, 'application_id' => $application->id]);
        $program = Program::factory()->create($team + ['training_program_id' => $cycle->id]);
        $phase = Milestone::factory()->create(['program_id' => $program->id]);
        $task = Task::factory()->create(['milestone_id' => $phase->id, 'trainee_id' => $trainee->id, 'deadline' => now()->addDay()]);
        $file = Evidence::factory()->create(['task_id' => $task->id]);
        Storage::disk('private')->put($application->cv, 'CV');
        Storage::disk('private')->put($file->evidence, 'work');

        $cv = "application/$application->id/attachments/cv";
        $detail = "task/tasks/$task->id";
        $download = "task/$file->id/download";
        $list = "task/$phase->id/tasks";
        $records = [$cv, "$cv?format=json", $detail, $download, "$download?format=json"];
        foreach ([...$records, $list] as $url) {
            $this->getJson('/api/v1/'.$url)->assertUnauthorized();
        }
        $hr = $this->login($this->account('HR'));
        $this->requestAs($hr, $cv)->assertOk();
        $this->requestAs($hr, $detail)->assertForbidden();
        $this->requestAs($hr, $download)->assertForbidden();

        $peer = $this->account('TRAINEE');
        Trainee::factory()->create($team + ['user_id' => $peer->id, 'application_id' => Application::factory()->create([
            'training_program_id' => $cycle->id, 'status' => 'active',
        ])->id]);
        $other = $this->account('SUPERVISOR');
        Trainer::factory()->create(['user_id' => $other->id, 'department_id' => $department->id]);
        foreach ([$peer, $other] as $stranger) {
            $token = $this->login($stranger);
            foreach ($records as $url) {
                $this->requestAs($token, $url)->assertForbidden();
            }
            if ($stranger === $peer) {
                $this->requestAs($token, $list)->assertOk()->assertJsonCount(0, 'data');
                $this->requestAs($token, "$detail/start", 'POST')->assertForbidden();
            } else {
                $this->requestAs($token, $list)->assertForbidden();
            }
        }
        foreach ([[$owner, $trainee], [$supervisor, $trainer]] as [$user, $profile]) {
            $token = $this->login($user);
            $urls = [...$records, $list];
            if ($user === $supervisor) {
                $urls[] = "task/$phase->id";
                $urls[] = "task/$phase->id/$task->id";
            } else {
                $urls[] = 'myProgram';
            }
            foreach ($urls as $url) {
                $this->requestAs($token, $url)->assertOk();
            }
            $this->requestAs($token, "$download?format=json")->assertJsonPath('content', base64_encode('work'));
            if ($user === $owner) {
                $this->requestAs($token, "$detail/start", 'POST')->assertOk();
                $this->requestAs($token, "$detail/start", 'POST')->assertForbidden();
            }
            $this->assertSame(1, DB::table('user_roles')->where('user_id', $user->id)->delete());
            $this->assertDatabaseHas($profile->getTable(), ['id' => $profile->id, 'user_id' => $user->id]);
            foreach ($urls as $url) {
                $this->requestAs($token, $url)->assertForbidden();
            }
            $this->requestAs($token, $user === $owner ? "$detail/start" : "$detail/feedback", 'POST')->assertForbidden();
            $user->roles()->attach(Role::where('role', $user === $owner ? 'SUPERVISOR' : 'TRAINEE')->sole());
            foreach ([...$records, $list] as $url) {
                $this->requestAs($token, $url)->assertForbidden();
            }
        }
    }

    public function test_logout_replay_session_version_and_expiry(): void
    {
        $user = $this->account('HR');
        $poll = 'notification/unread-count';
        $token = $this->login($user);
        $this->requestAs($token, $poll)->assertOk();
        $this->requestAs($token, 'auth/logout')->assertOk();
        $this->requestAs($token, $poll)->assertUnauthorized();
        $token = $this->login($user);
        $user->increment('session_version');
        $this->requestAs($token, $poll)->assertUnauthorized();
        $token = $this->login($user->fresh());
        $this->requestAs($token, $poll)->assertOk();
        $this->travel(config('jwt.ttl') + 1)->minutes();
        $this->requestAs($token, $poll)->assertUnauthorized();
    }

    public function test_export_ticket_throttle(): void
    {
        $url = '/api/v1/applicant-export-downloads/01J00000000000000000000000/1/ticket';
        for ($i = 0; $i < 30; $i++) {
            $this->postJson($url, [], ['Origin' => 'http://localhost'])->assertUnauthorized();
        }
        $this->postJson($url, [], ['Origin' => 'http://localhost'])->assertStatus(429)->assertHeader('Retry-After');
    }
}
