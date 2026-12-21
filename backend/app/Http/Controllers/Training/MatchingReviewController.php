<?php

namespace App\Http\Controllers\Training;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\MatchingAssessments;
use App\Services\Matching\MatchingReviews;
use App\Services\Matching\MatchingSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MatchingReviewController extends Controller
{
    use ApiResponse;

    public function __construct(private MatchingReviews $reviews) {}

    public function store(Request $request, int $program, MatchingAssessments $assessments): JsonResponse
    {
        try {
            $id = $assessments->queue($program, $request->user()->id);

            return $this->success(['assessment_id' => $id, 'status' => 'queued'], __('matching.assessment_queued'), 202);
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }
    }

    public function index(Request $request, int $program): JsonResponse
    {
        $search = $request->isMethod('post');
        if ($search && ! MatchingAssessments::queueVisible($program)) {
            return $this->problem(new AllocationProblem('matching_disabled', 404));
        }
        $filters = $request->validate([
            'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
            'position_id' => 'nullable|integer|min:1',
            'rule' => 'nullable|in:allowed_cities,min_gpa,min_year_of_study,requires_full_time_commitment,required_majors,must_have_keywords',
            'status' => 'nullable|in:approved,declined,open',
            'search' => 'nullable|string|max:100',
        ], ['*' => __('matching.review_page_invalid')]);
        try {
            $data = $this->reviews->listing($program, $request->user()->id, $request->integer('per_page', 50), $search ? $filters : null);

            return $this->success($data, __('matching.assessment_'.$data['status']), $data['status'] === 'queued' ? 202 : 200);
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }
    }

    public function show(Request $request, int $program, int $case): JsonResponse
    {
        try {
            $detail = $this->reviews->review($program, $request->user()->id, $case);
            $detail['suggestions_enabled'] = MatchingSuggestions::available($program, $detail);

            return $this->success($detail, __('matching.review_detail'));
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }
    }

    public function suggestions(Request $request, int $program, int $case, MatchingSuggestions $suggestions): JsonResponse
    {
        try {
            $detail = $this->reviews->review($program, $request->user()->id, $case);
            $data = $suggestions->fetch($program, $detail);

            return $this->success($data, __('matching.suggestions'))->header('Cache-Control', 'private, no-store');
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }
    }

    public function decide(Request $request, int $program, int $case, string $action): JsonResponse
    {
        $data = $request->validate([
            'fingerprint' => ['required', 'string', 'size:64'],
            'version' => ['required', 'integer', 'min:0', 'max:4294967294'],
            'reason' => ['required', 'string', 'max:500'],
            'state' => ['missing'], 'status' => ['missing'], 'actor_id' => ['missing'],
        ], ['*' => __('matching.review_invalid')]);
        try {
            $result = $this->reviews->review($program, $request->user()->id, $case, [...$data, 'action' => $action]);

            return $this->success($result, __('matching.review_saved'));
        } catch (AllocationProblem $error) {
            return $this->problem($error);
        }
    }

    private function problem(AllocationProblem $error): JsonResponse
    {
        return $this->error(__('matching.'.$error->reason), $error->status, ['reason' => $error->reason, ...$error->details]);
    }
}
