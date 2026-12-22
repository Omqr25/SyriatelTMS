<?php

namespace App\Http\Resources\Task;

use App\Enums\TrainingProgramOperation;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class ProgramResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cycle = $this->trainingProgram;
        $guard = app(ProgramLifecycleGuard::class);
        $gate = Gate::forUser($request->user('api'));
        $canManage = $guard->allows($cycle, TrainingProgramOperation::Train)
            && $gate->allows('update', $this->resource);
        $hasDetails = $this->relationLoaded('milestones');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'start_date' => $cycle->start_date->toDateString(),
            'end_date' => $cycle->end_date->toDateString(),
            'deadline' => $cycle->end_date->toDateString(),
            'historical' => $cycle === null || $cycle->hasEnded() || $cycle->archived_at !== null,
            'can_update' => $this->when($hasDetails, $canManage),
            'can_assign_tasks' => $this->when($hasDetails, $canManage),
            'phases_count' => $this->whenCounted('milestones'),
            'phases' => MilestoneResource::collection(
                $this->whenLoaded('milestones')
            ),
        ];
    }
}
