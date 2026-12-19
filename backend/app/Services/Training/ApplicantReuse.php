<?php

namespace App\Services\Training;

use App\Enums\ApplicationStatus as Status;
use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Exceptions\ErrorException;
use App\Http\Requests\Training\StoreApplicationRequest;
use App\Models\ApplicantIdentity;
use App\Models\Application;
use App\Models\Interview;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ApplicantReuse
{
    private const UNDECIDED = [Status::PENDING, Status::ASSIGNED, Status::QUALIFIED, Status::FOR_INTERVIEW];

    public function __construct(private ProgramLifecycleGuard $lifecycle) {}

    private static function positiveInterview(): Builder
    {
        return Interview::query()->whereNull('cancelled_at')
            ->where('id', DB::table('interviews as latest')->selectRaw('MAX(latest.id)')
                ->whereColumn('latest.application_id', 'interviews.application_id')->whereNull('latest.cancelled_at'))
            ->where('time', '<=', now())->whereBetween('evaluation', [0, 100])
            ->where('evaluation_feedback->recommendation', 'accepted');
    }

    public function candidates(TrainingProgram $destination): Builder
    {
        $this->lifecycle->ensureAllowed($destination, TrainingProgramOperation::Apply);
        $today = today(TrainingProgram::TIMEZONE)->toDateString();
        $date = today()->toImmutable();

        return Application::query()
            ->where('training_program_id', '!=', $destination->id)
            ->where('commitment', true)->where('previous_training', false)
            ->whereHas('applicantIdentity', function (Builder $identity) use ($destination, $date) {
                $identity->where('birth_date', '>=', $date->subYearsNoOverflow(StoreApplicationRequest::MAXIMUM_AGE)->toDateString())
                    ->where('birth_date', '<', $date->subYears(StoreApplicationRequest::MINIMUM_AGE)->toDateString())
                    ->whereBetween('gpa', [0, 100])
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('users')
                        ->whereRaw('LOWER(TRIM(users.email)) = LOWER(TRIM(applicant_identities.email))'))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('applications as dest')
                        ->where('dest.training_program_id', $destination->id)
                        ->where(fn ($contact) => $contact->whereRaw('LOWER(TRIM(dest.email)) = LOWER(TRIM(applicant_identities.email))')
                            ->orWhereColumn('dest.phone_number', 'applicant_identities.phone_number')));
                foreach (['cv', 'national_id', 'personal_photo', 'academic_qualification'] as $path) {
                    $identity->where($path, '<>', '');
                }
            })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('application_reassignments')
                ->whereColumn('application_reassignments.applicant_identity_id', 'applications.applicant_identity_id'))
            ->where('applications.id', DB::table('applications as recent')->select('recent.id')
                ->whereColumn('recent.applicant_identity_id', 'applications.applicant_identity_id')
                ->orderByDesc('recent.created_at')->orderByDesc('recent.id')->limit(1))
            // Recruitment can continue until training ends. Check every intake, including archived records.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('applications as history')
                ->join('training_programs as cycle', 'cycle.id', '=', 'history.training_program_id')
                ->whereColumn('history.applicant_identity_id', 'applications.applicant_identity_id')
                ->where(fn ($conflict) => $conflict
                    ->whereNotIn('history.status', [...self::UNDECIDED, Status::INTERVIEWED])
                    ->orWhere('history.previous_training', true)
                    ->orWhereNotNull('cycle.drafted_at')
                    ->orWhere(fn ($live) => $live->whereNull('cycle.completed_on')->where('cycle.end_date', '>=', $today))
                    ->orWhereDate('cycle.completed_on', '>', $today)
                    ->orWhereExists(fn ($enrollment) => $enrollment->selectRaw('1')->from('trainees')
                        ->whereColumn('trainees.application_id', 'history.id'))
                    ->orWhereExists(fn ($negative) => $negative->selectRaw('1')->from('interviews')
                        ->whereColumn('interviews.application_id', 'history.id')->whereNull('cancelled_at')
                        ->where('evaluation_feedback->recommendation', 'not_accepted'))))
            ->where(fn (Builder $eligible) => $eligible
                ->where(fn (Builder $pending) => $pending->whereIn('status', self::UNDECIDED)
                    ->whereDoesntHave('interviews', fn ($q) => $q->whereNull('cancelled_at')
                        ->where(fn ($complete) => $complete->whereNotNull('evaluation')->orWhereNotNull('evaluation_feedback'))))
                ->orWhere(fn (Builder $interviewed) => $interviewed->where('status', Status::INTERVIEWED)
                    ->whereExists(self::positiveInterview()->selectRaw('1')->whereColumn('application_id', 'applications.id'))));
    }

    public function create(int $sourceId, int $destinationId): Application
    {
        $owner = Application::findOrFail($sourceId, ['applicant_identity_id', 'training_program_id']);

        return DB::transaction(function () use ($owner, $sourceId, $destinationId) {
            $destination = TrainingProgram::lockForUpdate()->findOrFail($destinationId);
            $this->lifecycle->lock($owner->training_program_id);
            $identity = ApplicantIdentity::lockForUpdate()->findOrFail($owner->applicant_identity_id);
            // Take current reads before the first consistent read under MySQL REPEATABLE READ.
            $ids = $identity->applications()->orderBy('id')->lockForUpdate()->pluck('id');
            Interview::whereIn('application_id', $ids)->lockForUpdate()->pluck('id');
            $source = $this->candidates($destination)->where('applicant_identity_id', $identity->id)->find($sourceId);
            if (! $source) {
                throw new ErrorException(__('reuse.ineligible'), 409);
            }
            $interview = $source->status === Status::INTERVIEWED
                ? self::positiveInterview()->where('application_id', $sourceId)->sole() : null;

            $destination->registration_has_opened = true;
            $destination->save();
            $target = Application::create($identity->snapshot() + [
                'applicant_identity_id' => $identity->id,
                'training_program_id' => $destination->id,
                'application_form_id' => $destination->publishedApplicationForm()->value('id'),
                'english_test_score' => $source->english_test_score,
                'commitment' => null,
                'previous_training' => $source->previous_training,
                'status' => $interview ? Status::INTERVIEWED : Status::PENDING,
            ]);
            $target->reassignment()->create([
                'applicant_identity_id' => $identity->id,
                'source_application_id' => $source->id,
                'recognized_interview_id' => $interview?->id,
                'created_by' => auth('api')->id(),
            ]);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'application_reused', 'application',
                $target->id, $destination->id, ['application_id' => $source->id]);
            ApplicationService::queueCv($target);

            return $target;
        }, 3);
    }

    public static function recognizedSupervisor(Application $target, ?int $trainerId, bool $activating): ?Trainer
    {
        $link = $target->reassignment()->lockForUpdate()->first();
        if (! $link?->recognized_interview_id) {
            if ($trainerId !== null) {
                throw new ErrorException(__('reuse.ineligible'), 409);
            }

            return null;
        }

        $source = Application::where('applicant_identity_id', $target->applicant_identity_id)
            ->where('status', Status::INTERVIEWED)->lockForUpdate()->find($link->source_application_id);
        if (! $source || ! self::positiveInterview()->where('application_id', $source->id)
            ->whereKey($link->recognized_interview_id)->lockForUpdate()->first()) {
            throw new ErrorException(__('reuse.ineligible'), 409);
        }

        $trainer = Trainer::current()->has('department')->whereHas('user.roles', fn ($q) => $q->where('role', UserRole::TRAINER))
            ->lockForUpdate()->find($activating ? $link->training_supervisor_id : $trainerId);
        if (! $trainer) {
            throw new ErrorException(__('reuse.supervisor'), 409);
        }
        if (! $activating) {
            $link->update(['training_supervisor_id' => $trainer->id]);
        }

        return $trainer;
    }
}
