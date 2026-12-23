<?php

namespace App\Services\Matching;

use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;

final class MatchingInputs
{
    public static function capture(TrainingProgram $program, bool $lock = false, ?int $applicationId = null, bool $allowPending = false): array
    {
        $pool = $program->applications()->eligibleForMatching()->withStoredCv()
            ->when($applicationId !== null, fn ($query) => $query->whereKey($applicationId))
            ->when($lock, fn ($query) => $query->lockForUpdate());
        if (! $allowPending && (clone $pool)->where('extraction_status', 'pending')->exists()) {
            throw new AllocationProblem('applications_pending');
        }
        $applications = $pool->where('extraction_status', 'completed')->orderBy('id')->get();
        $livePositions = $program->positions()->where('enabled', true)->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->get();
        if ($applications->isEmpty()) {
            throw new AllocationProblem('no_completed_applications');
        }
        if ($livePositions->isEmpty()) {
            throw new AllocationProblem('no_positions');
        }

        $index = null;
        $positions = [];
        foreach ($livePositions as $position) {
            $payload = $position->allocationPayload();
            if ($position->embedding_status !== 'completed' || ! MatchingServiceClient::validVectors($payload['vectors'], requireNonZero: true)) {
                throw new AllocationProblem('positions_not_ready');
            }
            $index = self::checkIndex($index, $position->embedding_model_version, $payload['vectors']);
            $positions[$position->id] = $payload;
        }

        $candidates = [];
        foreach ($applications as $application) {
            $candidate = CandidateMetadata::allocationPayload($application, $applicationId !== null);
            $vectors = $candidate['vectors'];
            $parsed = $candidate['parsed_cv'];
            if (! MatchingServiceClient::validVectors($vectors) || ! is_array($parsed) || array_is_list($parsed)) {
                throw new AllocationProblem('application_not_ready');
            }
            self::checkIndex($index, $application->embedding_model_version, $vectors);
            $candidates[$application->id] = $candidate;
        }

        return [
            'candidates' => $candidates, 'positions' => $positions, 'model' => $index['version'],
            'applications' => $applications, 'livePositions' => $livePositions,
        ];
    }

    private static function checkIndex(?array $expected, ?string $version, array $vectors): array
    {
        $index = ['version' => $version, 'dimensions' => count($vectors['skills'])];
        if (blank($version) || ($expected !== null && $expected !== $index)) {
            throw new AllocationProblem('embedding_version_mismatch');
        }

        return $index;
    }
}
