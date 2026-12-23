<?php

namespace Tests\Feature;

use App\Jobs\IngestApplicationCvJob;
use App\Jobs\MatchApplicationJob;
use App\Models\Application;
use App\Models\TrainingProgram;
use App\Services\Matching\CandidateMetadata;
use App\Services\Matching\MatchingServiceException;
use App\Services\MatchingServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MatchingCvIngestionTest extends TestCase
{
    use RefreshDatabase;

    private const CV = "%PDF-1.4\nTest CV contents";

    private const INGEST_URL = 'http://matching.test/api/v1/candidates/ingest';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.matching.url' => 'http://matching.test',
            'services.matching.api_key' => 'testing-api-key',
        ]);
        Storage::fake('private');
        Http::preventStrayRequests();
    }

    public function test_successful_guest_submission_queues_ingestion_instead_of_calling_fastapi(): void
    {
        Bus::fake();
        Http::fake();

        $program = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDay(),
            'application_end_date' => today()->addDay(),
            'start_date' => today()->addDays(2),
            'end_date' => today()->addDays(20),
        ]);
        $pdf = static fn () => \Tests\Support\PdfUpload::make('document.pdf');

        $this->withHeader('X-Application-Session', \App\Services\Training\GuestApplicationSession::issue());
        $this->post('/api/v1/application', [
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
            'academic_major' => 'AI',
            'technical_skills' => 'Programming',
            'national_id_number' => '12345678901',
            'cv' => $pdf(),
            'national_id' => $pdf(),
            'academic_qualification' => $pdf(),
            'personal_photo' => $pdf(),
        ], ['Accept' => 'application/json'])->assertCreated();

        $application = Application::sole();
        $this->assertSame('AI', $application->getRawOriginal('academic_major'));
        $this->assertSame('pending', $application->extraction_status);
        Storage::disk('private')->assertExists($application->cv);
        Bus::assertDispatched(IngestApplicationCvJob::class, fn ($job) => $job->applicationId === $application->id
            && $job->connection === 'matching' && $job->queue === 'matching' && $job->afterCommit);
        Http::assertNothingSent();
    }

    public function test_ingestion_sends_sanitized_metadata_and_reuses_a_completed_hash(): void
    {
        $application = $this->application();
        Bus::fake();
        $hash = hash('sha256', self::CV);
        $response = $this->completedResponse($application);
        Http::fake([self::INGEST_URL => function (Request $request) use ($response, $application) {
            $this->assertTrue($request->hasHeader('X-API-Key', 'testing-api-key'));
            $body = $request->body();
            $this->assertStringContainsString('name="cv_file"; filename="cv.pdf"', $body);
            $this->assertStringContainsString(self::CV, $body);
            $this->assertSame(1, preg_match('/name="metadata"\r\n(?:[^\r\n]+\r\n)*\r\n([^\r\n]+)/', $body, $matches));

            $metadata = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame((string) $application->id, $metadata['candidate_id']);
            $this->assertSame('damascus', $metadata['city']);
            $this->assertSame('Damascus University', $metadata['program']);
            $this->assertSame(5, $metadata['year_of_study']);
            $this->assertSame(['Laravel', 'ASP.NET', 'C++', 'React'], $metadata['technical_skills']);
            $this->assertSame('Built a portfolio.', $metadata['additional_info']);
            foreach (['full_name', 'email', 'phone_number', 'home_address', 'national_id_number', 'birth_date'] as $field) {
                $this->assertArrayNotHasKey($field, $metadata);
            }
            foreach (['Private Name', 'private@example.test', '0987654321', '12345678901', 'Hidden Street'] as $value) {
                $this->assertStringNotContainsString($value, $matches[1]);
            }

            return Http::response($response);
        }]);

        $this->ingest($application);
        $application->refresh();
        $this->assertSame('completed', $application->extraction_status);
        $this->assertSame($hash, $application->cv_hash);
        $this->assertSame('test-embedding-v1', $application->embedding_model_version);
        $this->assertEquals($response['parsed_cv'], $application->cv_structured_data);
        $this->assertEquals($response['vectors'], $application->cv_embeddings);
        $this->assertArrayNotHasKey('cv_structured_data', $application->toArray());

        $revision = $application->matching_revision;
        $this->assertNotNull($revision);
        $this->assertArrayNotHasKey('matching_revision', $application->toArray());
        $this->ingest($application);
        Http::assertSentCount(1);
        Bus::assertDispatchedTimes(MatchApplicationJob::class, 1);
        Bus::assertDispatched(MatchApplicationJob::class, fn ($job) => $job->applicationId === $application->id
            && $job->programId === $application->training_program_id && $job->afterCommit
            && $job->connection === 'matching' && $job->queue === 'matching');
        $this->assertSame($revision, $application->refresh()->matching_revision);

        (new IngestApplicationCvJob($application->id, force: true))->handle(app(MatchingServiceClient::class));
        $this->assertNotSame($revision, $application->refresh()->matching_revision);
    }

    public function test_dispatch_failure_does_not_undo_ingestion(): void
    {
        $application = $this->application();
        Http::fake([self::INGEST_URL => Http::response($this->completedResponse($application))]);
        Bus::shouldReceive('dispatch')->once()->with(\Mockery::type(MatchApplicationJob::class))
            ->andThrow(new \RuntimeException('Queue unavailable'));

        $this->ingest($application);

        $this->assertSame('completed', $application->refresh()->extraction_status);
        $this->assertSame(CandidateMetadata::vectorFingerprint($application), $application->cv_vector_fingerprint);
        $this->assertArrayNotHasKey('cv_vector_fingerprint', $application->toArray());
    }

    public function test_shadow_extraction_does_not_fill_in_a_missing_commitment(): void
    {
        config(['services.matching.shadow_enabled' => true]);
        $application = $this->application(['commitment' => null]);
        Http::fake([self::INGEST_URL => Http::response($this->completedResponse($application))]);

        $this->ingest($application);
        Http::assertSent(fn (Request $request) => str_contains($request->body(), '"full_time_commitment":null'));
        $this->assertSame('completed', $application->refresh()->extraction_status);
        $this->assertNull(CandidateMetadata::allocationPayload($application)['metadata']['full_time_commitment']);
        config(['services.matching.shadow_enabled' => false]);
        $this->assertFalse(CandidateMetadata::for($application)['full_time_commitment']);
    }

    public function test_ocr_and_permanent_rejection_leave_no_vectors_or_upstream_error_body(): void
    {
        Bus::fake();
        $needsOcr = $this->application();
        $rejected = $this->application(['national_id_number' => '12345678902']);
        Http::fakeSequence(self::INGEST_URL)
            ->push([
                'candidate_id' => (string) $needsOcr->id,
                'cv_hash' => hash('sha256', self::CV),
                'extraction_status' => 'needs_ocr',
                'extraction_method' => 'none',
                'extraction_error' => 'Private upstream diagnostic',
                'parsed_cv' => null,
                'vectors' => null,
                'model_version' => 'test-embedding-v1',
            ])
            ->push(['detail' => 'Private upstream diagnostic'], 422);

        $this->ingest($needsOcr);
        $this->ingest($rejected);

        $this->assertDatabaseHas('applications', [
            'id' => $needsOcr->id,
            'extraction_status' => 'needs_ocr',
            'extraction_error' => 'The CV needs OCR before it can be matched.',
            'cv_structured_data' => null,
            'cv_embeddings' => null,
        ]);
        $this->assertDatabaseHas('applications', [
            'id' => $rejected->id,
            'extraction_status' => 'failed',
            'extraction_error' => 'The matching service rejected the CV as invalid.',
            'cv_structured_data' => null,
            'cv_embeddings' => null,
        ]);
        Http::assertSentCount(2);
        Bus::assertNotDispatched(MatchApplicationJob::class);
    }

    public function test_transient_http_errors_are_retried_and_a_mismatched_response_cannot_complete_a_cv(): void
    {
        $application = $this->application();
        Http::fakeSequence(self::INGEST_URL)
            ->pushStatus(503)
            ->push(array_replace($this->completedResponse($application), ['cv_hash' => str_repeat('0', 64)]));

        try {
            $this->ingest($application);
            $this->fail('Ingestion accepted an unrelated CV hash.');
        } catch (MatchingServiceException $error) {
            $this->assertSame('The matching service returned an invalid CV ingestion result.', $error->getMessage());
        }

        Http::assertSentCount(2);
        $this->assertSame('pending', $application->fresh()->extraction_status);
    }

    public function test_an_inflight_response_does_not_overwrite_a_new_cv_path(): void
    {
        $application = $this->application();
        Http::fake([self::INGEST_URL => function () use ($application) {
            $application->update(['cv' => 'cv/replacement.pdf']);

            return Http::response($this->completedResponse($application));
        }]);

        $this->ingest($application);

        $this->assertDatabaseHas('applications', [
            'id' => $application->id,
            'cv' => 'cv/replacement.pdf',
            'extraction_status' => 'pending',
            'cv_hash' => null,
        ]);
    }

    public function test_backfill_scopes_jobs_to_the_program_and_supports_forcing_a_reindex(): void
    {
        Bus::fake();
        $first = TrainingProgram::factory()->create();
        $second = TrainingProgram::factory()->create();
        $pending = $this->application(['training_program_id' => $first->id]);
        $completed = $this->application([
            'training_program_id' => $first->id,
            'extraction_status' => 'completed',
            'national_id_number' => '12345678902',
            'phone_number' => '0987654322',
        ]);
        $this->application(['training_program_id' => $second->id, 'national_id_number' => '12345678903']);

        $this->artisan('matching:ingest-cvs', ['program' => $first->id])
            ->expectsOutput('Queued 1 CV for ingestion.')->assertSuccessful();
        Bus::assertDispatched(IngestApplicationCvJob::class, fn ($job) => $job->applicationId === $pending->id && ! $job->force);
        Bus::assertDispatchedTimes(IngestApplicationCvJob::class, 1);

        $this->artisan('matching:ingest-cvs', ['program' => $first->id, '--force' => true])
            ->expectsOutput('Queued 2 CVs for ingestion.')->assertSuccessful();
        Bus::assertDispatched(IngestApplicationCvJob::class, fn ($job) => $job->applicationId === $completed->id && $job->force);
        Bus::assertDispatchedTimes(IngestApplicationCvJob::class, 3);
    }

    private function application(array $attributes = []): Application
    {
        $path = 'cv/stored.pdf';
        Storage::disk('private')->put($path, self::CV);

        return Application::factory()->create($attributes + [
            'training_program_id' => $attributes['training_program_id'] ?? TrainingProgram::factory()->recruiting(),
            'full_name' => 'Private Name',
            'national_id_number' => '12345678901',
            'email' => fake()->unique()->safeEmail(),
            'phone_number' => '0987654321',
            'home_address' => 'Hidden Street',
            'city' => 'damascus',
            'university' => 'Damascus University',
            'year_of_study' => 'final year',
            'technical_skills' => 'Laravel, ASP.NET؛ C++, private@example.test, React, 12345678901',
            'additional_info' => 'Private Name https://site.example.org 0987654321 Hidden Street Built a portfolio.',
            'cv' => $path,
        ]);
    }

    private function ingest(Application $application): void
    {
        (new IngestApplicationCvJob($application->id))->handle(app(MatchingServiceClient::class));
    }

    private function completedResponse(Application $application): array
    {
        return [
            'candidate_id' => (string) $application->id,
            'cv_hash' => hash('sha256', self::CV),
            'extraction_status' => 'completed',
            'extraction_method' => 'fallback_heuristic',
            'extraction_error' => null,
            'parsed_cv' => [
                'skills' => ['Laravel'],
                'experience_summary' => 'Software intern.',
                'education_summary' => '',
                'projects_summary' => '',
                'certifications' => [],
                'languages' => [],
                'cv_completeness_score' => 0.8,
            ],
            'vectors' => ['skills' => [1, 0], 'academic' => [0, 1], 'practical' => [1, 0]],
            'model_version' => 'test-embedding-v1',
        ];
    }
}
