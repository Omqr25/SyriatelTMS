<?php

namespace App\Http\Resources\Training;

use App\Http\Resources\User\TrainerResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InterviewApplicationResource extends JsonResource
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
          'name'=>$this->full_name,
          'status'=>$this->status,
          'interview_id' => $this->latestInterview?->id,
          'supervisor'=>TrainerResource::make($this->latestAssignment?->trainer),
            'time'=>$this->latestInterview?->time->format('y-m-d H:i'),
            'starts_at' => $this->latestInterview?->time->toIso8601String(),
            'duration_minutes' => $this->latestInterview?->durationMinutes(),
            'schedule_version' => $this->latestInterview?->scheduleVersion(),
            'location'=>$this->latestInterview?->location,
            'latitude' => $this->latestInterview?->latitude,
            'longitude' => $this->latestInterview?->longitude,
            'google_maps_url' => $this->latestInterview?->googleMapsUrl(),
            'evaluation' => $this->latestInterview?->evaluation,
            'interview_note' => $this->latestInterview?->interview_note,
        ];
    }
}
