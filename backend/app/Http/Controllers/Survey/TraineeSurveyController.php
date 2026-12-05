<?php

namespace App\Http\Controllers\Survey;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\Surveys\SurveyResponseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TraineeSurveyController extends Controller
{
    use ApiResponse;

    public function __construct(private SurveyResponseService $surveys) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->surveys->list($request->user()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->success($this->surveys->show($id, $request->user()));
    }

    public function saveDraft(Request $request, int $id): JsonResponse
    {
        return $this->success($this->surveys->store($id, $request->user(), $request->only('answers', 'expected_revision'), final: false));
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        return $this->success($this->surveys->store($id, $request->user(), $request->only('answers', 'expected_revision'), final: true));
    }
}
