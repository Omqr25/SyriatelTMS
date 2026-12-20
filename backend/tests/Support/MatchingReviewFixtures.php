<?php

namespace Tests\Support;

use App\Jobs\AssessMatchingJob;
use App\Models\Application;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

trait MatchingReviewFixtures
{
    private const VECTORS = ['skills' => [1, 0], 'academic' => [1, 0], 'practical' => [0, 1]];

    private const URL = 'https://matching.test/api/v1/allocations/assess';

    private TrainingProgram $program;

    private User $hr;

    private Application $applicant;

    private Position $position;

    private string $url;

    private function fixtures(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'jwt.secret' => str_repeat('test-secret-', 8),
            'services.matching.shadow_enabled' => true,
            'services.matching.url' => 'https://matching.test',
            'services.matching.api_key' => 'synthetic-key',
        ]);
        $this->hr = $this->reviewer();
        $this->actingAs($this->hr, 'api');
        $this->program = TrainingProgram::factory()->create([
            'application_start_date' => today()->subWeek(), 'application_end_date' => today()->addDay(),
            'start_date' => today()->addWeek(), 'end_date' => today()->addMonth(),
        ]);
        $this->applicant = Application::factory()->forProgram($this->program)->create([
            'academic_major' => 'Invented Degree', 'technical_skills' => 'JavaScript', 'gpa' => 65,
            'extraction_status' => 'completed', 'cv_structured_data' => ['skills' => ['private-extraction']],
            'cv_embeddings' => self::VECTORS, 'embedding_model_version' => 'test-model', 'status' => 'pending',
        ]);
        $this->position = $this->position(['required_majors' => ['AI']]);
        $this->url = "/api/v1/training-programs/{$this->program->id}/matching";
    }

    private function reviewer(string $role = 'HR'): User
    {
        $actor = User::factory()->create();
        $actor->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $actor;
    }

    private function position(array $constraints): Position
    {
        return $this->ready($this->program->positions()->create([
            'title' => 'Networks', 'department_id' => Department::factory()->create()->id,
            'constraints' => $constraints, 'max_seats' => 1,
        ]));
    }

    private function ready(Position $position): Position
    {
        $position->forceFill([
            'embedding_status' => 'completed', 'embedding_model_version' => 'test-model', 'embeddings' => self::VECTORS,
        ])->save();

        return $position;
    }

    private function pair(Position $position): array
    {
        $rules = [];
        $constraints = $position->constraints;
        if (isset($constraints['min_gpa'])) {
            $rules[] = [
                'rule' => 'min_gpa', 'state' => 'ineligible', 'reason' => 'below_minimum',
                'evidence_source' => 'metadata.gpa', 'match_method' => 'inclusive_minimum',
            ];
        }
        if (isset($constraints['required_majors'])) {
            $rules[] = [
                'rule' => 'required_majors', 'state' => 'needs_review', 'reason' => 'unresolved_major',
                'evidence_source' => 'metadata.major', 'match_method' => 'registry',
            ];
        }
        foreach ($constraints['must_have_keywords'] ?? [] as $index => $term) {
            $rules[] = [
                'rule' => 'must_have_keywords', 'keyword_index' => $index, 'state' => 'needs_review',
                'reason' => 'unverified_keyword', 'evidence_source' => 'metadata.technical_skills', 'match_method' => 'registry',
            ];
        }

        return [
            'policy_version' => 'shadow-v2', 'registry_version' => 'test-v1',
            'candidate_id' => (string) $this->applicant->id, 'position_id' => (string) $position->id,
            'state' => $rules[0]['state'] ?? 'eligible', 'primary_reason' => $rules[0]['rule'] ?? null,
            'rules' => $rules,
        ];
    }

    private function enqueue(): int
    {
        return $this->postJson("$this->url/assessments")->assertAccepted()->json('data.assessment_id');
    }

    private function runBatch(?int $id = null): void
    {
        app()->call([new AssessMatchingJob($id ?? $this->enqueue()), 'handle']);
    }

    private function assess(): array
    {
        Http::fake([self::URL => fn () => Http::response([
            'pairs' => $this->program->positions()->get()->map($this->pair(...))->all(),
        ])]);
        $this->runBatch();

        return $this->getJson("$this->url/reviews")->assertOk()->json('data.cases.0');
    }

    private function body(array $case): array
    {
        return ['fingerprint' => $case['fingerprint'], 'version' => $case['version'], 'reason' => 'Evidence checked'];
    }
}
