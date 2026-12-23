<?php

namespace App\Services\Matching;

use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RecommendationSnapshot
{
    public readonly AssessmentBatch $batch;
    public readonly string $fingerprint;
    private readonly Collection $cases;
    private readonly bool $refreshVectors;

    public function __construct(TrainingProgram $program, int $applicationId, bool $lock = false)
    {
        $this->batch = new AssessmentBatch($program, $lock, $applicationId);
        $inputs = $this->batch->inputs;
        $application = $inputs['applications']->sole();
        $this->refreshVectors = $application->cv_vector_fingerprint !== CandidateMetadata::vectorFingerprint($application);

        [$this->fingerprint, $this->cases] = self::fingerprints($program, $inputs, $this->batch->pins)[$applicationId];
    }

    // Use the same Phase 2 fingerprint for individual jobs and whole-program reads.
    public static function fingerprints(TrainingProgram $program, array $inputs, array $pins): array
    {
        $latest = $pins['registry_version'] === null ? null : DB::table('matching_assessments')
            ->where('program_id', $program->id)->where('status', 'completed')->max('id');
        $cases = ! $latest ? collect() : DB::table('matching_cases as c')
            ->join('matching_pairs as p', 'p.id', '=', 'c.pair_id')
            ->leftJoin('matching_decisions as d', fn ($j) => $j->on('d.case_id', 'c.id')->on('d.version', 'c.version'))
            ->where('p.assessment_id', $latest)->whereIn('p.application_id', array_keys($inputs['candidates']))
            ->whereIn('p.position_id', array_keys($inputs['positions']))->orderBy('c.id')
            ->get(['c.id', 'c.fingerprint', 'c.status', 'c.version', 'd.action', 'p.position_id', 'p.application_id'])
            ->groupBy('application_id');

        // Formal assessment fingerprints still include capacity. Advisory scores never do.
        $requirements = [];
        foreach ($inputs['livePositions'] as $position) {
            $requirements[] = [$position->embedding_revision,
                Arr::except($inputs['positions'][$position->id], ['min_seats', 'max_seats'])];
        }
        $result = [];
        foreach ($inputs['applications'] as $application) {
            $id = $application->id;
            $rules = $cases->get($id, collect())->keyBy('fingerprint');
            foreach ($rules as $case) {
                unset($case->application_id);
            }
            $refresh = $application->cv_vector_fingerprint !== CandidateMetadata::vectorFingerprint($application);
            $result[$id] = [AssessmentBatch::digest([
                $program->id, $application->matching_revision, $application->cv, $application->cv_hash,
                [$id => CandidateMetadata::allocationPayload($application, true)], $inputs['model'], $refresh, $requirements, $pins,
                AllocationRun::WEIGHTS_VERSION, AllocationRun::SCORING_CONFIGURATION, $rules,
            ]), $rules];
        }

        return $result;
    }

    public function payload(): array
    {
        return [
            ...$this->batch->payload(),
            'weights' => AllocationRun::SCORING_CONFIGURATION['weights'],
            'refresh_vectors' => $this->refreshVectors,
        ];
    }

    public function results(array $response): array
    {
        if (($response['model_version'] ?? null) !== $this->batch->inputs['model']) {
            throw new AllocationProblem('embedding_version_mismatch');
        }
        $pairs = $this->batch->validate($response);
        $results = [];
        foreach ($response['pairs'] as $entry) {
            $pair = $pairs[$entry['candidate_id'].':'.$entry['position_id']];
            $breakdown = [];
            foreach (AllocationRun::SCORING_CONFIGURATION['weights'] as $key => $_) {
                $breakdown[$key] = self::score($entry['score_breakdown'][$key] ?? null);
            }
            $rules = json_decode($pair['rules'], true, flags: JSON_THROW_ON_ERROR);
            $state = $pair['state'];
            $statuses = [];
            foreach ($rules as &$rule) {
                if ($state !== 'needs_review' || $rule['state'] !== 'needs_review') {
                    continue;
                }
                $key = AssessmentBatch::digest([$pair['fingerprint'], $rule['rule'], $rule['keyword_index']]);
                $case = $this->cases->get($key);
                if ($case && $case->position_id === $pair['position_id'] && $case->action === match ($case->status) {
                    'approved' => 'approve', 'declined' => 'decline', 'open' => $case->version ? 'reopen' : null,
                }) {
                    $rule['case_id'] = $case->id;
                    $rule['version'] = $case->version;
                    $rule['resolution'] = $case->status;
                }
                $statuses[] = $rule['resolution'] ?? 'open';
            }
            unset($rule);
            if ($statuses) {
                $state = match (MatchingReviews::outcome($statuses)) {
                    'approved' => 'eligible', 'declined' => 'ineligible', default => 'needs_review',
                };
            }
            $results[$pair['position_id']] = [
                'eligibility' => $state,
                'explanation' => $this->explanation($pair['position_id'], $breakdown, $entry['missing_required_indices'] ?? null),
                'evidence' => json_encode($rules, JSON_THROW_ON_ERROR),
                'score' => self::score($entry['score'] ?? null),
                'score_breakdown' => json_encode($breakdown, JSON_THROW_ON_ERROR),
            ];
        }

        return $results;
    }

    // Use only position labels and validated component scores, never arbitrary service text.
    private function explanation(int $id, array $breakdown, mixed $indices): string
    {
        $position = $this->batch->inputs['positions'][$id];
        $missing = [];
        if ($indices !== null) {
            if (! is_array($indices) || ! array_is_list($indices)) {
                throw new AllocationProblem('invalid_response');
            }
            foreach ($indices as $index) {
                if (! is_int($index) || ! isset($position['required_skills'][$index]) || isset($missing[$index])) {
                    throw new AllocationProblem('invalid_response');
                }
                $missing[$index] = $position['required_skills'][$index];
            }
        }
        $similarities = Arr::only($breakdown, ['skills_semantic', 'academic_semantic', 'practical_semantic']);
        arsort($similarities, SORT_NUMERIC);

        return json_encode([
            'missing_required' => $indices === null ? null : array_values($missing),
            'strongest_similarity' => max($similarities) > 0 ? array_key_first($similarities) : null,
            'required_skills' => $position['required_skills'],
            'preferred_skills' => $position['preferred_skills'],
        ], JSON_THROW_ON_ERROR);
    }

    private static function score(mixed $value): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0 || $value > 1) {
            throw new AllocationProblem('invalid_response');
        }

        return $value;
    }
}
