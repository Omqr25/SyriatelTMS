<?php

namespace App\Http\Resources\Training;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MatchingPositionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'training_program_id' => $this->training_program_id,
            'enabled' => $this->enabled,
            'revision' => $this->revision,
            'position_definition_id' => $this->position_definition_id,
            'definition_revision' => $this->definition_revision,
            'inherited_min_seats' => $this->inherited_min_seats,
            'inherited_max_seats' => $this->inherited_max_seats,
            'definition' => $this->whenLoaded('definition', fn () => $this->definition->only(['revision', 'archived_at'])),
            'department_id' => $this->department_id,
            'title' => $this->title,
            'description' => $this->description ?? '',
            'responsibilities' => $this->responsibilities ?? '',
            'required_skills' => $this->required_skills ?? [],
            'preferred_skills' => $this->preferred_skills ?? [],
            'target_majors' => $this->target_majors ?? [],
            'academic_level' => $this->academic_level ?? '',
            'experience_level' => $this->experience_level ?? '',
            'constraints' => $this->resource->matchingConstraints(),
            'locked_seats' => $this->whenHas('locked_seats'),
            'reserved_seats' => $this->whenHas('reserved_seats'),
            'min_seats' => $this->min_seats,
            'max_seats' => $this->max_seats,
            'embedding_status' => $this->embedding_status,
            'embedding_error' => $this->embedding_error,
            'embedding_model_version' => $this->embedding_model_version,
        ];
    }
}
