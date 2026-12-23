<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\EnrollmentPlacements;
use Illuminate\Support\Facades\DB;

class AllocationSnapshot
{
    // One batch fits the matching service's default five concurrent explanation calls.
    private const EXPLANATION_BATCH_SIZE = 5;

    public function __construct(private MatchingServiceClient $client) {}

    public function build(AllocationRun $run): array
    {
        $snapshot = $this->captureInputs($run);
        ['candidates' => $candidates, 'positions' => $positions, 'names' => $names, 'locks' => $locks,
            'model' => $modelVersion, 'review' => $review, 'scores' => $scores, 'reserved' => $reserved] = $snapshot;
        $locked = array_column($locks, 'position_id', 'candidate_id');

        try {
            $solved = $this->client->solve([
                'candidates' => array_values($candidates),
                'positions' => array_values($positions),
                ...($review ? [
                    ...$review->batch->contract, 'reviewed_pairs' => array_values($review->pairs),
                    'snapshot_version' => $review->snapshot['snapshot_version'],
                ] : []),
                'locked_overrides' => $locks,
                ...($scores ? ['recommendations' => array_values($scores)] : []),
                ...($reserved ? ['reservations' => $reserved] : []),
                ...array_intersect_key($run->scoring_configuration, AllocationRun::SCORING_CONFIGURATION),
            ]);
        } catch (MatchingServiceException $error) {
            if ($review && in_array($error->httpStatus, [404, 422, 503], true)) {
                throw new AllocationProblem('assessment_unavailable');
            }
            if ($error->httpStatus === 422 && $locked !== []) {
                throw new AllocationProblem('invalid_locks');
            }

            throw $error;
        }

        $this->requireResponse(is_string($solved['model_version'] ?? null));
        if ($solved['model_version'] !== $modelVersion) {
            throw new AllocationProblem('embedding_version_mismatch');
        }
        $status = $solved['solver_status'] ?? null;
        $this->requireResponse(in_array($status, ['OPTIMAL', 'FEASIBLE', 'INFEASIBLE', 'UNKNOWN'], true));
        if (! in_array($status, ['OPTIMAL', 'FEASIBLE'], true)) {
            throw new AllocationProblem('solver_failed');
        }

        $rows = $this->resultRows($solved, $names, $positions, $locked);
        if ($review) {
            $this->requireResponse(($solved['snapshot_version'] ?? null) === $review->snapshot['snapshot_version']);
            $this->checkReviewedRows($rows, $review);
        }
        $unfilled = $this->unfilledPositions($solved, $snapshot['available'], $rows);
        $rows = $review ? $this->applyExplanations($rows, array_keys($rows), $solved)
            : $this->addExplanations($rows, $candidates, $positions);
        if ($scores) {
            $this->compareRecommendations($rows, $scores, $snapshot['available']);
        }
        $assigned = count($solved['assignments']);

        return [
            'rows' => $rows,
            'run' => [
                'scoring_configuration' => [...$run->scoring_configuration,
                    'input_fingerprint' => $snapshot['fingerprint'], 'persisted_scores' => (bool) $scores],
                'model_version' => $modelVersion,
                'solver_status' => $status,
                'unfilled_positions' => $unfilled,
                'position_titles' => array_column($positions, 'title', 'position_id'),
                'counts' => [
                    'applications' => count($rows),
                    'assigned' => $assigned,
                    'unassigned' => count($rows) - $assigned,
                    'needs_review' => count(array_filter(array_column($rows, 'uncertainty_flag'))),
                ],
            ],
        ];
    }

    public function stale(AllocationRun $run, array $configuration): bool
    {
        try {
            return ! isset($configuration['input_fingerprint'])
                || $configuration['input_fingerprint'] !== $this->captureInputs($run)['fingerprint'];
        } catch (AllocationProblem) {
            return true;
        }
    }

