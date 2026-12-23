<?php

namespace App\Services\Audit;

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AuditWriter
{
    private const ACTIONS = [
        'account_locked', 'account_dormant', 'account_restored',
        'login', 'logout', 'password_change', 'password_recovery', 'password_reset', 'activation_link', 'account_activation',
        'supervisor_created', 'supervisor_updated', 'supervisor_transferred', 'supervisor_deleted',
        'application_reused', 'answers_supplemented', 'application_assigned', 'screening_released', 'screening_accepted', 'screening_rejected', 'admission_accepted', 'admission_rejected',
        'interview_scheduled', 'interview_rescheduled', 'interview_cancelled', 'interview_result', 'enrollment_activated',
        'evaluation_submitted', 'reevaluation_accepted', 'reevaluation_rejected',
        'absence_created', 'absence_updated', 'absence_deleted', 'leave_approved', 'leave_rejected', 'leave_cancelled',
        'certificate_batch_reserved',
        'authorize', 'scoped_lookup', 'view', 'download', 'create', 'update', 'delete', 'decide', 'assign',
    ];

    private const RESOURCES = [
        'account', 'application', 'attachment', 'certificate', 'applicant_export',
        'enrollment_placement', 'position_definition', 'program_position', 'position_applicants', 'allocation_run', 'allocation_lock', 'matching_recommendations', 'matching_suggestions', 'matching_terminology', 'matching_major_exception',
        'training_program', 'absence', 'leave_request', 'evaluation', 'reevaluation_request',
        'trainee', 'supervisor', 'interview', 'task', 'attendance_record',
        'certificate_batch', 'certificate_package', 'english_score_import', 'evidence', 'application_answers', 'api_route',
        'export_report', 'export_manifest', 'survey', 'notification', 'historical_record',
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
        $stored = DB::table('security_audit_events')->insert([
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

        if (! $stored) {
            throw new \RuntimeException('Security audit insert failed.');
        }

        return $id;
    }

    private function validResourceId(string $type, int|string|null $id): bool
    {
        return $id === null || (is_int($id) && $id > 0)
            || ($type === 'certificate_package' && is_string($id) && Str::isUuid($id))
            || (in_array($type, ['applicant_export', 'export_report', 'export_manifest'], true) && is_string($id) && Str::isUlid($id));
    }

    private function safeMetadata(array $metadata): array
    {
        $safe = [];
        foreach (['http_status', 'revision', 'previous_revision', 'artifact_id', 'artifact_part', 'affected_count'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_int($value) && $value >= 0 && ($key !== 'http_status' || ($value >= 100 && $value <= 599))) {
                $safe[$key] = $value;
            }
        }

        foreach (['department_id', 'previous_department_id', 'supervisor_id', 'application_id', 'account_id', 'evaluation_id'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_int($value) && $value > 0) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
