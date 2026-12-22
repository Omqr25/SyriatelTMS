<?php

namespace App\Services\Task;

use App\Enums\TrainingProgramOperation;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\ProgramWorkspace;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Models\Program;
use App\Enums\TaskStatus;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\TrainingProgramService;
use App\Exceptions\ProgramLifecycleConflict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProgramService
{
    public function __construct(protected TrainingProgramService $trainingProgramService, protected TaskService $taskService)
    {
    }

    public function workspace(User $user): array
    {
        Gate::forUser($user)->authorize('create', Program::class);

        return DB::transaction(function () use ($user) {
            $cycle = $this->trainingProgramService->currentTrainingProgram();
            if (! $cycle) {
                return [null, null, []];
            }

            ProgramWorkspace::verifyOwner($cycle->id);
            $plan = $cycle->programs()->where('trainer_id', $user->trainer->id)->first();
            $reviews = $plan ? DB::table('plan_date_reviews')->where('program_id', $plan->id)
                ->whereNull('reviewed_at')->orderBy('revision')->get() : [];

            return [$cycle, $plan ? $this->loadDetails($plan) : null, $reviews];
        });
    }

    public function reviewDates(User $user, int $programId, int $revision): void
    {
        DB::transaction(function () use ($user, $programId, $revision) {
            $plan = Program::findOrFail($programId);
            Gate::forUser($user)->authorize('update', $plan);
            $guard = app(ProgramLifecycleGuard::class);
            $guard->ensureAllowed($guard->lock($plan->training_program_id), TrainingProgramOperation::Train);
            $review = DB::table('plan_date_reviews')->where('program_id', $plan->id)->where('revision', $revision);
            if (! $review->lockForUpdate()->first()) {
                abort(404);
            }
            $review->whereNull('reviewed_at')->update(['reviewed_at' => now()]);
        }, 3);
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
        return Program::where('training_program_id', $trainingProgramId)
            ->where('department_id', $trainee->department_id)
            ->where('trainer_id', $trainee->trainer_id)
            ->orderBy('id')->first();
    }

    public function store(User $user, array $data)
    {
        Gate::forUser($user)->authorize('create', Program::class);
        $current = $this->trainingProgramService->currentTrainingProgram();
        if (! $current) {
            throw new ProgramLifecycleConflict('INVALID_PROGRAM_PHASE');
        }

        return DB::transaction(function () use ($user, $data, $current) {
            $cycle = TrainingProgram::lockForUpdate()->findOrFail($current->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Train);
            $trainer = $user->trainer()->lockForUpdate()->findOrFail($user->trainer->id);
            if ($cycle->programs()->where('trainer_id', $trainer->id)->lockForUpdate()->first()) {
                throw new ErrorException(__('program.program_in_this_training_program_exist'), 409);
            }
            $milestones = $data['phases'];
            unset($data['phases']);
            $program = $trainer->programs()->create($data + [
                'department_id' => $trainer->department_id,
                'training_program_id' => $cycle->id,
            ]);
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
        }, 3);
    }

    public function taskCandidates(User $user, ?int $programId): array
    {
        $program = $programId ? Program::findOrFail($programId) : null;
        if ($program) Gate::forUser($user)->authorize('view', $program);
        if (!$program) {
            Gate::forUser($user)->authorize('create', Program::class);
            $cycle = $this->trainingProgramService->currentTrainingProgram();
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
        app(ProgramLifecycleGuard::class)->ensureAllowed($program->trainingProgram, TrainingProgramOperation::Train);
        return $this->loadDetails($program);
    }

    public function update(int $programId, array $data): Program
    {
        $plan = Program::findOrFail($programId);
        Gate::forUser(auth('api')->user())->authorize('update', $plan);
        return DB::transaction(function () use ($programId, $data, $plan) {
            $cycle = app(ProgramLifecycleGuard::class)->lock($plan->training_program_id);
            $program = Program::lockForUpdate()->findOrFail($programId);
            Gate::forUser(auth('api')->user())->authorize('update', $program);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Train, (int) $program->training_program_id);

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
        }, 3);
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
