<?php

namespace App\Services\Matching;

use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProgramRecommendations
{
    // One query for the matrix. Never combine generations, policies or partial results.
    public static function current(TrainingProgram $program, array $inputs, array $pins): array
    {
        $rows = DB::table('matching_recommendations')->where('program_id', $program->id)
            ->whereIn('application_id', array_keys($inputs['candidates']))
            ->orderBy('application_id')->orderBy('position_id')->get()->groupBy('application_id');
        $current = $issues = [];
        foreach (RecommendationSnapshot::fingerprints($program, $inputs, $pins) as $id => [$fingerprint]) {
            $group = $rows->get($id, collect());
            $issue = self::issue($group, $inputs, $pins, $fingerprint);
            if ($issue) {
                $issues[$issue] = ($issues[$issue] ?? 0) + 1;
            } else {
                $current[$id] = $group->keyBy('position_id');
            }
        }

        return [$current, $issues];
    }

    private static function issue(Collection $group, array $inputs, array $pins, string $fingerprint): ?string
    {
        if ($group->count() !== count($inputs['positions'])) {
            return 'incomplete';
        }
        foreach ($group as $row) {
            if (! isset($inputs['positions'][$row->position_id]) || $row->generation !== $group->first()->generation
                || ! self::matches($row, $fingerprint, $inputs['model'], $pins)) {
                return 'stale';
            }
        }
        foreach (['failed', 'stale', 'pending'] as $status) {
            if ($group->contains('status', $status)) {
                return $status;
            }
        }

        return $group->every(self::valid(...)) ? null : 'incomplete';
    }

    public static function matches(object $row, string $fingerprint, string $model, array $pins): bool
    {
        return $row->input_fingerprint === $fingerprint && $row->model_version === $model
            && $row->weights_version === AllocationRun::WEIGHTS_VERSION
            && $row->policy_version === $pins['policy_version'] && $row->registry_version === $pins['registry_version'];
    }

    public static function valid(object $row): bool
    {
        if ($row->status !== 'completed' || ! $row->computed_at || ! is_numeric($row->score)
            || ! self::unitScore((float) $row->score)
            || ! in_array($row->eligibility, ['eligible', 'needs_review', 'ineligible'], true)
            || ! is_array(json_decode($row->evidence ?? '')) || ! is_object(json_decode($row->explanation ?? ''))) {
            return false;
        }
        $parts = json_decode($row->score_breakdown ?? '', true);
        $weights = AllocationRun::SCORING_CONFIGURATION['weights'];
        if (! is_array($parts) || count($parts) !== count($weights)) {
            return false;
        }
        foreach ($weights as $key => $_) {
            if (! self::unitScore($parts[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function unitScore(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && $value >= 0 && $value <= 1;
    }

    public static function inputs(TrainingProgram $program, ?AssessmentBatch $batch = null, ?array $inputs = null): array
    {
        if (! $batch && MatchingAssessments::enabled($program->id)) {
            $batch = new AssessmentBatch($program, allowPending: true);
        }

        return $batch ? [$batch->inputs, $batch->pins]
            : [$inputs ?? MatchingInputs::capture($program, allowPending: true), ['policy_version' => 'shadow-v1', 'registry_version' => null]];
    }

    public static function indexed(TrainingProgram $program): bool
    {
        // Reconciliation can temporarily remove every row when positions change.
        return DB::table('matching_recommendations')->where('program_id', $program->id)->exists()
            || AllocationRun::forProgram($program->id)->where(fn ($query) => $query
                ->where('scoring_configuration->persisted_scores', true)
                ->orWhereNotNull('scoring_configuration->recommendation_fingerprint'))->exists();
    }

    public static function scores(TrainingProgram $program, ?GenerationReview $review, ?array $inputs = null): array
    {
        // Preserve the original live solver only for programs that have never been indexed.
        if (! self::indexed($program)) {
            return [];
        }
        $inputs ??= $review->batch->inputs ?? MatchingInputs::capture($program);
        [$inputs, $pins] = self::inputs($program, $review?->batch, $inputs);
        [$current] = self::current($program, $inputs, $pins);
        if (count($current) !== count($inputs['candidates'])) {
            throw new AllocationProblem('recommendations_pending');
        }
        $scores = [];
        foreach ($current as $id => $items) {
            foreach ($items as $position => $item) {
                if ($review && $item->eligibility !== $review->evidence[$id][$position]['state']) {
                    throw new AllocationProblem('review_stale');
                }
                $scores["$id:$position"] = [
                    'candidate_id' => (string) $id, 'position_id' => (string) $position,
                    'eligibility' => $item->eligibility, 'score' => (float) $item->score,
                    'score_breakdown' => json_decode($item->score_breakdown, true, flags: JSON_THROW_ON_ERROR),
                ];
            }
        }

        return $scores;
    }
}
