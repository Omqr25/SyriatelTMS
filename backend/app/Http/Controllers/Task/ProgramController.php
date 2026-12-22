<?php

namespace App\Http\Controllers\Task;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Task\StoreProgramRequest;
use App\Http\Requests\Task\UpdateProgramRequest;
use App\Http\Resources\Task\ProgramResource;
use App\Services\Task\ProgramService;
use Illuminate\Http\Request;

class ProgramController extends Controller
{
    use ApiResponse;
    public function __construct(protected ProgramService $programService)
    {

    }
    public function taskCandidates(Request $request, ?int $programId = null)
    {
        return $this->success($this->programService->taskCandidates($request->user('api'), $programId));
    }

    public function ownedPrograms(Request $request)
    {
        [$cycle, $plan, $reviews] = $this->programService->workspace($request->user('api'));

        return response()->json([
            'message' => 'Success',
            'training' => $cycle ? [
                'id' => $cycle->id,
                'name' => $cycle->name,
                'start_date' => $cycle->start_date->toDateString(),
                'end_date' => $cycle->end_date->toDateString(),
            ] : null,
            'data' => $plan ? [ProgramResource::make($plan)] : [],
            'can_create' => $cycle && ! $plan,
            'reviews' => $reviews,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function reviewDates(Request $request, int $programId, int $revision)
    {
        $this->programService->reviewDates($request->user('api'), $programId, $revision);

        return $this->success();
    }

    public function myProgram(Request $request)
    {
        $program=$this->programService->myProgram($request->user());
        return $this->success(ProgramResource::make($program));
    }

    public function store(StoreProgramRequest $request)
    {
        $user = auth('api')->user();
        $program = $this->programService->store($user, $request->validated());
        return $this->success(ProgramResource::make($program));
    }

    public function update(UpdateProgramRequest $request, int $program_id)
    {
        $program=$this->programService->update($program_id,$request->validated());
        return $this->success( ProgramResource::make($program));

    }

    public function find(int $program_id)
    {
        $program = $this->programService->find($program_id);
        return $this->success(ProgramResource::make($program));
    }
}
