<?php

namespace App\Services\Matching;

use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use Illuminate\Support\Facades\DB;

final class ProgramRecommendations
{
    // One query for the matrix. Never combine generations, policies or partial results.
    public static function current(TrainingProgram $program, array $inputs, array $pins): array
    {
        $rows = DB::table('matching_recommendations')->where('program_id', $program->id)
            ->whereIn('application_id', array_keys($inputs['candidates']))
            ->orderBy('application_id')->orderBy('position_id')->get()->groupBy('application_id');
        $current = [];
        foreach (RecommendationSnapshot::fingerprints($program, $inputs, $pins) as $id => [$fingerprint]) {
            $group = $rows->get($id);
            if ($group && $group->count() === count($inputs['positions']) && $group->every(fn ($row) =>
                isset($inputs['positions'][$row->position_id]) && $row->status === 'completed'
                && $row->generation === $group->first()->generation && $row->input_fingerprint === $fingerprint
                && $row->model_version === $inputs['model'] && $row->weights_version === AllocationRun::WEIGHTS_VERSION
                && $row->policy_version === $pins['policy_version'] && $row->registry_version === $pins['registry_version']
                && $row->score !== null && $row->score_breakdown !== null && $row->eligibility !== null)) {
                $current[$id] = $group->keyBy('position_id');
            }
        }

        return $current;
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
        return DB::table('matching_recommendations')->where('program_id', $program->id)->exists();
    }

    public static function scores(TrainingProgram $program, array $inputs, ?GenerationReview $review): array
    {
        // Preserve the original live solver only for programs that have never been indexed.
        if (! self::indexed($program)) {
            return [];
        }
        [$inputs, $pins] = self::inputs($program, $review?->batch, $inputs);
        $current = self::current($program, $inputs, $pins);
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
