<?php

namespace App\Http\Resources\Announcemnt;

use App\Enums\SurveyStatus;
use App\Http\Resources\User\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnnouncemntResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $survey = $this->relationLoaded('survey') ? $this->survey : null;
        $surveyStatus = $survey?->status;
        if ($surveyStatus === SurveyStatus::OPEN && $survey->closes_at <= now()) {
            $surveyStatus = SurveyStatus::CLOSED;
        }

        return [
          'id'=>$this->id,
          'title'=>$this->title,
          'description'=>$this->description,
          'publisher'=>UserResource::make($this->publisher),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'department_id' => $this->department_id,
            'department_name' => $this->whenLoaded('department', fn () => $this->department?->name),
            'training_program_id' => $this->training_program_id,
            'read_only' => $this->training_program_id === null || ($this->relationLoaded('trainingProgram')
                && ($this->trainingProgram?->hasEnded() || ! $this->trainingProgram?->isVisible())),
            'survey_id' => $this->survey_id,
            'survey_status' => $surveyStatus?->value,
            'survey_path' => $survey ? '/trainee/surveys/'.$survey->id : null,
            'survey_closes_at' => $survey?->closes_at?->toIso8601String(),
            'announced_at'=>$this->created_at->format('Y-m-d H:i'),
          'audiences_count'  => $this->audiences_count,
            'read' => $this->relationLoaded('traineeAudience') ? $this->traineeAudience?->read : null,

        ];
    }
}
