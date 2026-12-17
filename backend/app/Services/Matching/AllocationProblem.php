<?php

namespace App\Services\Matching;

use RuntimeException;

class AllocationProblem extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 409, public readonly array $details = [])
    {
        parent::__construct($reason);
    }
}
