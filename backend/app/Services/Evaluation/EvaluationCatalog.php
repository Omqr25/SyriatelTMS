<?php

namespace App\Services\Evaluation;

use App\Exceptions\ErrorException;
use App\Models\EvaluationCriterion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EvaluationCatalog
{
    public const MAX_CRITERIA = 200;

    public function form(): array
    {
        $criteria = $this->active();

        return ['catalog_token' => $this->token($criteria), 'criteria' => $criteria];
    }

    /** Called inside the evaluation write transaction, after authorization. */
    public function result(array $data): array
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Evaluation results must be calculated in the write transaction.');
        }

        $criteria = $this->active(lock: true);
        if (! hash_equals($this->token($criteria), $data['catalog_token'])) {
            throw new ErrorException(__('evaluation.catalog_changed'), 409);
        }

        $answers = collect($data['answers'])->keyBy('criterion_id');
        if ($answers->count() !== count($data['answers'])
            || $answers->keys()->sort()->values()->all() !== collect($criteria)->pluck('id')->sort()->values()->all()) {
            throw ValidationException::withMessages(['answers' => __('evaluation.complete_criteria')]);
        }

        $numerator = 0;
        $denominator = 0;
        $snapshots = [];

        foreach ($criteria as $criterion) {
            $answer = $answers[$criterion['id']];
            $rating = (int) $answer['rating'];
            $note = Str::trim($answer['note'] ?? '');
            if ($rating <= 2 && $note === '') {
                throw ValidationException::withMessages(['answers' => __('evaluation.low_rating_note')]);
            }

            // The decimal cast is fixed at four places. Use integer arithmetic for both rounded results.
            $weight = (int) str_replace('.', '', $criterion['weight']);
            $numerator += $rating * $weight;
            $denominator += $weight;
            $snapshots[] = [
                'catalog_criterion_id' => $criterion['id'],
                'name' => $criterion['name_en'],
                'score' => $rating,
                'notice' => $note === '' ? null : $note,
                'criterion_snapshot' => $criterion,
            ];
        }

        $notes = Str::trim($data['general_notes'] ?? '');

        return [
            'result' => [
                'overall_rating' => intdiv($numerator * 100 + intdiv($denominator, 2), $denominator) / 100,
                'score' => intdiv($numerator * 2000 + intdiv($denominator, 2), $denominator) / 100,
                'description' => $notes === '' ? null : $notes,
                'potential_for_hiring' => $data['potential_for_hiring'],
            ],
            'criteria' => $snapshots,
        ];
    }

    private function active(bool $lock = false): array
    {
        $query = EvaluationCriterion::query();
        $driver = DB::connection()->getDriverName();
        $usesInnoDb = in_array($driver, ['mysql', 'mariadb'], true);

        if ($lock && ! $usesInnoDb && $driver !== 'sqlite') {
            throw new ErrorException(__('evaluation.catalog_unavailable'), 503);
        }

        if ($lock && $usesInnoDb) {
            // Older MariaDB releases expose the session setting as tx_isolation.
            $isolation = DB::selectOne("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")?->Value;
            if ($isolation !== 'REPEATABLE-READ') {
                throw new ErrorException(__('evaluation.catalog_unavailable'), 503);
            }

            // An InnoDB locking scan of the full primary-key range includes inactive rows and insertion gaps.
            $query->forceIndex('PRIMARY')->where('id', '>=', 0)->orderBy('id')->lockForUpdate();
        } else {
            $query->where('is_active', true);
        }

        $criteria = $query->get(['id', 'code', 'name_en', 'name_ar', 'description_en', 'description_ar', 'weight', 'display_order', 'is_active'])
            ->where('is_active', true)->sortBy(['display_order', 'id'])->values();

        if ($criteria->isEmpty() || $criteria->count() > self::MAX_CRITERIA
            || $criteria->contains(fn (EvaluationCriterion $criterion) => (float) $criterion->weight <= 0)) {
            throw new ErrorException(__('evaluation.catalog_unavailable'), 503);
        }

        return $criteria->map(fn (EvaluationCriterion $criterion) => [
            'id' => $criterion->id,
            'code' => $criterion->code,
            'name_en' => $criterion->name_en,
            'name_ar' => $criterion->name_ar,
            'description_en' => $criterion->description_en,
            'description_ar' => $criterion->description_ar,
            'weight' => $criterion->weight,
            'display_order' => $criterion->display_order,
        ])->all();
    }

    private function token(array $criteria): string
    {
        return hash('sha256', json_encode($criteria, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
