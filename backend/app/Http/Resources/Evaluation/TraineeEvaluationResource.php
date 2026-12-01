<?php

namespace App\Http\Resources\Evaluation;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TraineeEvaluationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $profile = $this->evaluation_profile ?? [];
        $trainee = $this->relationLoaded('trainee') ? $this->trainee : null;
        $trainer = $this->relationLoaded('trainer') ? $this->trainer : null;

        return [
            'id' => $this->id,
            'score' => $this->score,
            'overall_rating' => $this->overall_rating,
            'description' => $this->description,
            'evaluation_date' => $this->created_at->format('d-m-Y H:i'),
            'reevaluation_date' => $this->whenLoaded('latestAcceptedReevaluation',
                fn () => $this->latestAcceptedReevaluation?->updated_at?->format('d-m-Y H:i'), null),
            'profile' => [
                'trainee_name' => $profile['trainee_name'] ?? $trainee?->user?->name,
                'supervisor_name' => $profile['supervisor_name'] ?? $trainer?->user?->name,
                'department' => $this->evaluation_profile !== null ? ($profile['department'] ?? null) : $trainer?->department?->name,
            ],
            'indicators' => CriteriaResource::collection($this->whenLoaded('criteria')),
        ];
    }
}