    private function captureInputs(AllocationRun $run): array
    {
        return DB::transaction(function () use ($run) {
            $write = $run->status !== 'completed';
            $program = TrainingProgram::when($write, fn ($q) => $q->lockForUpdate())->findOrFail($run->program_id);
            if ($denial = app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Recruit)) {
                throw new AllocationProblem(strtolower($denial));
            }
            $review = GenerationReview::forRun($program, $run, $write);
            $inputs = $review->batch->inputs ?? MatchingInputs::capture($program, $write);
            $candidates = $inputs['candidates'];
            $positions = $available = $inputs['positions'];
            $model = $inputs['model'];
            $names = $inputs['applications']->pluck('full_name', 'id')->all();
            $scores = ProgramRecommendations::scores($program, $review, $inputs);
            $expected = $run->scoring_configuration['recommendation_fingerprint'] ?? null;
            if ($expected && $expected !== AssessmentBatch::digest($scores)) {
                throw new AllocationProblem('run_stale');
            }
            $reserved = EnrollmentPlacements::reserved($program->id);
            ksort($reserved);
            foreach ($reserved as $id => $count) {
                if (! isset($available[$id]) || $count > $available[$id]['max_seats']) {
                    throw new AllocationProblem('invalid_locks');
                }
                $available[$id]['min_seats'] = max(0, $available[$id]['min_seats'] - $count);
                $available[$id]['max_seats'] -= $count;
            }
            $locks = $review->locks ?? AllocationLock::where('program_id', $program->id)->orderBy('application_id')
                ->get()->map(fn ($lock) => [
                    'candidate_id' => (string) $lock->application_id, 'position_id' => (string) $lock->position_id,
                    ...($scores ? ['confirmed_exception' => filled($lock->override_reason)] : []),
                ])->all();
            $counts = [];
            foreach ($locks as $lock) {
                $id = $lock['candidate_id'];
                $p = $lock['position_id'];
                $counts[$p] = ($counts[$p] ?? 0) + 1;
                if (! isset($candidates[$id], $available[$p]) || $counts[$p] > $available[$p]['max_seats']
                    || ($scores && $scores["$id:$p"]['eligibility'] === 'needs_review')) {
                    throw new AllocationProblem('invalid_locks');
                }
            }

            $snapshot = compact('candidates', 'positions', 'names', 'locks', 'model', 'scores', 'reserved');
            $fingerprint = AssessmentBatch::digest([$snapshot, $review?->snapshot]);

            return [...$snapshot, ...compact('review', 'available', 'fingerprint')];
        });
    }

    private function compareRecommendations(array &$rows, array $scores, array $available): void
    {
        $best = [];
        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        $counts = array_count_values(array_filter(array_column($rows, 'position_id')));
        foreach ($scores as $pair) {
            $id = $pair['candidate_id'];
            if ($pair['eligibility'] === 'eligible' && $pair['score'] >= $threshold
                && $pair['score'] > ($best[$id]['score'] ?? -1)) {
                $best[$id] = $pair;
            }
        }
        foreach ($rows as $id => &$row) {
            foreach ([$row, ...$row['alternatives']] as $choice) {
                $p = $choice['position_id'];
                if ($p === null) {
                    continue;
                }
                $item = $scores["$id:$p"];
                $this->requireResponse(abs($choice['score'] - $item['score']) < 1e-9
                    && $choice['score_breakdown'] == $item['score_breakdown']
                    && (($choice['is_locked'] ?? false)
                        || ($item['eligibility'] === 'eligible' && $item['score'] >= $threshold)));
            }
            if (isset($best[$id]) && (int) $best[$id]['position_id'] !== $row['position_id']) {
                $top = (int) $best[$id]['position_id'];
                $row['explanation']['individual_best'] = [
                    'position_id' => $top, 'title' => $available[$top]['title'], 'score' => $best[$id]['score'],
                    'reason' => match (true) {
                        $row['is_locked'] => 'locked',
                        ($counts[$top] ?? 0) >= $available[$top]['max_seats'] => 'capacity',
                        default => 'global',
                    },
                ];
            }
        }
    }

    private function checkReviewedRows(array &$rows, GenerationReview $review): void
    {
        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        $locks = array_column($review->locks, 'checked_score', 'candidate_id');
        foreach ($rows as $id => &$row) {
            $failed = $review->failures[$id] ?? [];
            $row['eligibility'] = $review->evidence[$id];
            if ($row['is_locked']) {
                $this->requireResponse(abs($row['score'] - $locks[$id]) < 1e-9);
            } elseif ($row['position_id'] !== null) {
                $this->requireResponse(! isset($failed[$row['position_id']]) && $row['score'] >= $threshold);
            } else {
                $this->requireResponse((array) $row['disqualification_summary'] == $failed
                    && ($row['unassigned_reason'] === 'all_ineligible') === (count($row['eligibility']) === count($failed)));
            }
            foreach ($row['alternatives'] as $alternative) {
                $this->requireResponse(! isset($failed[$alternative['position_id']]) && $alternative['score'] >= $threshold);
            }
        }
    }

    private function resultRows(array $solved, array $names, array $positions, array $locked): array
    {
        $rows = [];
        foreach (['assignments', 'unassigned_candidates'] as $group) {
            $list = $solved[$group] ?? null;
            $this->requireResponse(is_array($list) && array_is_list($list));
            foreach ($list as $entry) {
                $id = $entry['candidate_id'] ?? null;
                $this->requireResponse(is_string($id) && isset($names[$id]) && ! isset($rows[$id]));
                $assigned = $group === 'assignments';
                $positionId = $assigned ? ($entry['position_id'] ?? null) : null;
                $lock = $locked[$id] ?? null;
                $reason = $assigned ? null : ($entry['reason'] ?? null);
                $reviewReasons = $assigned ? ($entry['review_reasons'] ?? null) : [];
                $isLocked = $entry['is_locked'] ?? false;
                $needsReview = $entry['needs_review'] ?? false;
                $scoreBreakdown = $assigned ? $this->scoreBreakdown($entry['score_breakdown'] ?? null) : null;

                if ($assigned) {
                    $this->requireResponse(is_string($positionId) && isset($positions[$positionId])
                        && $this->isScore($entry['score'] ?? null) && $isLocked === ($lock !== null)
                        && ($lock === null || $positionId === $lock) && is_bool($needsReview)
                        && $this->isStringList($reviewReasons));
                } else {
                    $this->requireResponse($lock === null && in_array($reason, ['all_ineligible', 'below_threshold', 'capacity_full'], true));
                }

                $disqualifications = $assigned ? [] : ($entry['disqualification_summary'] ?? null);
                $this->requireResponse(is_array($disqualifications));
                foreach ($disqualifications as $excludedId => $reasons) {
                    $this->requireResponse(isset($positions[$excludedId]) && $this->isStringList($reasons));
                }

                $rows[$id] = [
                    'application_id' => (int) $id,
                    'application_name' => $names[$id],
                    'position_id' => $assigned ? (int) $positionId : null,
                    'position_title' => $assigned ? $positions[$positionId]['title'] : null,
                    'score' => $assigned ? $entry['score'] : null,
                    'score_breakdown' => $scoreBreakdown,
                    'alternatives' => $this->alternatives($entry['alternatives'] ?? null, $positionId, $positions),
                    'uncertainty_flag' => $needsReview,
                    'is_locked' => $isLocked,
                    'unassigned_reason' => $reason,
                    'review_reasons' => $reviewReasons,
                    'disqualification_summary' => (object) $disqualifications,
                ];
            }
        }
        $this->requireResponse(count($rows) === count($names));

        return $rows;
    }

    private function alternatives(mixed $alternatives, ?string $assignedPosition, array $positions): array
    {
        $this->requireResponse(is_array($alternatives) && array_is_list($alternatives) && count($alternatives) <= 2);
        $result = [];
        foreach ($alternatives as $entry) {
            $id = $entry['position_id'] ?? null;
            $this->requireResponse(is_string($id) && isset($positions[$id]) && ! isset($result[$id])
                && $id !== $assignedPosition && $this->isScore($entry['score'] ?? null));
            $result[$id] = [
                'position_id' => (int) $id,
                'position_title' => $positions[$id]['title'],
                'score' => $entry['score'],
                'score_breakdown' => $this->scoreBreakdown($entry['score_breakdown'] ?? null),
            ];
        }

        return array_values($result);
    }

    private function unfilledPositions(array $solved, array $positions, array $rows): array
    {
        $unfilled = $solved['unfilled_positions'] ?? null;
        $this->requireResponse(is_array($unfilled) && array_is_list($unfilled));
        $assignedCounts = array_count_values(array_filter(array_column($rows, 'position_id')));
        $expectedDeficits = [];
        foreach ($positions as $id => $position) {
            $assignedCount = $assignedCounts[$id] ?? 0;
            $this->requireResponse($assignedCount <= $position['max_seats']);
            if ($assignedCount < $position['min_seats']) {
                $expectedDeficits[$id] = [
                    'position_id' => (string) $id,
                    'min_seats' => $position['min_seats'],
                    'max_seats' => $position['max_seats'],
                    'assigned_count' => $assignedCount,
                    'deficit' => $position['min_seats'] - $assignedCount,
                ];
            }
        }

        $result = [];
        foreach ($unfilled as $entry) {
            $id = $entry['position_id'] ?? null;
            $this->requireResponse(is_string($id) && isset($expectedDeficits[$id])
                && array_intersect_key($entry, $expectedDeficits[$id]) == $expectedDeficits[$id]);
            $result[] = [...$expectedDeficits[$id], 'position_id' => (int) $id, 'position_title' => $positions[$id]['title']];
            unset($expectedDeficits[$id]);
        }
        $this->requireResponse($expectedDeficits === []);

        return $result;
    }

    private function addExplanations(array $rows, array $candidates, array $positions): array
    {
        foreach (array_chunk(array_keys($rows), self::EXPLANATION_BATCH_SIZE) as $ids) {
            $items = [];
            foreach ($ids as $id) {
                $row = $rows[$id];
                $items[] = [
                    'candidate' => $candidates[$id],
                    'assigned_position' => $positions[$row['position_id']] ?? null,
                    'score' => $row['score'],
                    'score_breakdown' => $row['score_breakdown'],
                    'alternatives' => array_map(fn ($item) => $positions[$item['position_id']], $row['alternatives']),
                    'needs_review' => $row['uncertainty_flag'],
                    'review_reasons' => $row['review_reasons'],
                    'is_locked' => $row['is_locked'],
                    'unassigned_reason' => $row['unassigned_reason'],
                ];
            }

            $response = $this->client->explain(['items' => $items]);
            $rows = $this->applyExplanations($rows, $ids, $response);
        }

        return $rows;
    }

    private function applyExplanations(array $rows, array $ids, array $response): array
    {
        $explanations = $response['explanations'] ?? null;
        $this->requireResponse(is_array($explanations) && array_is_list($explanations) && count($explanations) === count($ids));
        $remaining = array_fill_keys($ids, true);
        foreach ($explanations as $explanation) {
            $id = $explanation['candidate_id'] ?? null;
            $this->requireResponse(is_string($id) && isset($remaining[$id]));
            $positionId = $rows[$id]['position_id'];
            $uncertainty = $explanation['uncertainty'] ?? null;
            $this->requireResponse(array_key_exists('position_id', $explanation)
                && $explanation['position_id'] === ($positionId === null ? null : (string) $positionId)
                && ($uncertainty === null || is_string($uncertainty))
                && $this->isStringList($explanation['supporting_evidence'] ?? null)
                && $this->isStringList($explanation['missing_requirements'] ?? null));

            $rows[$id]['explanation'] = [
                'supporting_evidence' => $explanation['supporting_evidence'],
                'missing_requirements' => $explanation['missing_requirements'],
                'uncertainty' => $uncertainty,
            ];
            $rows[$id]['uncertainty_flag'] = $rows[$id]['uncertainty_flag'] || filled($uncertainty);
            unset($remaining[$id]);
        }

        return $rows;
    }

    private function scoreBreakdown(mixed $breakdown): array
    {
        $this->requireResponse(is_array($breakdown));
        $result = [];
        foreach (array_keys(AllocationRun::SCORING_CONFIGURATION['weights']) as $key) {
            $this->requireResponse($this->isScore($breakdown[$key] ?? null));
            $result[$key] = $breakdown[$key];
        }

        return $result;
    }

    private function isScore(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0 && $value <= 1;
    }

    private function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count(array_filter($value, 'is_string')) === count($value);
    }

    private function requireResponse(bool $valid): void
    {
        if (! $valid) {
            throw new AllocationProblem('invalid_response');
        }
    }
}
