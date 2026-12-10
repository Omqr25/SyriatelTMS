<?php

namespace App\Services\Notification;

use App\Enums\SurveyStatus;
use App\Enums\UserRole;
use App\Enums\VacationRequestStatus;
use App\Models\Absence;
use App\Models\AllocationRun;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Notification;
use App\Models\Survey;
use App\Models\TrainingProgram;
use App\Models\VacationRequest;
use App\Services\Evaluation\EvaluationLifecycle;
use App\Services\Surveys\SurveyRoster;
use App\Services\Training\CurrentProgramRecords;

final class NotificationDestination
{
    private const EVENTS = [
        'interview_evaluated' => 'interview',
        'interview' => 'interview',
        'evaluation_completed' => 'evaluation',
        'reevaluation_completed' => 'evaluation',
        'reevaluation_request_created' => 'reevaluation_request',
        'vacation_request_decided' => 'vacation_request',
        'vacation_request_created' => 'vacation_request',
        'absence_recorded' => 'absence',
        'application_assigned' => 'application',
        'matching_allocation_completed' => 'allocation_run',
        'announcement' => 'announcement',
        'survey_published' => 'survey',
        'survey_reminder' => 'survey',
        'survey_closing_soon' => 'survey',
        'certificate_issued' => 'certificate',
        'training_program_archive_reminder' => 'training_program',
        'training_program_registration_reminder' => 'training_program',
    ];

    public static function link(Notification $notification, ?UserRole $role): ?string
    {
        if (! isset(self::EVENTS[$notification->type])) {
            return null;
        }

        return match (true) {
            $role === UserRole::TRAINING_TEAM && ! in_array($notification->type, ['reevaluation_request_created', 'interview'], true) => "/hr/notification/{$notification->id}",
            $role === UserRole::TRAINER && in_array($notification->type, ['vacation_request_created', 'reevaluation_request_created', 'application_assigned', 'interview'], true) => "/supervisor/notification/{$notification->id}",
            $role === UserRole::TRAINEE && $notification->type === 'vacation_request_decided' => "/trainee/notification/{$notification->id}",
            default => null,
        };
    }

    public function resolve(Notification $notification, UserRole $role): string
    {
        $fallback = match ($role) {
            UserRole::TRAINING_TEAM => '/hr/notification',
            UserRole::TRAINER => '/supervisor/notification',
            default => '/trainee/notification',
        };
        $kind = self::EVENTS[$notification->type] ?? null;
        $meta = $notification->metadata ?? [];
        $key = match ($kind) {
            'allocation_run' => 'run_id',
            default => $kind.'_id',
        };
        $id = $this->id($meta[$key] ?? (($meta['record_type'] ?? null) === $kind ? ($meta['record_id'] ?? null) : null));
        if ($kind === 'training_program') {
            $id ??= $this->id($meta['training_program_id'] ?? $meta['program_id'] ?? null);
        }
        if (! $id || ! self::link($notification, $role)) {
            return $fallback;
        }

        if ($role !== UserRole::TRAINING_TEAM) {
            // The destination pages load records through the existing role and ownership scopes.
            return match ($kind) {
                'reevaluation_request' => "/supervisor/evaluations?tab=reevaluation&request=$id",
                'application' => "/supervisor/assigned-requests?record=$id",
                'interview' => "/supervisor/interviews?record=$id",
                'vacation_request' => $role === UserRole::TRAINER
                    ? "/supervisor/attendance?tab=leave&request=$id"
                    : "/trainee/attendance?tab=leave&request=$id",
                default => $fallback,
            };
        }

        [$record, $programId, $tab, $view] = match ($kind) {
            'interview' => [($row = Interview::find($id)), $row?->application?->training_program_id, 'interviews', null],
            'evaluation' => [($row = Evaluation::find($id)), $row?->trainee?->application?->training_program_id, 'evaluations', null],
            'absence' => [($row = Absence::find($id)), $row?->trainee?->application?->training_program_id, 'attendance', 'absences'],
            'vacation_request' => [($row = VacationRequest::where('status', VacationRequestStatus::ACCEPTED)->find($id)), $row?->trainee?->application?->training_program_id, 'attendance', 'leave'],
            'application' => [($row = Application::find($id)), $row?->training_program_id, 'applicants', null],
            'announcement' => [($row = Announcement::find($id)), $row?->training_program_id, 'announcements', null],
            'survey' => [($row = Survey::find($id)), $row?->training_program_id, 'surveys', null],
            'certificate' => [($row = Certificate::find($id)), $row?->training_program_id, 'certificates', null],
            'allocation_run' => [($row = AllocationRun::find($id)), $row?->program_id, null, null],
            'training_program' => [($row = TrainingProgram::find($id)), $row?->id, 'overview', null],
        };
        $declared = $meta['training_program_id'] ?? $meta['program_id'] ?? null;
        if (! $record || ! $programId || ($declared !== null && $this->id($declared) !== (int) $programId)) {
            return $fallback;
        }
        $program = TrainingProgram::find($programId);
        if (! $program || $program->isDraft()) {
            return $fallback;
        }

        if ($kind === 'allocation_run') {
            return "/hr/applicants?tab=matching&training_program_id=$programId&run=$id";
        }

        $historical = ! $program->isVisible() || $program->hasEnded();
        $operational = $program->isVisible() && match ($kind) {
            'evaluation' => ! EvaluationLifecycle::historical($program)
                && $program->start_date->toDateString() <= EvaluationLifecycle::today()->toDateString(),
            'survey' => $record->status !== SurveyStatus::ARCHIVED
                && app(SurveyRoster::class)->denial($program, $record->include_completed_trainees) === null,
            'certificate', 'training_program' => true,
            default => CurrentProgramRecords::programs()->whereKey($programId)->exists(),
        };
        if ($operational) {
            return match ($kind) {
                'interview' => "/hr/admissions?tab=interviews&feedback=$id",
                'evaluation' => "/hr/trainees?tab=evaluations&record=$id",
                'absence', 'vacation_request' => "/hr/trainees?tab=attendance&trainee={$record->trainee_id}&record_type=".($kind === 'absence' ? 'absence' : 'leave')."&entry=$id",
                'application' => "/hr/applicants?tab=list&record=$id",
                'announcement' => "/hr/content?tab=announcements&record=$id",
                'survey' => "/hr/content?tab=surveys&survey=$id",
                'certificate' => $record->state->value === 'issued' && $historical
                    ? "/hr/historical-records/$programId?tab=certificates&record=$id"
                    : "/hr/certificates?tab=issuance&program=$programId&training_program_id=$programId",
                'training_program' => "/hr/training-programs",
            };
        }
        if ($historical) {
            return "/hr/historical-records/$programId?".http_build_query([
                'tab' => $tab, 'view' => $view, 'record' => $tab === 'overview' ? null : $id,
            ]);
        }

        return $fallback;
    }

    private function id(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }
}
