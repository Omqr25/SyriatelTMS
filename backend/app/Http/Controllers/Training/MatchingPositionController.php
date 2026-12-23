<?php

namespace App\Http\Controllers\Training;

use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\MatchingPositionRequest;
use App\Http\Resources\Training\MatchingPositionResource;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\Position;
use App\Models\PositionDefinition;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatchingPositionController extends Controller
{
    use ApiResponse;

    public function index(TrainingProgram $program): JsonResponse
    {
        return $this->success(MatchingPositionResource::collection(
            $program->positions()->with('definition:id,revision,archived_at')->orderBy('title')->orderBy('id')->get()
        ));
    }

    public function store(MatchingPositionRequest $request, TrainingProgram $program): JsonResponse
    {
        $position = DB::transaction(function () use ($request, $program) {
            $position = $this->programForWrite($program)->positions()->make($request->safe()->except(['enabled', 'expected_revision']));
            $position->enabled = $request->boolean('enabled', true);
            $this->persist($position);

            return $position;
        });

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'), 201);
    }

    public function update(MatchingPositionRequest $request, TrainingProgram $program, Position $position): JsonResponse
    {
        $position = DB::transaction(function () use ($request, $program, $position) {
            $position = $this->positionForWrite($program, $position);
            $data = $request->validated();
            if (isset($data['expected_revision'])) {
                $position->checkRevision($data['expected_revision']);
            }
            $department = $position->department_id;
            $position->applyFields($data);
            abort_if($position->position_definition_id && $position->department_id !== $department,
                409, __('matching_positions.department_fixed'));
            $position->enabled = $data['enabled'] ?? $position->enabled;
            $this->persist($position);

            return $position;
        });

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'));
    }

    public function destroy(TrainingProgram $program, Position $position): JsonResponse
    {
        DB::transaction(function () use ($program, $position) {
            $position = $this->positionForWrite($program, $position);
            abort_if(AllocationLock::query()->where('position_id', $position->id)->exists(), 409, __('matching_positions.locked'));
            abort_if($position->position_definition_id, 409, __('matching_positions.linked'));
            $position->delete();
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'delete', 'program_position', $position->id, $program->id);
        });

        return $this->success(message: __('matching_positions.deleted'));
    }

    public function retry(TrainingProgram $program, Position $position): JsonResponse
    {
        $position = DB::transaction(function () use ($program, $position) {
            $position = $this->positionForWrite($program, $position);
            abort_unless(MatchingServiceClient::configured(), 503, __('matching_positions.unavailable'));
            $this->validatePosition($position);
            $position->resetEmbedding();
            $position->save();

            return $position;
        });

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.queued'), 202);
    }

    private function programForWrite(TrainingProgram $program): TrainingProgram
    {
        $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
        app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Setup);

        abort_if(AllocationRun::forProgram($program->id)->inProgress()->exists(), 409, __('matching_positions.running'));

        return $program;
    }

    private function positionForWrite(TrainingProgram $program, Position $position): Position
    {
        abort_if($position->training_program_id !== $program->id, 404);

        return $this->programForWrite($program)->positions()->lockForUpdate()->findOrFail($position->id);
    }

    public function import(Request $request, TrainingProgram $program): JsonResponse
    {
        $data = $request->validate([
            'position_definition_id' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:1'],
        ]);
        $position = DB::transaction(function () use ($program, $data) {
            $program = $this->programForWrite($program);
            $definition = PositionDefinition::forWrite($data['position_definition_id'], $data['expected_revision']);
            abort_if($program->positions()->where('position_definition_id', $definition->id)->exists(),
                409, __('matching_positions.duplicate'));
            $position = $program->positions()->make();
            $this->copyDefinition($position, $definition);

            return $position;
        }, 3);

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'), 201);
    }

    public function preview(TrainingProgram $program, Position $position): JsonResponse
    {
        return DB::transaction(function () use ($program, $position) {
            $position = $this->positionForWrite($program, $position);
            $definition = $this->source($position);

            return $this->success($this->comparison($position, $definition))->header('Cache-Control', 'private, no-store');
        });
    }

    public function sync(Request $request, TrainingProgram $program, Position $position): JsonResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string', 'size:64']]);
        $position = DB::transaction(function () use ($program, $position, $data) {
            $position = $this->positionForWrite($program, $position);
            $definition = $this->source($position);
            $comparison = $this->comparison($position, $definition);
            abort_unless(hash_equals($comparison['confirmation'], $data['confirmation']), 409, __('matching_positions.stale'));
            $this->copyDefinition($position, $definition);

            return $position;
        }, 3);

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'));
    }

    private function source(Position $position): PositionDefinition
    {
        $definition = $position->definition()->lockForUpdate()->firstOrFail();
        abort_if($definition->archived_at, 409, __('matching_positions.retired'));

        return $definition;
    }

    private function comparison(Position $position, PositionDefinition $definition): array
    {
        $before = $position->snapshot();
        $after = $definition->snapshot();
        // Compare individual eligibility rules so HR can see the exact changes.
        $before += $before['constraints'];
        $after += $after['constraints'];
        unset($after['constraints']);
        $changes = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $changes[$field] = ['before' => $before[$field], 'after' => $value];
            }
        }
        $scope = [auth('api')->id(), $position->training_program_id, $position->id, $position->revision,
            $definition->id, $definition->revision, $changes];

        return [
            'changes' => $changes,
            'revision' => $definition->revision,
            'confirmation' => hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR), config('app.key')),
        ];
    }

    private function copyDefinition(Position $position, PositionDefinition $definition): void
    {
        $position->fill($definition->snapshot());
        $position->position_definition_id = $definition->id;
        $position->definition_revision = $definition->revision;
        $position->inherited_min_seats = $definition->min_seats;
        $position->inherited_max_seats = $definition->max_seats;
        $this->persist($position);
    }

    private function persist(Position $position): void
    {
        $this->validatePosition($position);
        $action = $position->exists ? 'update' : 'create';
        if ($position->exists) {
            $position->revision++;
        }
        $position->save();
        app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, $action, 'program_position',
            $position->id, $position->training_program_id, ['revision' => $position->revision]);
    }

    private function validatePosition(Position $position): void
    {
        $position->validateRequirements();
        if (! $position->exists) {
            return;
        }
        $locks = AllocationLock::where('position_id', $position->id)->count();
        if ($locks > $position->max_seats) {
            throw ValidationException::withMessages(['max_seats' => __('matching_positions.locked_capacity')]);
        }
        abort_if($locks && (! $position->enabled || $position->requirementsChanged()), 409, __('matching_positions.locked_edit'));
    }
}
