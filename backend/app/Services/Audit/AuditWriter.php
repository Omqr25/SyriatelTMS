<?php

namespace App\Services\Audit;

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AuditWriter
{
    private const ACTIONS = [
        'login', 'logout', 'password_change', 'password_recovery', 'password_reset',
        'authorize', 'view', 'download', 'create', 'update', 'delete', 'decide', 'assign',
    ];

    private const RESOURCES = [
        'account', 'application', 'attachment', 'certificate', 'applicant_export',
        'training_program', 'absence', 'leave_request', 'evaluation', 'reevaluation_request',
        'trainee', 'supervisor', 'interview', 'task', 'attendance_record',
    ];

    public function __construct(private AuditRequestContext $context) {}

    /** Use the caller's transaction for successful mutations and call after rollback for independent failure events. */
    public function record(
        string $action,
        string $outcome,
        string $resourceType,
        int|string|null $resourceId = null,
        ?int $actorId = null,
        ?UserRole $actorRole = null,
        ?int $programId = null,
        array $metadata = [],
        bool $system = false,
    ): string {
        if (! in_array($action, self::ACTIONS, true)
            || ! in_array($outcome, ['success', 'failure', 'denied'], true)
            || ! in_array($resourceType, self::RESOURCES, true)
            || ($actorId !== null && ($actorId < 1 || $system))
            || ($actorRole !== null && $actorId === null)
            || ($programId !== null && $programId < 1)
            || ! $this->validResourceId($resourceType, $resourceId)) {
            throw new InvalidArgumentException('Invalid security audit event.');
        }

        $id = (string) Str::ulid();
        DB::table('security_audit_events')->insert([
            'id' => $id,
            'action' => $action,
            'outcome' => $outcome,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'actor_type' => $system ? 'system' : ($actorId === null ? 'anonymous' : 'user'),
            'actor_id' => $actorId,
            'actor_role' => $actorRole?->value,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId === null ? null : (string) $resourceId,
            'program_id' => $programId,
            'source_ip' => $this->context->sourceIp,
            'request_id' => $this->context->requestId,
            'metadata' => json_encode((object) $this->safeMetadata($metadata), JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    private function validResourceId(string $type, int|string|null $id): bool
    {
        return $id === null || (is_int($id) && $id > 0)
            || ($type === 'applicant_export' && is_string($id) && Str::isUlid($id));
    }

    private function safeMetadata(array $metadata): array
    {
        $safe = [];
        foreach (['http_status', 'revision', 'previous_revision', 'artifact_part', 'affected_count'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_int($value) && $value >= 0 && ($key !== 'http_status' || ($value >= 100 && $value <= 599))) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
