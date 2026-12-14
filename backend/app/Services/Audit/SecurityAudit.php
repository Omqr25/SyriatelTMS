<?php

namespace App\Services\Audit;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class SecurityAudit
{
    public function __construct(private AuditWriter $writer, private AuditRequestContext $context) {}

    public function account(string $action, ?User $user, string $outcome = 'success', ?UserRole $role = null): void
    {
        $system = in_array($action, ['password_recovery', 'activation_link', 'account_locked', 'account_dormant', 'account_restored'], true);
        $this->write($action, $outcome, 'account', $user?->id, $system ? null : $user, role: $role, system: $system);
    }

    public function access(string $action, string $type, int|string $id, ?int $program = null, array $metadata = []): void
    {
        $this->write($action, 'success', $type, $id, auth('api')->user(), $program, $metadata);
    }

    public function mutation(
        UserRole $role, string $action, string $type, int $id, ?int $program = null, array $metadata = [], ?User $actor = null,
    ): void {
        $actor ??= auth('api')->user();
        if (! $actor || DB::transactionLevel() === 0) {
            throw new \LogicException('An audited decision requires an actor and a transaction.');
        }

        $this->write($action, 'success', $type, $id, $actor, $program, $metadata, $role);
    }

    public function denied(?User $actor, int $status, string $type, int|string|null $id, ?int $program): void
    {
        $this->write('authorize', 'denied', $type, $id, $actor, $program, metadata: ['http_status' => $status]);
    }

    public function scopedMiss(?User $actor, string $type): void
    {
        $this->write('scoped_lookup', 'failure', $type, null, $actor, metadata: ['http_status' => 404]);
    }

    private function write(
        string $action, string $outcome, string $type, int|string|null $id, ?User $actor,
        ?int $program = null, array $metadata = [], ?UserRole $role = null, bool $system = false,
    ): void {
        try {
            if ($action === 'logout' && $actor) {
                try {
                    $roles = $actor->roles()->useWritePdo()->limit(2)->get();
                    $role = $roles->count() === 1 ? $roles->first()->role : null;
                } catch (Throwable) {
                    // Still record the revocation without guessing from cached roles.
                    $role = null;
                }
            } elseif ($role === null && $actor?->relationLoaded('roles') && $actor->roles->count() === 1) {
                $role = $actor->roles->first()->role;
            }
            $this->writer->record($action, $outcome, $type, $id, $actor?->id, $role, $program, $metadata, $system);
        } catch (Throwable) {
            // Neither the database exception nor its bindings belong in logs or failed jobs.
            try {
                Log::error('Security audit unavailable.', [
                    'action' => $action, 'request_id' => $this->context->requestId,
                ]);
            } catch (Throwable) {
                // A failed secondary log must not override rejection or logout.
            }
            if ($outcome === 'success' && $action !== 'logout') {
                throw new ServiceUnavailableHttpException();
            }
        }
    }
}
