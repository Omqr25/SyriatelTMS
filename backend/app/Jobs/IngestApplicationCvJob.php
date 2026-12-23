<?php

namespace App\Jobs;

use App\Models\TrainingProgram;
use App\Enums\TrainingProgramOperation;
use App\Services\Training\ProgramLifecycleGuard;
use App\Models\Application;
use App\Services\Matching\CandidateMetadata;
use App\Services\Matching\MatchingServiceException;
use App\Services\MatchingServiceClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

class IngestApplicationCvJob implements ShouldQueue
{
    use CorrelatesAuditRequests, Queueable;

    private const MAX_CV_BYTES = 10 * 1024 * 1024;

    public int $tries = 3;

    public int $timeout = 210;

    public array $backoff = [30, 120];

    public function __construct(public int $applicationId, public bool $force = false)
    {
        $this->captureAuditRequest();
        $this->onConnection('matching')->onQueue('matching')->afterCommit();
    }

    public function handle(MatchingServiceClient $client): void
    {
        $application = Application::query()->withStoredCv()->find($this->applicationId);
        if ($application && app(ProgramLifecycleGuard::class)->denial($application->trainingProgram, TrainingProgramOperation::Recruit)) {
            return;
        }

        if ($application === null) {
            return;
        }

        $metadata = CandidateMetadata::for($application);
        $hash = null;
        try {
            $content = $this->readCv($application->cv);
            if (strlen($content) > self::MAX_CV_BYTES) {
                throw new MatchingServiceException('The stored CV exceeds the matching service size limit.', 413);
            }

            $hash = hash('sha256', $content);
            if (! $this->force && $application->cv_hash === $hash && $application->extraction_status === 'completed'
                && $this->validParsedCv($application->cv_structured_data)
                && MatchingServiceClient::validVectors($application->cv_embeddings)
                && filled($application->embedding_model_version)) {
                return;
            }

            $extension = strtolower(pathinfo($application->cv, PATHINFO_EXTENSION));
            if (! in_array($extension, ['pdf', 'docx'], true)) {
                throw new MatchingServiceException('The stored CV must be a PDF or DOCX file.', 415);
            }

            $response = $client->ingest($content, "cv.{$extension}", $metadata);
            $attributes = $this->extractionAttributes($response, $hash);
        } catch (MatchingServiceException $error) {
            if (in_array($error->httpStatus, [400, 413, 415, 422], true)) {
                $attributes = $this->failedAttributes($hash, match ($error->httpStatus) {
                    413 => 'The CV exceeds the matching service size limit.',
                    415 => 'The CV is not a supported PDF or DOCX file.',
                    default => 'The matching service rejected the CV as invalid.',
                });
            } else {
                if ($this->attempts() >= $this->tries) {
                    $this->persist($application, $metadata, $this->failedAttributes($hash, $error->getMessage()));
                }

                throw $error;
            }
        }

        $this->persist($application, $metadata, $attributes);
    }

    private function readCv(string $path): string
    {
        try {
            $stream = Storage::disk('private')->readStream($path);
        } catch (FilesystemException) {
            throw new MatchingServiceException('The stored CV could not be read.');
        }

        if (! is_resource($stream)) {
            throw new MatchingServiceException('The stored CV could not be read.');
        }

        try {
            $content = stream_get_contents($stream, self::MAX_CV_BYTES + 1);
        } finally {
            fclose($stream);
        }

        if ($content === false) {
            throw new MatchingServiceException('The stored CV could not be read.');
        }

        return $content;
    }

    private function extractionAttributes(array $response, string $hash): array
    {
        $status = $response['extraction_status'] ?? null;
        $version = $response['model_version'] ?? null;
        $parsed = $response['parsed_cv'] ?? null;
        $vectors = $response['vectors'] ?? null;
        $method = $response['extraction_method'] ?? null;

        if (($response['candidate_id'] ?? null) !== (string) $this->applicationId
            || ($response['cv_hash'] ?? null) !== $hash
            || ! in_array($status, ['completed', 'needs_ocr', 'failed'], true)
            || ! is_string($version) || trim($version) === '' || mb_strlen($version) > 255
            || ($status === 'completed' && (! $this->validParsedCv($parsed)
                || ! MatchingServiceClient::validVectors($vectors)
                || ! in_array($method, ['llm', 'fallback_heuristic'], true)))) {
            throw new MatchingServiceException('The matching service returned an invalid CV ingestion result.');
        }

        return [
            'cv_hash' => $hash,
            'extraction_status' => $status,
            'extraction_error' => match ($status) {
                'needs_ocr' => 'The CV needs OCR before it can be matched.',
                'failed' => 'The matching service could not parse the CV.',
                default => $method === 'fallback_heuristic' && filled($response['extraction_error'] ?? null)
                    ? 'The matching service used fallback CV extraction.' : null,
            },
            'cv_structured_data' => $status === 'completed' ? $parsed : null,
            'cv_embeddings' => $status === 'completed' ? $vectors : null,
            'embedding_model_version' => $version,
        ];
    }

    private function validParsedCv(mixed $parsed): bool
    {
        $lists = ['skills', 'certifications', 'languages'];
        $text = ['experience_summary', 'education_summary', 'projects_summary'];
        if (! is_array($parsed) || array_diff(array_keys($parsed), [...$lists, ...$text, 'cv_completeness_score'])) {
            return false;
        }

        foreach ($lists as $field) {
            if (! is_array($parsed[$field] ?? null) || ! array_is_list($parsed[$field])) {
                return false;
            }
            foreach ($parsed[$field] as $value) {
                if (! is_string($value)) {
                    return false;
                }
            }
        }
        foreach ($text as $field) {
            if (! is_string($parsed[$field] ?? null)) {
                return false;
            }
        }

        $score = $parsed['cv_completeness_score'] ?? null;

        return (is_float($score) || is_int($score)) && $score >= 0 && $score <= 1;
    }

    private function failedAttributes(?string $hash, string $error): array
    {
        return [
            'cv_hash' => $hash,
            'extraction_status' => 'failed',
            'extraction_error' => $error,
            'cv_structured_data' => null,
            'cv_embeddings' => null,
            'embedding_model_version' => null,
        ];
    }

    private function persist(Application $application, array $metadata, array $attributes): void
    {
        DB::transaction(function () use ($application, $metadata, $attributes): void {
            $program = TrainingProgram::sharedLock()->find($application->training_program_id);
            if (! $program || app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Recruit)) {
                return;
            }
            $current = Application::query()->lockForUpdate()->find($this->applicationId);
            if ($current === null || $current->training_program_id !== $application->training_program_id || $current->cv !== $application->cv
                || CandidateMetadata::for($current) !== $metadata
                || ($current->extraction_status === 'completed' && (
                    $current->matching_revision !== $application->matching_revision
                    || $application->extraction_status !== 'completed'
                    || $current->cv_hash !== $application->cv_hash
                    || $current->embedding_model_version !== $application->embedding_model_version
                ))) {
                return;
            }

            // An identical re-extraction still starts a new evidence revision.
            $current->forceFill([...$attributes, 'matching_revision' => (string) Str::uuid()]);
            $current->cv_vector_fingerprint = $current->extraction_status === 'completed'
                ? CandidateMetadata::vectorFingerprint($current) : null;
            $current->save();
        }, 3);
    }
}
