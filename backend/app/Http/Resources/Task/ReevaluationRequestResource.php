<?php

namespace App\Http\Resources\Task;

use App\Http\Resources\Evaluation\EvaluationResource;
use App\Http\Resources\User\TraineeResource;
use App\Services\Evaluation\EvaluationLifecycle;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReevaluationRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $permission = Gate::forUser($request->user())->inspect('decideReevaluation', $this->resource);
        $application = $this->trainee?->application;

        return [
          'id'=>$this->id,
          'reason'=>$this->reason,
            'status' => EvaluationLifecycle::status($this->resource),
            'actionable' => $permission->allowed(),
            'unavailable_reason' => $permission->denied() ? $permission->message() : null,
            'training_program_id' => $application?->training_program_id,
            'historical' => EvaluationLifecycle::historical($application?->trainingProgram),
            'decision_actor_id' => $this->decision_actor_id,
            'created_at' => $this->created_at,
            'decision_note'=>$this->decision_note,
            'trainee'=>TraineeResource::make($this->trainee),
            'evaluation'=>EvaluationResource::make($this->evaluation),
        ];
    }
}
