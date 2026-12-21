<?php

namespace App\Http\Controllers\Training;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\MatchingAssessments;
use App\Services\Matching\MatchingServiceException;
use App\Services\Matching\MatchingTerminology;
use App\Services\Matching\TerminologyPublication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MatchingTerminologyController extends Controller
{
    use ApiResponse;

    public function __invoke(Request $request, int $program, MatchingAssessments $assessments,
        MatchingTerminology $terms, TerminologyPublication $publication): JsonResponse
    {
        try {
            if (! MatchingAssessments::queueVisible($program)) {
                throw new AllocationProblem('matching_disabled', 404);
            }
            $actor = $request->user()->id;
            $cycle = $assessments->authorize($program, $actor, false);
            if ($request->isMethod('get')) {
                $params = $request->validate(['revision' => 'string|max:32'], ['*' => __('matching.registry_invalid')]);
                $result = isset($params['revision']) ? $terms->export($program, $params['revision']) : $terms->catalog($cycle, $actor);
            } else {
                $data = $request->validate([
                    'action' => 'required|in:alias,retire,restore,import,exception,revoke,preview,publish',
                    'reason' => 'required_unless:action,preview,publish|string|max:500',
                    'base' => 'required_if:action,alias,retire,restore,import|string|max:32',
                    'source' => 'required_if:action,restore|string|max:32',
                    'concept' => 'required_if:action,alias,retire|string|max:70',
                    'aliases' => 'required_if:action,alias|array|list|min:1|max:2',
                    'aliases.*' => 'required|string|max:150',
                    'alias' => 'required_if:action,retire|string|max:150',
                    'concepts' => 'required_if:action,import|array|list|min:1|max:500',
                    'concepts.*' => 'array:id,domain,en,ar,aliases,scope,status,revision',
                    'concepts.*.id' => 'required|string|max:70',
                    'case_id' => 'required_if:action,exception|integer|min:1',
                    'version' => 'required_with:case_id|integer|min:0',
                    'fingerprint' => 'required_with:case_id|string|size:64',
                    'exception_id' => 'required_if:action,revoke|integer|min:1',
                    'proposal' => 'required_if:action,preview,publish|integer|min:1',
                    'confirmation' => 'required_if:action,publish|string|size:64',
                ], ['*' => __('matching.registry_invalid')]);
                $result = match ($data['action']) {
                    'exception', 'revoke' => $terms->exception($program, $actor, $data),
                    'preview', 'publish' => $publication->review($program, $actor, $data['proposal'],
                        $data['action'] === 'publish' ? $data['confirmation'] : null),
                    default => $terms->propose($program, $actor, $data),
                };
            }

            return $this->success($result, __('matching.terminology'))->header('Cache-Control', 'private, no-store');
        } catch (AllocationProblem $error) {
            return $this->error(__('matching.'.$error->reason), $error->status, ['reason' => $error->reason]);
        } catch (MatchingServiceException) {
            return $this->error(__('matching.assessment_unavailable'), 409, ['reason' => 'assessment_unavailable']);
        }
    }
}
