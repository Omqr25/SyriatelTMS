<?php

namespace App\Http\Resources\Training;

use App\Http\Resources\User\TrainerResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InterviewResource extends JsonResource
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
            'application' => ApplicationSummaryResource::make($this->application),
            'time'=>$this->time->format('y-m-d H:i'),
            'start_time' => $this->time->toIso8601String(),
            'end_time' => $this->scheduledEnd()->toIso8601String(),
            'duration_minutes' => $this->scheduledDuration(),
            'location'=>$this->location,
            'supervisor' =>TrainerResource::make($this->trainer),
            'evaluation' => $this->evaluation,
            'interview_note' => $this->interview_note,
            'evaluation_context' => $this->evaluationContext(),
        ];
    }
}
