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
        $setupAllowed = $guard->allows($cycle, TrainingProgramOperation::Setup);
        $hasDetails = $this->relationLoaded('milestones');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'training_program_id' => $this->training_program_id,
            'start_date' => $this->start_date,
            'deadline' => $this->deadline,
            'historical' => $cycle === null || $cycle->hasEnded() || $cycle->archived_at !== null,
            'can_update' => $this->when($hasDetails, fn () => $setupAllowed && $gate->allows('update', $this->resource)),
            'can_delete' => $this->when($hasDetails, fn () => $setupAllowed
                && $gate->allows('delete', $this->resource)
                && ! $this->milestones->contains(fn ($milestone) => $milestone->tasks->isNotEmpty())),
            'can_assign_tasks' => $this->when($hasDetails, fn () => $gate->allows('update', $this->resource)
                && $guard->allows($cycle, TrainingProgramOperation::Train)),
            'phases_count' => $this->whenCounted('milestones'),
            'phases' => MilestoneResource::collection(
                $this->whenLoaded('milestones')
            ),
        ];
    }
}
