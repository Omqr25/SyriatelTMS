<?php

namespace Tests\Feature;

use App\Models\GalleryPhoto;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\GuestApplicationSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class A5AccessInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_documented_routes_match_the_registered_access_surface(): void
    {
        $this->assertSame(0, Artisan::call('route:list', ['--json' => true]));
        $routes = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $actual = [];
        foreach ($routes as $route) {
            $export = str_starts_with($route['uri'], 'api/v1/applicant-export-downloads/');
            if ($export) {
                $this->assertContains('auth:api', $route['middleware']);
                $this->assertContains('role:HR', $route['middleware']);
                $this->assertContains(\App\Http\Middleware\UseApplicantExportToken::class, $route['middleware']);
                $this->assertContains(\App\Http\Middleware\EnsureApiSessionIsCurrent::class, $route['middleware']);
            } elseif (in_array('auth:api', $route['middleware'], true)) {
                continue;
            }
            $actual[] = str_replace('|', '/', $route['method']).' /'.ltrim($route['uri'], '/');
        }

        $inventory = file_get_contents(base_path('docs/public-access.md'));
        preg_match_all('/^\| `([A-Z\/]+ \/[^`]*)` \|/m', $inventory, $matches);
        $this->assertEqualsCanonicalizing($matches[1], $actual);
        foreach ($actual as $route) {
            $this->assertMatchesRegularExpression(
                '/^\| `'.preg_quote($route, '/').'` .*\| Pending sign-off \|$/m', $inventory
            );
        }
    }

    public function test_public_program_reads_exclude_hidden_records_and_management_fields(): void
    {
        $this->freezeSecond();
        $program = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDay(), 'application_end_date' => today()->addDay(),
            'start_date' => today()->addDays(2), 'end_date' => today()->addMonth(),
        ]);
        $form = $program->applicationForm()->create(['published_at' => now()]);
        $question = $form->questions()->create([
            'prompt' => 'Select one', 'type' => 'single_choice', 'required' => true, 'display_order' => 1,
        ]);
        $question->options()->createMany([
            ['label' => 'One', 'display_order' => 1], ['label' => 'Two', 'display_order' => 2],
        ]);
        $url = '/api/v1/training_program';
        foreach (['drafted_at', 'archived_at'] as $column) {
            $hidden = TrainingProgram::factory()->create([$column => now()]);
            $this->getJson("$url/$hidden->id")->assertNotFound();
            $this->getJson("$url/$hidden->id/checkProgramStatus")->assertNotFound();
        }
        $fields = ['id', 'name', 'description', 'application_start_date', 'application_end_date',
            'start_date', 'end_date', 'status', 'phase', 'lifecycle_phase', 'is_draft',
            'administratively_archived_at', 'completion_at', 'archived_at'];
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertExactJsonStructure(['message', 'data' => ['*' => $fields]]);
        foreach (["$url/$program->id", "$url/openProgram"] as $path) {
            $this->getJson($path)->assertOk()->assertJsonPath('data.id', $program->id)
                ->assertExactJsonStructure(['message', 'data' => $fields]);
        }
        $this->getJson("$url/$program->id/checkProgramStatus")->assertOk()
            ->assertExactJsonStructure(['message', 'data'])->assertJsonPath('data', 'Open');
        $this->getJson("$url/openProgram?include=application_form")->assertForbidden()
            ->assertExactJson(['reason' => 'application_verification_required']);
        $fields['application_form'] = ['id', 'questions' => ['*' => [
            'id', 'prompt', 'type', 'required', 'min_value', 'max_value', 'options' => ['*' => ['id', 'label']],
        ]]];
        $this->getJson("$url/openProgram?include=application_form", [
            'X-Application-Session' => GuestApplicationSession::issue(),
        ])->assertOk()->assertJsonPath('data.application_form.questions.0.options.1.label', 'Two')
            ->assertExactJsonStructure(['message', 'data' => $fields]);
    }

    public function test_public_health_policy_and_gallery_fields(): void
    {
        $this->getJson('/api/health-check')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/api/v1/auth/password-policy')->assertOk()
            ->assertExactJson(['minimum' => config('auth.accounts.password_min')]);
        GalleryPhoto::create(['title' => 'Published', 'description' => 'Example', 'image_path' => 'private/example.webp']);
        $this->getJson('/api/v1/gallery')->assertOk()->assertDontSee('private/example.webp', false)
            ->assertExactJsonStructure([
                'current_page', 'data' => ['*' => ['id', 'title', 'description', 'image_version']],
                'first_page_url', 'from', 'last_page', 'last_page_url',
                'links' => ['*' => ['url', 'label', 'page', 'active']],
                'next_page_url', 'path', 'per_page', 'prev_page_url', 'to', 'total',
            ]);
    }

    public function test_only_successful_login_returns_the_callers_profile_and_token(): void
    {
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $url = '/api/v1/auth/login';
        $this->postJson($url, ['email' => $user->email, 'password' => 'incorrect-password'])
            ->assertUnauthorized()->assertExactJsonStructure(['message', 'data'])->assertJsonPath('data', null);
        $this->postJson($url, ['email' => $user->email, 'password' => '12345678'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)
            ->assertExactJsonStructure(['message', 'data' => ['token', 'user' => [
                'id', 'name', 'email', 'phone_number', 'status',
                'role' => ['*' => ['id', 'role', 'assigned_at']],
                'department' => ['id', 'name', 'location'],
            ]]]);
    }
}
