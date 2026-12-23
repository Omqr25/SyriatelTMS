<?php

namespace App\Http\Controllers\Training;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Training\ApplicationResource;
use App\Models\Application;
use App\Services\Training\ApplicationService;
use App\Services\Training\EnrollmentPlacements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EnrollmentPlacementController extends Controller
{
    use ApiResponse;

    public function __construct(private EnrollmentPlacements $placements) {}

    public function show(int $application_id): JsonResponse
    {
        return $this->success($this->placements->options(Application::findOrFail($application_id)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function activate(Request $request, int $application_id, ApplicationService $applications): JsonResponse
    {
        $data = $request->validate([
            'position_id' => 'nullable|integer|min:1',
            'reserved_position_id' => 'nullable|integer|min:1',
        ]);
        $application = array_filter($data) ? $this->placements->save($application_id, $data, true)
            : $applications->activateTrainee($application_id);

        return $this->success(ApplicationResource::make($application));
    }

    public function update(Request $request, int $application_id): JsonResponse
    {
        $data = $request->validate([
            'position_id' => 'present|nullable|integer|min:1',
            'reserved_position_id' => 'present|nullable|integer|min:1',
            'version' => 'required|integer|min:0',
        ]);
        $this->placements->save($application_id, $data, false);

        return $this->show($application_id);
    }
}
