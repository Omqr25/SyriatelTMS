<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

trait FailsAuditInsert
{
    private function assertAuditRollback(callable $request): void
    {
        $count = DB::table('security_audit_events')->count();
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed) {
            if ($armed && str_starts_with($sql, 'insert into') && str_contains($sql, 'security_audit_events')) {
                $armed = false;
                throw new RuntimeException('private audit diagnostic');
            }
        });
        $request()->assertStatus(503)->assertExactJson(['message' => __('messages.error.server_error')]);
        $this->assertFalse($armed);
        $this->assertDatabaseCount('security_audit_events', $count);
    }
}
