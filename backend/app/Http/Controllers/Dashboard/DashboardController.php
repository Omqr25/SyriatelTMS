<?php

namespace App\Http\Controllers\Dashboard;

use App\Helpers\ApiCode;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Dashboard\HrDashboardResource;
use App\Http\Resources\Dashboard\SupervisorDashboardResource;
use App\Http\Resources\Dashboard\TraineeDashboardResource;
use App\Services\Dashboard\DashboardService;
use App\Services\Dashboard\ExecutiveAnalyticsAccess;
use App\Services\Dashboard\ProgramDashboard;
use App\Services\Training\ProgramWorkspace;
use App\Models\TrainingProgram;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;
    public function __construct( protected  DashboardService $dashboardService){}

    public function HR()
    {
        $dashboard=$this->dashboardService->HR();
        return $this->success(HrDashboardResource::make($dashboard));
    }

    public function overview(Request $request, ProgramDashboard $dashboard)
    {
        return $this->success($dashboard->overview($request));
    }

    public function program(TrainingProgram $program, ProgramDashboard $dashboard)
    {
        return $this->success($dashboard->program($program));
    }

    public function department(TrainingProgram $program, int $department, ProgramDashboard $dashboard)
    {
        ProgramWorkspace::verifyOwner($program->id);
        abort_if($program->isDraft(), 404);

        return $this->success($dashboard->departments(TrainingProgram::whereKey($program->id), $this->today(), $department));
    }

    public function executiveAccess(Request $request, ExecutiveAnalyticsAccess $access)
    {
        return $this->success(['allowed' => $access->grants($request->user()) !== null]);
    }

    public function executive(Request $request, ExecutiveAnalyticsAccess $access, ProgramDashboard $dashboard)
    {
        return $this->success($dashboard->overview($request, $access->programs($request->user()), executive: true));
    }

    public function executiveOptions(Request $request, ExecutiveAnalyticsAccess $access)
    {
        return $this->success($access->programs($request->user())->orderByDesc('start_date')->orderBy('id')->get(['id', 'name']));
    }

    public function executiveProgram(Request $request, int $program, ExecutiveAnalyticsAccess $access, ProgramDashboard $dashboard)
    {
        $cohort = $access->programs($request->user())->findOrFail($program);

        return $this->success($dashboard->program($cohort));
    }

    public function executiveDepartment(Request $request, int $department, ExecutiveAnalyticsAccess $access, ProgramDashboard $dashboard)
    {
        $filter = $request->validate(['program_id' => 'nullable|integer|min:1']);
        $programs = $access->programs($request->user());
        if (isset($filter['program_id'])) {
            (clone $programs)->findOrFail($filter['program_id'], ['id']);
            $programs->whereKey($filter['program_id']);
        }

        return $this->success($dashboard->departments($programs, $this->today(), $department));
    }

    private function today(): string
    {
        return today(TrainingProgram::TIMEZONE)->toDateString();
    }

    public function trainer()
    {
        $dashboard = $this->dashboardService->trainer(auth('api')->user());
        return $this->success(SupervisorDashboardResource::make($dashboard));
    }

    public function trainee()
    {
        $dashboard = $this->dashboardService->trainee(auth('api')->user());
        return $this->success(TraineeDashboardResource::make($dashboard));
    }

    public function trainingCycle()
    {
        $report = $this->dashboardService->generateTrainingCycleReport();
        return $this->success($report);
    }
}
