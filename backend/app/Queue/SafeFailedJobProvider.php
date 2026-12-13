<?php

namespace App\Queue;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;

final class SafeFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        $code = match (true) {
            $exception instanceof TimeoutExceededException => 'JOB_TIMEOUT',
            $exception instanceof MaxAttemptsExceededException => 'JOB_ATTEMPTS_EXHAUSTED',
            default => 'JOB_FAILED',
        };

        // Laravel stores the string representation separately from the retry payload.
        return parent::log($connection, $queue, $payload, $code);
    }
}
