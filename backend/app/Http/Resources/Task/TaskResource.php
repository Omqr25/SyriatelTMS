<?php

namespace App\Http\Resources\Task;

use App\Enums\TaskStatus;
use App\Enums\TrainingProgramOperation;
use App\Http\Resources\User\TraineeResource;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user('api');
        $gate = Gate::forUser($user);
        $cycle = $this->milestone?->program?->trainingProgram;
        $guard = app(ProgramLifecycleGuard::class);
        $trainingAllowed = $guard->allows($cycle, TrainingProgramOperation::Train);
        $setupAllowed = $guard->allows($cycle, TrainingProgramOperation::Setup);
        $canUpdate = ($this->trainee_id ? $trainingAllowed : $setupAllowed) && $gate->allows('update', $this->resource);
        $canManageFeedback = $gate->allows('manageFeedback', $this->resource);
        $latestEvidence = $this->relationLoaded('evidences') ? $this->evidences->sortByDesc('id')->first() : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'historical' => $cycle === null || $cycle->hasEnded() || $cycle->archived_at !== null,
            'can_start' => $trainingAllowed && $gate->allows('start', $this->resource),
            'can_submit' => $trainingAllowed && $gate->allows('submit', $this->resource),
            'can_update' => $canUpdate,
            'can_delete' => $setupAllowed && $gate->allows('delete', $this->resource),
            'can_assign' => $trainingAllowed && $canUpdate && in_array($this->status, [TaskStatus::DRAFT, TaskStatus::PENDING], true),
            'can_review' => $trainingAllowed && $canManageFeedback && $this->status === TaskStatus::ForReview
                && $latestEvidence !== null && $latestEvidence->targetFeedback === null,
            'milestone_id' => $this->milestone_id,
            'assignment_group_id' => $this->when($canManageFeedback, $this->assignment_group_id),
            'program_id' => $this->milestone?->program_id,
            'is_mine' => $this->trainee_id !== null && (int) $this->trainee_id === (int) $user->trainee?->id,
            'deadline_iso' => $this->deadline?->toIso8601String(),
            'priority' => $this->priority,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'subtasks' => $this->subtasks ?? [],
            'deadline' => $this->deadline?->format('d-m-Y H:i:s'),
            'instructions' => $this->instructions,

            'trainee' => $this->whenLoaded(
                'trainee',
                fn () => TraineeResource::make($this->trainee)
            ),

            'attachments' => TaskAttachmentResource::collection(
                $this->whenLoaded('attachments')
            ),

            'evidences' => EvidenceResource::collection(
                $this->when($this->relationLoaded('evidences') && $gate->allows('manageEvidence', $this->resource), fn () => $this->evidences)
            ),
        ];
    }
}
