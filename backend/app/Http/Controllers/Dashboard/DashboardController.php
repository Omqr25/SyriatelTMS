<?php

namespace App\Http\Controllers\Dashboard;

use App\Helpers\ApiCode;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Dashboard\HrDashboardResource;
use App\Http\Resources\Dashboard\SupervisorDashboardResource;
use App\Http\Resources\Dashboard\TraineeDashboardResource;
use App\Services\Dashboard\DashboardService;
use App\Services\Dashboard\ProgramDashboard;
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
