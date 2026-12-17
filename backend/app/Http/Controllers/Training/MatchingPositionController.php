<?php

namespace App\Http\Controllers\Training;

use App\Enums\TrainingProgramOperation;
use App\Services\Training\ProgramLifecycleGuard;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\MatchingPositionRequest;
use App\Http\Resources\Training\MatchingPositionResource;
use App\Models\AllocationLock;
use App\Models\Position;
use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatchingPositionController extends Controller
{
    use ApiResponse;

    public function index(TrainingProgram $program): JsonResponse
    {
        return $this->success(MatchingPositionResource::collection(
            $program->positions()->orderBy('title')->orderBy('id')->get()
        ));
    }

    public function store(MatchingPositionRequest $request, TrainingProgram $program): JsonResponse
    {
        $position = DB::transaction(function () use ($request, $program) {
            $position = $this->programForWrite($program)->positions()->make($request->validated());
            $this->validatePosition($position);
            $position->save();

            return $position;
        });

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'), 201);
    }

    public function update(MatchingPositionRequest $request, TrainingProgram $program, Position $position): JsonResponse
    {
        $position = DB::transaction(function () use ($request, $program, $position) {
            $position = $this->positionForWrite($program, $position);
            $data = $request->validated();
            if (isset($data['constraints'])) {
                $data['constraints'] = array_replace($position->constraints ?? [], $data['constraints']);
            }
            $position->fill($data);
            $this->validatePosition($position);
            $position->save();

            return $position;
        });

        return $this->success(MatchingPositionResource::make($position), __('matching_positions.saved'));
    }

    public function destroy(TrainingProgram $program, Position $position): JsonResponse
    {
        DB::transaction(function () use ($program, $position) {
            $position = $this->positionForWrite($program, $position);
            abort_if(AllocationLock::query()->where('position_id', $position->id)->exists(), 409, __('matching_positions.locked'));
            $position->delete();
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

        return $program;
    }

    private function positionForWrite(TrainingProgram $program, Position $position): Position
    {
        abort_if($position->training_program_id !== $program->id, 404);

        return $this->programForWrite($program)->positions()->lockForUpdate()->findOrFail($position->id);
    }

    private function validatePosition(Position $position): void
    {
        if (blank($position->description) && blank($position->responsibilities)
            && blank($position->academic_level) && blank($position->experience_level)
            && blank($position->required_skills) && blank($position->preferred_skills)
            && blank($position->target_majors)) {
            throw ValidationException::withMessages(['description' => __('matching_positions.details_required')]);
        }

        if ($position->min_seats > $position->max_seats) {
            throw ValidationException::withMessages(['min_seats' => __('matching_positions.seat_bounds')]);
        }

        if ($position->exists && $position->isDirty('max_seats')
            && AllocationLock::query()->where('position_id', $position->id)->count() > $position->max_seats) {
            throw ValidationException::withMessages(['max_seats' => __('matching_positions.locked_capacity')]);
        }
    }
}
