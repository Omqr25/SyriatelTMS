<?php

namespace App\Services\Task;

use App\Enums\TrainingProgramOperation;
use App\Enums\TrainingProgramPhase;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\ProgramWorkspace;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Models\Program;
use App\Enums\TaskStatus;
use App\Models\TrainingProgram;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Services\Training\TrainingProgramService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProgramService
{
    /**
     * Create a new class instance.
     */
    public function __construct(protected TrainingProgramService $trainingProgramService, protected TaskService $taskService)
    {
        //
    }

    public function ownedPrograms(Request $request): array
    {
        $user = $request->user('api');
        $owned = Program::where('trainer_id', $user->trainer?->id)->whereNotNull('trainer_id');
        $cycle = ProgramWorkspace::selected();
        if (! $cycle && $request->filled('program')) {
            // Resolve existing plan links without trusting a client-supplied owner.
            $cycle = (clone $owned)->find($request->integer('program'))?->trainingProgram;
        }
        $cycles = TrainingProgram::operational()
            ->orderByDesc('start_date')->orderByDesc('id')->get()
            ->filter(fn ($item) => in_array($item->lifecyclePhase(), [
                TrainingProgramPhase::InProgress, TrainingProgramPhase::RegistrationOpen,
            ], true))->values();
        $cycle ??= $cycles->first(fn ($item) => $item->lifecyclePhase() === TrainingProgramPhase::InProgress)
            ?? $cycles->first();

        $summary = static fn (TrainingProgram $item) => [
            'id' => $item->id, 'name' => $item->name,
            'start_date' => $item->start_date->toDateString(), 'end_date' => $item->end_date->toDateString(),
        ];

        return [
            'plans' => $owned->where('training_program_id', $cycle?->id)
                ->with('trainingProgram')->withCount('milestones')->orderBy('start_date')->orderBy('id')->get(),
            'cycle_id' => $cycle?->id,
            // A linked plan can belong to a cycle outside the dropdown.
            'cycle' => $cycle ? $summary($cycle) : null,
            'cycles' => $cycles->map($summary),
            'can_create' => Gate::forUser($user)->allows('create', Program::class)
                && app(ProgramLifecycleGuard::class)->allows($cycle, TrainingProgramOperation::Setup),
        ];
    }

    public function myProgram(User $user): Program
    {
        $program = $this->traineePlan($user);
        if (! $program) {
            throw new ErrorException(__('program.no_program_for_you'), ApiCode::NOT_FOUND);
        }

        return $this->loadDetails($program->loadCount('milestones'), $user->trainee->id);
    }

    public function traineePlan(User $user): ?Program
    {
        $trainee = $user->trainee;
        $trainingProgramId = $trainee?->application?->training_program_id;

        if (! $trainingProgramId || $trainee->status !== \App\Enums\TraineeStatus::ACTIVE
            || $user->status !== \App\Enums\UserStatus::ACTIVE) {
            return null;
        }

        // Team membership requires the same supervisor, department and training cycle.
        $today = today(TrainingProgram::TIMEZONE)->toDateString();

        return Program::where('training_program_id', $trainingProgramId)
            ->whereHas('trainingProgram', fn ($query) => $query->operational()->where('start_date', '<=', $today))
            ->where('start_date', '<=', $today)
            ->where('deadline', '>=', $today)
            ->where('department_id', $trainee->department_id)
            ->where('trainer_id', $trainee->trainer_id)
            ->orderBy('id')->first();
    }

    public function store(User $user, array $data)
    {
        Gate::forUser($user)->authorize('create', Program::class);
        $training_program = $this->planCycle();
        if (!$training_program) {
            throw new ErrorException(__('program.no_open_training'));
        }
        return DB::transaction(function () use ($user, $data, $training_program) {
            $cycle = $training_program->newQuery()->lockForUpdate()->findOrFail($training_program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Setup);
            $this->validateSchedule($cycle, $user->trainer->id, $data);
            $milestones = $data['phases'];
            unset($data['phases']);
            $data=array_merge($data,['department_id'=>$user->trainer->department_id,'training_program_id'=>$training_program->id]);
            $program = $user->trainer->programs()->create($data);
            foreach ($milestones as $index => $phaseData) {
                $tasks = $phaseData['tasks'] ?? [];
                unset($phaseData['tasks']);
                $phase = $program->milestones()->create($phaseData);
                foreach ($tasks as $taskIndex => $task) {
                    try {
                        $this->taskService->createForPhase($phase, $program, $task, $user);
                    } catch (ValidationException $exception) {
                        $errors = [];
                        foreach ($exception->errors() as $field => $messages) {
                            $errors["phases.$index.tasks.$taskIndex.$field"] = array_map(
                                fn ($message) => __('plan_validation.location', [
                                    'phase' => $index + 1, 'task' => $taskIndex + 1, 'message' => $message,
                                ]),
                                $messages,
                            );
                        }
                        throw ValidationException::withMessages($errors);
                    }
                }
            }
            return $this->loadDetails($program);
        });
    }
    public function taskCandidates(User $user, ?int $programId): array
    {
        $program = $programId ? Program::findOrFail($programId) : null;
        if ($program) {
            Gate::forUser($user)->authorize('view', $program);
            ProgramWorkspace::verifyOwner($program->training_program_id);
        }
        if (!$program) {
            Gate::forUser($user)->authorize('create', Program::class);
            $cycle = $this->planCycle();
            if (!$cycle) return [];
            $program = new Program([
                'trainer_id' => $user->trainer->id,
                'department_id' => $user->trainer->department_id,
                'training_program_id' => $cycle->id,
            ]);
            $program->setRelation('trainingProgram', $cycle);
        }
        if (! app(ProgramLifecycleGuard::class)->allows($program->trainingProgram, TrainingProgramOperation::Train)) {
            return [];
        }
        return $this->taskService->eligibleTrainees($program)->get()
            ->map(fn ($trainee) => ['id' => $trainee->id, 'name' => $trainee->user->name])
            ->sortBy('name')->values()->all();
    }

    public function find(int $programId): Program
    {
        $program = Program::findOrFail($programId);
        Gate::forUser(auth('api')->user())->authorize('view', $program);
        ProgramWorkspace::verifyOwner($program->training_program_id);
        return $this->loadDetails($program);
    }

    // Both create and edit hold the same exclusive cycle lock before reading competing ranges.
    private function validateSchedule(TrainingProgram $cycle, int $trainerId, array $data, ?Program $plan = null): void
    {
        $start = $data['start_date'] ?? $plan?->start_date;
        $end = $data['deadline'] ?? $plan?->deadline;
        if (! $start || ! $end) {
            throw ValidationException::withMessages(['start_date' => __('plan_validation.missing_dates')]);
        }
        if (! $plan && $start < today(TrainingProgram::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['start_date' => __('plan_validation.past_start')]);
        }
        if ($start < $cycle->start_date->toDateString() || $start > $end) {
            throw ValidationException::withMessages(['start_date' => __('plan_validation.range', ['date' => $cycle->start_date->toDateString()])]);
        }
        if ($end >= $cycle->end_date->toDateString()) {
            throw ValidationException::withMessages(['deadline' => __('plan_validation.cycle_end', ['date' => $cycle->end_date->toDateString()])]);
        }

        $others = $cycle->programs()->where('trainer_id', $trainerId)
            ->when($plan, fn ($query) => $query->whereKeyNot($plan->id));
        if ((clone $others)->where(fn ($query) => $query->whereNull('start_date')->orWhereNull('deadline'))->exists()) {
            throw ValidationException::withMessages(['start_date' => __('plan_validation.missing_dates')]);
        }
        if ($others->where('start_date', '<=', $end)->where('deadline', '>=', $start)->exists()) {
            throw ValidationException::withMessages(['start_date' => __('plan_validation.overlap')]);
        }
    }

    public function update(int $programId, array $data): Program
    {
        $plan = Program::findOrFail($programId);
        Gate::forUser(auth('api')->user())->authorize('update', $plan);

        return DB::transaction(function () use ($programId, $data, $plan) {
            $cycle = TrainingProgram::lockForUpdate()->findOrFail($plan->training_program_id);
            $program = Program::lockForUpdate()->findOrFail($programId);
            Gate::forUser(auth('api')->user())->authorize('update', $program);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Setup, (int) $program->training_program_id);

            if (isset($data['start_date']) || isset($data['deadline'])) {
                $this->validateSchedule($cycle, $program->trainer_id, $data, $program);
            }
            if (isset($data['deadline']) && $program->milestones()
                ->whereHas('tasks', fn ($query) => $query->where('deadline', '>=', $data['deadline']))->exists()) {
                throw ValidationException::withMessages(['deadline' => __('task.before_program_deadline')]);
            }

            $phases = $data['phases'] ?? null;
            unset($data['phases']);
            $program->update($data);

            if ($phases !== null) {
                $existingIds = $program->milestones()->pluck('id');
                $keptIds = array_column($phases, 'id');
                $removed = $program->milestones()->whereIn('id', $existingIds->diff($keptIds));
                if ((clone $removed)->has('tasks')->exists()) {
                    throw ValidationException::withMessages(['phases' => __('task.phase_has_tasks')]);
                }
                $removed->delete();

                foreach ($phases as $phaseData) {
                    if (isset($phaseData['id'])) {
                        $phase = $program->milestones()->findOrFail($phaseData['id']);
                        unset($phaseData['id']);
                        $phase->update($phaseData);
                    } else {
                        $program->milestones()->create($phaseData);
                    }
                }
            }
            return $this->loadDetails($program);
        });
    }

    public function delete(int $programId): void
    {
        DB::transaction(function () use ($programId) {
            $cycle = app(ProgramLifecycleGuard::class)->lock(Program::findOrFail($programId)->training_program_id);
            $program = Program::lockForUpdate()->findOrFail($programId);
            Gate::forUser(auth('api')->user())->authorize('delete', $program);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Setup, (int) $program->training_program_id);
            if ($program->milestones()->has('tasks')->exists()) {
                throw ValidationException::withMessages(['program' => __('task.phase_has_tasks')]);
            }
            $program->delete();
        });
    }

    private function planCycle(): ?TrainingProgram
    {
        return ProgramWorkspace::selected()
            ?? $this->trainingProgramService->currentTrainingProgram()
            ?? $this->trainingProgramService->openProgram();
    }

    private function loadDetails(Program $program, ?int $traineeId = null): Program
    {
        return $program->load([
            'trainingProgram',
            'milestones' => fn ($milestones) => $milestones->chaperone(),
            'milestones.tasks' => fn ($tasks) => $tasks->chaperone()
                ->when($traineeId !== null, fn ($query) => $query->where('trainee_id', $traineeId)
                    ->where('status', '!=', TaskStatus::DRAFT->value))
                ->with('trainee.user.roles', 'trainee.department', 'attachments'),
        ]);
    }
}
