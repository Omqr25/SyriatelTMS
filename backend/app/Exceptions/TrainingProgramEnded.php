<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final class TrainingProgramEnded extends UnauthorizedHttpException
{
    public function __construct()
    {
        parent::__construct('Bearer');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => __('auth.trainingProgramEnded', locale: $request->getPreferredLanguage(['en', 'ar'])),
            'data' => ['reason' => 'training_program_ended'],
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
