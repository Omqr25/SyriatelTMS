<?php

namespace App\Services\Audit;

use Illuminate\Container\Attributes\Scoped;

#[Scoped]
final class AuditRequestContext
{
    public private(set) ?string $requestId = null;

    public private(set) ?string $sourceIp = null;

    public function run(string $requestId, ?string $sourceIp, callable $callback): mixed
    {
        $previousId = $this->requestId;
        $previousIp = $this->sourceIp;

        $this->requestId = $requestId;
        $this->sourceIp = $sourceIp;

        try {
            return $callback();
        } finally {
            $this->requestId = $previousId;
            $this->sourceIp = $previousIp;
        }
    }
}
