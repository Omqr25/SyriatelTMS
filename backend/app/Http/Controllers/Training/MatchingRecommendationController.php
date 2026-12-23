<?php

namespace App\Http\Controllers\Training;

use App\Enums\TrainingProgramOperation;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use App\Services\Matching\MatchingAssessments;
use App\Services\Matching\Recommendations;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class MatchingRecommendationController extends Controller
{
    use ApiResponse;

    public function applicants(Request $request, int $program, int $position, Recommendations $recommendations): JsonResponse
    {
        abort_unless(MatchingAssessments::activeReviewer($request->user()->id, false), 403);
        $data = DB::transaction(function () use ($program, $position, $recommendations) {
            $cycle = TrainingProgram::findOrFail($program);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Recruit);
            $cycle->positions()->where('enabled', true)->findOrFail($position);

            return $recommendations->applicants($cycle, $position);
        });
        app(SecurityAudit::class)->access('view', 'position_applicants', $position, $program);

        return $this->success($data)->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request, int $program, int $application, Recommendations $recommendations): JsonResponse
    {
        abort_unless(MatchingAssessments::activeReviewer($request->user()->id, false), 403);
        $data = DB::transaction(function () use ($program, $application, $recommendations) {
            $cycle = TrainingProgram::findOrFail($program);
            $applicant = $cycle->applications()->findOrFail($application);
            Gate::authorize('view', $applicant);
            app(ProgramLifecycleGuard::class)->ensureAllowed($cycle, TrainingProgramOperation::Recruit);

            return $recommendations->details($cycle, $applicant);
        });
        app(SecurityAudit::class)->access('view', 'matching_recommendations', $application, $program);

        return $this->success($data)->header('Cache-Control', 'private, no-store');
    }
}
