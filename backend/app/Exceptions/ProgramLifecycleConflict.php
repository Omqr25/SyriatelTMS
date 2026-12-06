<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

final class ProgramLifecycleConflict extends ErrorException
{
    public function __construct(public readonly string $reasonCode, ?string $legacyReason = null)
    {
        parent::__construct(__('training_program.lifecycle_'.strtolower($reasonCode)), 409, ['reason' => $legacyReason ?? $reasonCode]);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => $this->reasonCode,
            'message' => $this->getMessage(),
            'data' => $this->data,
        ], $this->errorCode);
    }
}
