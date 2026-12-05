<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SurveyStale extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, __('survey_builder.stale'));
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => 'survey_stale'], $this->getStatusCode());
    }
}
