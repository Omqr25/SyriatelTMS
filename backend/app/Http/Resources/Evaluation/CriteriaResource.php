<?php

namespace App\Http\Resources\Evaluation;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CriteriaResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $snapshot = $this->criterion_snapshot;
        $rating = $snapshot === null ? null : (int) $this->score;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'name_ar' => $snapshot['name_ar'] ?? null,
            'score' => $rating === null ? (float) $this->score : $rating * 20,
            'rating' => $rating,
            'notice' => $this->notice,
        ];
    }
}
