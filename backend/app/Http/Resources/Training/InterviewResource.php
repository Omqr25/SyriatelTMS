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
            'duration_minutes' => $this->durationMinutes(),
            'location'=>$this->location,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'google_maps_url' => $this->googleMapsUrl(),
            'supervisor' =>TrainerResource::make($this->trainer),
            'evaluation' => $this->evaluation,
            'feedback' => $this->when($this->evaluation !== null, fn () => $this->evaluation_feedback),
            'interview_note' => $this->interview_note,
            'evaluation_context' => $this->evaluationContext() + (
                $this->evaluation === null && $this->trainer?->user_id === $request->user()?->id
                    ? ['interviewer_position' => $this->trainer?->job_title]
                    : []
            ),
            'starts_at' => $this->time->toIso8601String(),
        ];
    }
}
