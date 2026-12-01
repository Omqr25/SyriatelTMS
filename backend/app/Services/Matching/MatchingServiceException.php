<?php

namespace App\Services\Matching;

use RuntimeException;

class MatchingServiceException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
