<?php

namespace App\Http\Resources\Evaluation;

use App\Http\Resources\User\TraineeResource;
use App\Http\Resources\User\TrainerResource;
use Illuminate\Http\Request;

class EvaluationResource extends TraineeEvaluationResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'trainee' => TraineeResource::make($this->whenLoaded('trainee')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'potential_for_hiring' => $this->potential_for_hiring,
        ];
    }
}
