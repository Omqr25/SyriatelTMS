<?php

namespace App\Http\Resources\Evaluation;

use App\Http\Resources\User\TraineeResource;
use App\Http\Resources\User\TrainerResource;
use Illuminate\Http\Request;
use App\Services\Evaluation\EvaluationLifecycle;

class EvaluationResource extends TraineeEvaluationResource
{
    public function toArray(Request $request): array
    {
        $application = $this->relationLoaded('trainee') ? $this->trainee?->application : null;

        return parent::toArray($request) + [
            'created_at' => $this->created_at,
            'trainee' => TraineeResource::make($this->whenLoaded('trainee')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'training_program_id' => $this->when($application !== null, $application?->training_program_id),
            'historical' => $this->when($application !== null, fn () => EvaluationLifecycle::historical($application->trainingProgram)),
            'potential_for_hiring' => $this->potential_for_hiring,
        ];
    }
}
