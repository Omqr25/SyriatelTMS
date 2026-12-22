<?php

namespace App\Http\Resources\Organization;

use App\Http\Resources\Evaluation\EvaluationResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AllTraineeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'=>$this->id,
            'status' => $this->status->value,
            'name'=>$this->user->name,
            'email'=>$this->user->email,
            'department'=>$this->department->name,
            'supervisor'=>$this->trainer->user->name,
            'evaluation_eligibility' => $this->whenHas('evaluation_eligibility'),
            'historical' => $this->whenHas('evaluation_historical'),
            'training_program_id' => $this->whenHas('evaluation_historical', fn () => $this->application?->training_program_id),
            'evaluation' => EvaluationResource::make($this->whenLoaded('evaluation')),
        ];
    }
}
