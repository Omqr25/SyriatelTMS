<?php

namespace App\Services\Training;

use App\Services\Audit\SecurityAudit;
use App\Enums\ApplicationAttachmentTypes;
use App\Enums\ApplicationStatus;
use App\Enums\TrainingProgramOperation;
use App\Exceptions\ProgramLifecycleConflict;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Jobs\IngestApplicationCvJob;
use App\Jobs\SendAccountCreatedEmailJob;
use App\Services\Auth\PasswordLink;
use App\Jobs\SendInterviewEmailJob;
use App\Mail\ApplicationDecisionMail;
use App\Models\Application;
use App\Models\ApplicationAssign;
use App\Models\Interview;
use App\Models\FormQuestion;
use App\Models\Role;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\File\FileStorageService;
use App\Services\MatchingServiceClient;
use App\Services\Notification\InboxPublisher;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ApplicationService
{
    private const RESOURCE_RELATIONS = [
        'assigns.trainer.user.roles',
        'assigns.trainer.department',
    ];

    private function lockedApplication(int $id): Application
    {
        $programId = Application::whereKey($id)->value('training_program_id');
        $program = $programId ? $this->lifecycle->lock($programId) : null;
        $application = Application::lockForUpdate()->find($id);
        if (! $application) {
            throw new ErrorException(
                __('application.not_found'),
                ApiCode::NOT_FOUND,
            );
        }

        if (! $program || (int) $application->training_program_id !== (int) $program->id) {
            throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
        }

        return $application->setRelation('trainingProgram', $program);
    }

    private function ensureRecruitmentOpen(Application $application): void
    {
        $this->lifecycle->ensureAllowed($application->trainingProgram, TrainingProgramOperation::Recruit);
    }

    /**
     * Create a new class instance.
     */
    public function __construct(
        protected FileStorageService $fileStorageService,
        protected TrainingProgramService $trainingProgramService,
        protected InboxPublisher $inbox,
        protected ApplicationAnswerService $applicationAnswers,
        protected ProgramLifecycleGuard $lifecycle,
    ) {
        //
    }

    public function create(array $data, string $sessionToken): Application
    {
        $formId = isset($data['application_form_id']) ? (int) $data['application_form_id'] : null;
        $answers = $data['answers'] ?? [];
        unset($data['application_form_id'], $data['answers']);

        $directory = 'applications/'.Str::uuid();
        $paths = [];
        $commitAttempted = false;

        try {
            foreach ([
                'cv' => 'cv',
                'national_id' => 'national-id',
                'academic_qualification' => 'qualifications',
                'personal_photo' => 'photo',
            ] as $field => $subdirectory) {
                $paths[$field] = isset($data[$field])
                    ? $this->fileStorageService->store($data[$field], "$directory/$subdirectory")
                    : null;
                if ($paths[$field] === '') {
                    throw new ErrorException(__('application_upload.server'));
                }
            }

            $application = DB::transaction(function () use ($data, $formId, $answers, $paths, &$commitAttempted, $sessionToken) {
                GuestApplicationSession::consume($sessionToken);
                $program = TrainingProgram::lockForUpdate()->findOrFail($data['training_program_id']);
                if ($denial = $this->lifecycle->denial($program, TrainingProgramOperation::Apply)) {
                    // Older guest clients use this reason to refresh a closed intake form.
                    throw new ProgramLifecycleConflict($denial, 'registration_closed');
                }
                // Another request may have passed validation before this intake was locked.
                $duplicate = Application::where('training_program_id', $program->id)
                    ->where(fn (Builder $query) => $query->whereRaw('LOWER(email) = ?', [$data['email']])
                        ->orWhere('phone_number', $data['phone_number']))
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['contact' => __('messages.duplicate_contact')]);
                }

                $form = $this->applicationAnswers->resolveForm($program, $formId, $answers);
                $values = $form ? $this->applicationAnswers->validate($form, $answers) : [];

                $program->registration_has_opened = true;
                $program->save();

                $application = Application::create(array_replace($data, $paths, [
                    'status' => ApplicationStatus::PENDING,
                    'application_form_id' => $form?->id,
                ]));
                $this->applicationAnswers->save($application, $values);

                self::queueCv($application);
                $commitAttempted = true;

                return $application;
            });
        } catch (Throwable $error) {
            // An unacknowledged commit may still succeed. Keep its files for reconciliation.
            if (! $commitAttempted) {
                try {
                    $this->fileStorageService->discardUncommittedApplication($directory);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }

            if ($error instanceof UniqueConstraintViolationException && str_contains($error->getSql(), 'applicant_identities')) {
                throw ValidationException::withMessages(['national_id_number' => __('validation.unique', ['attribute' => 'national ID'])]);
            }

            throw $error;
        }

        return $application->fresh();
    }

    public static function queueCv(Application $application): void
    {
        if ($application->cv && MatchingServiceClient::configured()) {
            $applicationId = $application->id;
            DB::afterCommit(static function () use ($applicationId): void {
                try {
                    Bus::dispatch(new IngestApplicationCvJob($applicationId));
                } catch (Throwable $error) {
                    Log::warning('Could not queue CV ingestion for a committed application.', [
                        'application_id' => $applicationId,
                        'exception' => $error::class,
                    ]);
                }
            });
        }
    }

    public function delete(int $application_id): void
    {
        DB::transaction(function () use ($application_id) {
            $application = $this->lockedApplication($application_id);
            $this->ensureRecruitmentOpen($application);
            if ($application->interviews()->exists() || $application->reassignment()->exists()) {
                throw new ErrorException(__('application.delete_error'), ApiCode::BAD_REQUEST);
            }

            $application->delete();
        }, 3);
    }

    public function find(int $application_id): Application
    {
        $application = Application::find($application_id);
        if (! $application) {
            throw new ErrorException(
                __('application.not_found'),
                ApiCode::NOT_FOUND,
            );
        }

        ProgramWorkspace::verifyOwner((int) $application->training_program_id);

        return $application->load(self::RESOURCE_RELATIONS);
    }

    public function supplement(int $id, array $answers, string $source): void
    {
        DB::transaction(function () use ($id, $answers, $source) {
            $application = $this->lockedApplication($id);
            $this->ensureRecruitmentOpen($application);
            if (! $application->reassignment()->exists() || ! $application->application_form_id
                || in_array($application->status, [ApplicationStatus::REJECTED, ApplicationStatus::FIRED, ApplicationStatus::COMPLETED], true)) {
                throw new ErrorException(__('reuse.ineligible'), 409);
            }
            $form = $this->applicationAnswers->resolveForm($application->trainingProgram, $application->application_form_id, $answers);
            $values = $this->applicationAnswers->validate($form, $answers, partial: true);
            if (count($values) !== count($answers)) {
                throw ValidationException::withMessages(['answers' => __('reuse.empty')]);
            }
            if ($application->answers()->whereIn('form_question_id', array_keys($values))->lockForUpdate()->first()) {
                throw new ErrorException(__('reuse.answered'), 409);
            }

            $this->applicationAnswers->save($application, $values, $source);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'answers_supplemented', 'application_answers',
                $id, $application->training_program_id, ['affected_count' => count($values)]);
        }, 3);
    }

    public function findAll(Request $request, bool $current = false)
    {
        $program = $current ? null : ProgramWorkspace::selected();
        $historical = $program && ($program->hasEnded() || ! $program->isVisible());
        $query = Application::query()
            ->addSelect(['missing_questions_count' => FormQuestion::selectRaw('count(*)')
                ->whereColumn('form_questions.application_form_id', 'applications.application_form_id')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('application_reassignments')
                    ->whereColumn('target_application_id', 'applications.id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('application_answers')
                    ->whereColumn('application_answers.form_question_id', 'form_questions.id')
                    ->whereColumn('application_answers.application_id', 'applications.id'))])
            ->when($current, fn ($query) => $query->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id')))
            ->when($program, fn ($query) => $query->where('training_program_id', $program->id))
            ->when(! $historical, fn ($query) => $query->whereNotIn('status', [
                ApplicationStatus::FIRED->value,
                ApplicationStatus::REJECTED->value,
                ApplicationStatus::COMPLETED->value,
            ])->where(fn ($available) => $available->where('commitment', true)
                ->when($current, fn ($query) => $query->orWhere('commitment', false))
                ->orWhere(fn ($reused) => $reused->whereNull('commitment')->has('reassignment')))
                ->where('previous_training', false));

        return $this->paginateApplicants($request, $query);
    }

    public function paginateApplicants(Request $request, Builder $query)
    {
        $options = $request->validate([
            'gpa_eligibility' => ['sometimes', 'required', 'string', Rule::in(['eligible', 'not_eligible'])],
            'english_eligibility' => ['sometimes', 'required', 'string', Rule::in(['eligible', 'not_eligible', 'pending'])],
            'sort_by' => ['sometimes', 'required', 'string', Rule::in(['name', 'email', 'gpa', 'english_test_score', 'status'])],
            'sort_direction' => ['sometimes', 'required', 'string', Rule::in(['asc', 'desc'])],
        ]);

        $query->filter($request->query());
        $direction = $options['sort_direction'] ?? 'asc';
        switch ($options['sort_by'] ?? null) {
            case 'name':
                $query->orderBy('full_name', $direction);
                break;
            case 'email':
                $query->orderBy('email', $direction);
                break;
            case 'gpa':
                $query->orderByRaw('CASE WHEN gpa IS NULL THEN 1 ELSE 0 END')->orderBy('gpa', $direction);
                break;
            case 'english_test_score':
                $query->orderByRaw('CASE WHEN english_test_score IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('english_test_score', $direction);
                break;
            case 'status':
                $workflow = [
                    ApplicationStatus::PENDING, ApplicationStatus::ASSIGNED, ApplicationStatus::QUALIFIED,
                    ApplicationStatus::FOR_INTERVIEW, ApplicationStatus::INTERVIEWED, ApplicationStatus::ACCEPTED,
                    ApplicationStatus::ACTIVE, ApplicationStatus::COMPLETED, ApplicationStatus::REJECTED,
                    ApplicationStatus::FIRED,
                ];
                $cases = implode(' ', array_map(fn ($rank) => "WHEN ? THEN $rank", array_keys($workflow)));
                $query->orderByRaw("CASE status $cases ELSE 99 END $direction", array_column($workflow, 'value'));
                break;
            default:
                $query->orderByDesc('created_at');
        }

        return $query
            ->orderByDesc('id')
            ->paginate(
                perPage: min(100, max(1, (int) $request->input('limit', 10))),
                page: $request->input('page', 1),
            );
    }

    private function recruitmentProgramIds(bool $current): Builder|array
    {
        if ($current) {
            return CurrentProgramRecords::programs()->select('id');
        }

        $program = ProgramWorkspace::selected() ?? $this->trainingProgramService->upcomingTrainingProgram();

        return $program ? [$program->id] : [];
    }

    public function assignedAndQualifiedApplications(bool $current = false)
    {
        return Application::with([
            'latestAssignment.trainer.user.roles',
            'latestAssignment.trainer.department',
        ])
            ->whereIn('training_program_id', $this->recruitmentProgramIds($current))
            ->whereIn('status', [
                ApplicationStatus::ASSIGNED,
                ApplicationStatus::QUALIFIED,
            ])
            ->orderByDesc('created_at')
            ->get();
        //        return Application::where('status',ApplicationStatus::ASSIGNED)->orderByDesc('created_at')
        //            ->orWhere('status',ApplicationStatus::QUALIFIED)->get();
    }

    public function interviewApplications(bool $current = false)
    {
        return Application::with([
            'latestInterview',
            'latestAssignment.trainer.user.roles',
            'latestAssignment.trainer.department',
        ])
            ->whereIn('applications.training_program_id', $this->recruitmentProgramIds($current))
            ->whereIn('applications.status', [
                ApplicationStatus::FOR_INTERVIEW,
                ApplicationStatus::INTERVIEWED,
                ApplicationStatus::ACCEPTED,
            ])
            ->join(
                'interviews',
                'applications.id',
                '=',
                'interviews.application_id',
            )
            ->whereNull('interviews.cancelled_at')
            ->where('interviews.id', Interview::query()->selectRaw('MAX(id)')
                ->whereColumn('application_id', 'applications.id'))
            ->select('applications.*')
            ->orderByRaw('CASE WHEN interviews.time >= ? THEN 0 ELSE 1 END', [
                now(),
            ])
            ->orderBy('interviews.time', 'asc')
            ->get();
        //        return Application::where('status',ApplicationStatus::FOR_INTERVIEW)
        //            ->orWhere('status',ApplicationStatus::INTERVIEWED)
        //            ->orWhere('status',ApplicationStatus::ACCEPTED)
        //            ->join('interviews', 'applications.id', '=', 'interviews.application_id')
        //            ->select('applications.*')
        //            ->orderByRaw(" CASE WHEN interviews.time >= ? THEN 0 ELSE 1 END ", [now()])
        //            ->orderBy('interviews.time', 'asc')
        //            ->get();
        //            ->orderBy('interviews.id', 'asc')
        //            ->get();
    }

    public function downloadApplicationAttachment(int $application_id, ApplicationAttachmentTypes $type, bool $asJson)
    {
        $application = $this->find($application_id);

        Gate::forUser(auth('api')->user())->authorize('downloadAttachment', $application);

        $response = $this->fileStorageService->downloadApplicationAttachment(
            $application,
            $type,
            $asJson,
        );
        app(SecurityAudit::class)->access('download', 'attachment', $application->id, $application->training_program_id);

        return $response;
    }

    public function assignApplication(int $application_id, int $trainer_id)
    {
        return DB::transaction(function () use ($application_id, $trainer_id) {
            $application = $this->lockedApplication($application_id);
            $this->ensureRecruitmentOpen($application);
            if ($application->status !== ApplicationStatus::PENDING) {
                throw new ErrorException(
                    __('application.assign_error'),
                    ApiCode::BAD_REQUEST,
                );
            }

            Trainer::current()->lockForUpdate()->findOrFail($trainer_id);
            // A rejected application returns to pending and retains its prior assignments.
            if ($application->assigns()->where('trainer_id', $trainer_id)->exists()) {
                throw new ErrorException(__('application.duplicate_assignment'), 409);
            }

            $application->update([
                'status' => ApplicationStatus::ASSIGNED,
            ]);
            $assignment = ApplicationAssign::create([
                'application_id' => $application_id,
                'trainer_id' => $trainer_id,
                'status' => ApplicationStatus::ASSIGNED,
            ]);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'application_assigned', 'application',
                $application->id, $application->training_program_id, ['supervisor_id' => $trainer_id]);
            $this->inbox->publish(
                auth('api')->user(), [$assignment->trainer->user_id], 'application_assigned', (string) $assignment->id,
                'New application assignment', 'The training team assigned you an application to review.',
                ['application_id' => $application->id],
            );

            return $application->load(self::RESOURCE_RELATIONS);
        });
    }

    public function trainerAcceptOrRejectApplicant(
        int $application_id,
        ApplicationStatus $type,
    ) {
        return DB::transaction(function () use ($application_id, $type) {
            $application = $this->lockedApplication($application_id);
            Gate::forUser(auth('api')->user())->authorize(
                'acceptOrReject',
                $application,
            );
            $this->ensureRecruitmentOpen($application);
            if (
                ! in_array(
                    $type,
                    [ApplicationStatus::ACCEPTED, ApplicationStatus::REJECTED],
                    true,
                ) ||
                $application->status !== ApplicationStatus::ASSIGNED
            ) {
                throw new ErrorException(
                    __('application.accept_reject_error'),
                    ApiCode::BAD_REQUEST,
                );
            }
            $application->update([
                'status' => $type == ApplicationStatus::ACCEPTED
                        ? ApplicationStatus::QUALIFIED
                        : ApplicationStatus::PENDING,
            ]);

            app(SecurityAudit::class)->mutation(UserRole::TRAINER,
                $type === ApplicationStatus::ACCEPTED ? 'screening_accepted' : 'screening_rejected',
                'application', $application->id, $application->training_program_id);
            return $application;
        });
    }

    public function scheduleInterview(int $application_id, array $data)
    {
        return DB::transaction(function () use ($application_id, $data) {
            $application = $this->lockedApplication($application_id);
            $this->ensureRecruitmentOpen($application);
            if ($application->status !== ApplicationStatus::QUALIFIED) {
                throw new ErrorException(
                    __('application.invalidStatusForInterviewQualified'),
                    ApiCode::BAD_REQUEST,
                );
            }

            // Only the current assignment may receive the interview, not an arbitrary
            // trainer or a trainer from a previous assignment.
            // Lock the assignment row so InnoDB does not open a stale snapshot before
            // serializing on the supervisor lock.
            $assignment = $application->assigns()->latest('id')->lockForUpdate()->first();
            if (! $assignment || (int) $assignment->trainer_id !== (int) $data['trainer_id']) {
                throw new ErrorException(
                    __('application.application_not_assigned_to_trainer'),
                    ApiCode::BAD_REQUEST,
                );
            }

            // Serialize appointments for this supervisor before checking conflicts.
            $supervisor = Trainer::current()->lockForUpdate()->findOrFail($data['trainer_id']);
            $interview_time = Carbon::parse($data['time'])->setTimezone(config('app.timezone'));
            $duration = (int) ($data['duration_minutes'] ?? Interview::DEFAULT_DURATION_MINUTES);
            $this->ensureInterviewSlotIsFree($supervisor->id, $interview_time, $duration);

            $interview = Interview::create([
                'application_id' => $application_id,
                'trainer_id' => $data['trainer_id'],
                'time' => $interview_time,
                'duration_minutes' => $duration,
                'end_time' => $interview_time->copy()->addMinutes($duration),
                'location' => $data['location'],
                'latitude' => isset($data['latitude']) ? round((float) $data['latitude'], 7) : null,
                'longitude' => isset($data['longitude']) ? round((float) $data['longitude'], 7) : null,
            ]);

            $application->update([
                'status' => ApplicationStatus::FOR_INTERVIEW,
            ]);

            $this->auditInterview($application, $interview, 'interview_scheduled', UserRole::TRAINING_TEAM);
            $this->queueInterviewEmails($application, $interview);
            $trainer = $supervisor->user;

            $this->inbox->publish(
                auth('api')->user(), [$trainer->id], 'interview', (string) $interview->id,
                'New interview', 'The training team scheduled an interview for you.',
                ['interview_id' => $interview->id, 'application_id' => $application_id],
            );

            return $interview->load(['trainer.user.roles', 'trainer.department', 'application']);
        }, 3);
    }

    public function rescheduleInterview(int $applicationId, int $interviewId, array $data): Interview
    {
        return DB::transaction(function () use ($applicationId, $interviewId, $data) {
            $application = $this->lockedApplication($applicationId);
            $this->ensureRecruitmentOpen($application);
            $supervisor = Trainer::current()->lockForUpdate()->findOrFail($data['trainer_id']);
            $interview = $application->interviews()->latest('id')->lockForUpdate()->first();
            if ($application->status !== ApplicationStatus::FOR_INTERVIEW || $interview?->id !== $interviewId || $interview->evaluation !== null) {
                throw new ErrorException(__('interview.cannot_reschedule'), ApiCode::BAD_REQUEST);
            }
            if ((int) $data['trainer_id'] !== (int) $interview->trainer_id) {
                throw new ErrorException(__('application.application_not_assigned_to_trainer'), ApiCode::BAD_REQUEST);
            }
            if ((int) $data['schedule_version'] !== $interview->scheduleVersion()) {
                throw new ErrorException(__('interview.schedule_changed'), 409);
            }

            $start = Carbon::parse($data['time'])->setTimezone(config('app.timezone'));
            if ($start->lte(now())) {
                throw new ErrorException(__('interview.scheduling_future'), ApiCode::BAD_REQUEST);
            }
            $duration = (int) $data['duration_minutes'];
            $latitude = array_key_exists('latitude', $data)
                ? ($data['latitude'] !== null ? round((float) $data['latitude'], 7) : null)
                : $interview->latitude;
            $longitude = array_key_exists('longitude', $data)
                ? ($data['longitude'] !== null ? round((float) $data['longitude'], 7) : null)
                : $interview->longitude;
            $sameLatitude = $interview->latitude === null
                ? $latitude === null
                : ($latitude !== null && round((float) $interview->latitude, 7) === $latitude);
            $sameLongitude = $interview->longitude === null
                ? $longitude === null
                : ($longitude !== null && round((float) $interview->longitude, 7) === $longitude);

            if (
                $interview->time->eq($start)
                && $interview->durationMinutes() === $duration
                && $interview->location === $data['location']
                && $sameLatitude
                && $sameLongitude
            ) {
                return $interview->setRelation('application', $application)->load(['trainer.user.roles', 'trainer.department']);
            }

            $this->ensureInterviewSlotIsFree($supervisor->id, $start, $duration, $interview->id);
            $interview->update([
                'time' => $start,
                'duration_minutes' => $duration,
                'end_time' => $start->copy()->addMinutes($duration),
                'location' => $data['location'],
                'latitude' => $latitude,
                'longitude' => $longitude,
                'schedule_version' => $interview->scheduleVersion() + 1,
            ]);

            $this->auditInterview($application, $interview, 'interview_rescheduled', UserRole::TRAINING_TEAM);
            $this->queueInterviewEmails($application, $interview, rescheduled: true);
            $this->inbox->publish(
                auth('api')->user(), [$supervisor->user_id], 'interview', $interview->id.':'.$interview->scheduleVersion(),
                __('interview.rescheduled_title'), __('interview.rescheduled_notice'),
                ['interview_id' => $interview->id, 'application_id' => $applicationId],
            );

            return $interview->setRelation('application', $application)->load(['trainer.user.roles', 'trainer.department']);
        }, 3);
    }

    public function cancelInterview(int $applicationId, int $interviewId, int $version): void
    {
        DB::transaction(function () use ($applicationId, $interviewId, $version) {
            $application = $this->lockedApplication($applicationId);
            $this->ensureRecruitmentOpen($application);
            $trainerId = $application->interviews()->whereKey($interviewId)->value('trainer_id');
            if ($trainerId === null) {
                throw new ErrorException(__('application.interviewNotFound'), ApiCode::NOT_FOUND);
            }

            $supervisor = Trainer::lockForUpdate()->findOrFail($trainerId);
            $interview = $application->interviews()->latest('id')->lockForUpdate()->first();
            if ($application->status !== ApplicationStatus::FOR_INTERVIEW || $interview?->id !== $interviewId
                || $interview->cancelled_at !== null || $interview->evaluation !== null) {
                throw new ErrorException(__('interview.cannot_cancel'), ApiCode::BAD_REQUEST);
            }
            if ($interview->scheduleVersion() !== $version) {
                throw new ErrorException(__('interview.schedule_changed'), 409);
            }

            $interview->update(['cancelled_at' => now(), 'schedule_version' => $version + 1]);
            $application->update(['status' => ApplicationStatus::QUALIFIED]);
            $this->auditInterview($application, $interview, 'interview_cancelled', UserRole::TRAINING_TEAM);
            $this->queueInterviewEmails($application, $interview, cancelled: true);
            $this->inbox->publish(
                auth('api')->user(), [$supervisor->user_id], 'interview', $interview->id.':'.$interview->scheduleVersion(),
                __('interview.cancelled_title'),
                __('interview.cancelled_notice', ['name' => $application->full_name, 'time' => $interview->time->format('Y-m-d H:i')]),
                ['interview_id' => $interview->id, 'application_id' => $applicationId],
            );
        }, 3);
    }

    private function auditInterview(Application $application, Interview $interview, string $action, UserRole $role): void
    {
        app(SecurityAudit::class)->mutation($role, $action, 'interview', $interview->id, $application->training_program_id, [
            'application_id' => $application->id,
            'supervisor_id' => $interview->trainer_id,
            'revision' => $interview->scheduleVersion(),
        ]);
    }

    private function ensureInterviewSlotIsFree(int $trainerId, Carbon $start, int $duration, ?int $exceptId = null): void
    {
        if (! $start->isFuture()) {
            throw new ErrorException(__('interview.scheduling_future'), ApiCode::BAD_REQUEST);
        }

        $end = $start->copy()->addMinutes(max(60, $duration));
        $pending_interviews = Interview::where('trainer_id', $trainerId)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->whereNull('evaluation')
            ->whereNull('cancelled_at')
            ->whereRelation('application', 'status', '!=', ApplicationStatus::REJECTED->value)
            ->where('time', '>', $start->copy()->subMinutes(Interview::MAX_DURATION_MINUTES))
            ->where('time', '<', $end)
            ->lockForUpdate()
            ->get(['id', 'time', 'duration_minutes']);

        $has_conflict = $pending_interviews->contains(
            fn (Interview $interview) => $interview->time->addMinutes(max(60, $interview->durationMinutes()))->gt($start),
        );

        if ($has_conflict) {
            throw new ErrorException(
                __('application.trainerInterviewTimeConflict'),
                ApiCode::BAD_REQUEST,
            );
        }
    }

    private function queueInterviewEmails(Application $application, Interview $interview, bool $rescheduled = false, bool $cancelled = false): void
    {
        // Each recipient retries independently: supervisor mail failure cannot
        // prevent the applicant from receiving their appointment details.
        DB::afterCommit(static function () use ($application, $interview, $rescheduled, $cancelled): void {
            foreach (($cancelled ? ['applicant'] : ['applicant', 'supervisor']) as $recipient) {
                try {
                    Bus::dispatch(new SendInterviewEmailJob($application, $interview, $recipient, $rescheduled, $cancelled));
                } catch (Throwable $error) {
                    Log::warning('Could not queue interview email.', [
                        'application_id' => $application->id,
                        'interview_id' => $interview->id,
                        'recipient' => $recipient,
                        'exception' => $error::class,
                    ]);
                }
            }
        });
    }

    public function setInterviewResult(int $interview_id, array $data)
    {
        return DB::transaction(function () use ($interview_id, $data) {
            $interview = Interview::find($interview_id);
            if (! $interview) {
                throw new ErrorException(
                    __('application.interviewNotFound'),
                    ApiCode::NOT_FOUND,
                );
            }

            $user = auth('api')->user();

            Gate::forUser($user)->authorize('setResult', $interview);
            $application = $this->lockedApplication($interview->application_id);
            $this->ensureRecruitmentOpen($application);
            $latest = $application->interviews()->latest('id')->lockForUpdate()->first();
            if ($application->status !== ApplicationStatus::FOR_INTERVIEW || $latest?->id !== $interview->id || $latest->cancelled_at !== null) {
                throw new ErrorException(
                    __('application.invalidStatusForResult'),
                    ApiCode::BAD_REQUEST,
                );
            }
            $interview = $latest;
            if ($interview->time->isFuture()) {
                throw new ErrorException(
                    __('interview.not_started'),
                    ApiCode::BAD_REQUEST,
                    ['reason' => 'interview_not_started'],
                );
            }

            $trainer = $interview->trainer()->lockForUpdate()->firstOrFail();
            $feedback = $data['feedback'];
            if (blank($trainer->job_title)) {
                if (blank($feedback['interviewer_position'] ?? null)) {
                    throw ValidationException::withMessages([
                        'feedback.interviewer_position' => __('validation.required', [
                            'attribute' => __('interview.attributes')['feedback.interviewer_position'],
                        ]),
                    ]);
                }
                $trainer->job_title = $feedback['interviewer_position'];
                $trainer->save();
            }
            $interview->setRelation('application', $application)->setRelation('trainer', $trainer->load(['user.roles', 'department']));
            $feedback['interviewer_position'] = $trainer->job_title;
            $feedback['tour_all_units'] = $feedback['recommendation'] === 'accepted' && ($feedback['tour_all_units'] ?? false);
            $feedback['hosting_entities'] = $feedback['recommendation'] === 'accepted' && ! $feedback['tour_all_units']
                ? ($feedback['hosting_entities'] ?? []) : [];
            $interview->update([
                'evaluation' => $data['evaluation'],
                'evaluation_feedback' => $interview->evaluationContext() + $feedback,
            ]);

            $application->update([
                'status' => ApplicationStatus::INTERVIEWED,
            ]);

            $this->auditInterview($application, $interview, 'interview_result', UserRole::TRAINER);
            $hr = User::where('status', UserStatus::ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('role', UserRole::TRAINING_TEAM))->pluck('id');
            if ($hr->isNotEmpty()) {
                $this->inbox->publish(
                    $user, $hr, 'interview_evaluated', (string) $interview->id,
                    __('interview.notification_title'), __('interview.notification_description'),
                    ['training_program_id' => $application->training_program_id, 'interview_id' => $interview->id],
                );
            }

            return $interview;
        });
    }

    public function acceptOrRejectApplicant(
        int $application_id,
        ApplicationStatus $type,
        ?int $trainingSupervisorId = null,
    ) {
        return DB::transaction(function () use ($application_id, $type, $trainingSupervisorId) {
            $application = $this->lockedApplication($application_id);
            $this->ensureRecruitmentOpen($application);
            if (
                ! in_array(
                    $type,
                    [ApplicationStatus::ACCEPTED, ApplicationStatus::REJECTED],
                    true,
                ) ||
                ($type === ApplicationStatus::ACCEPTED &&
                    $application->status !== ApplicationStatus::INTERVIEWED) ||
                in_array(
                    $application->status,
                    [
                        ApplicationStatus::ACCEPTED,
                        ApplicationStatus::REJECTED,
                        ApplicationStatus::COMPLETED,
                        ApplicationStatus::FIRED,
                        ApplicationStatus::ACTIVE,
                    ],
                    true,
                )
            ) {
                throw new ErrorException(
                    __('application.application_status_cant_change'),
                    ApiCode::BAD_REQUEST,
                );
            }

            if ($type === ApplicationStatus::ACCEPTED) {
                ApplicantReuse::recognizedSupervisor($application, $trainingSupervisorId, false);
            }
            $application->update([
                'status' => $type == ApplicationStatus::ACCEPTED
                        ? ApplicationStatus::ACCEPTED
                        : ApplicationStatus::REJECTED,
            ]);
            $application->fresh();
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM,
                $type === ApplicationStatus::ACCEPTED ? 'admission_accepted' : 'admission_rejected',
                'application', $application->id, $application->training_program_id, ['supervisor_id' => $trainingSupervisorId]);
            $decisionMail = new ApplicationDecisionMail($application);
            $decisionMail->afterCommit();
            Mail::to($application->email)->queue($decisionMail);

            return $application->load(self::RESOURCE_RELATIONS);
        });
    }

    public function activateTrainee(int $application_id)
    {
        return DB::transaction(function () use ($application_id) {
            // Serialize new enrollments with program date edits and completion.
            $application = $this->lockedApplication($application_id);
            $this->ensureRecruitmentOpen($application);
            if ($application->status !== ApplicationStatus::ACCEPTED) {
                throw new ErrorException(
                    __('application.activateError'),
                    ApiCode::BAD_REQUEST,
                );
            }
            $trainer = ApplicantReuse::recognizedSupervisor($application, null, true)
                ?? Trainer::current()->lockForUpdate()->find($application->assigns()->latest('id')->value('trainer_id'));
            $department = $trainer?->department;
            if (
                ! $trainer ||
                ! $department ||
                $application->trainee()->exists()
            ) {
                throw new ErrorException(
                    __('application.activateError'),
                    ApiCode::BAD_REQUEST,
                );
            }

            PasswordLink::ensureDeliveryConfigured();
            $user = User::create([
                'name' => $application->full_name,
                'email' => $application->email,
                'phone_number' => $application->phone_number,
                'must_change_password' => true,
                'status' => UserStatus::ACTIVE,
            ]);

            $traineeRole = Role::where('role', UserRole::TRAINEE)->first();
            $user->userRoles()->create([
                'role_id' => $traineeRole->id,
                'assigned_at' => now(),
            ]);
            Trainee::create([
                'user_id' => $user->id,
                'application_id' => $application->id,
                'department_id' => $department->id,
                'trainer_id' => $trainer->id,
                'status' => TraineeStatus::ACTIVE,
            ]);
            $application->update(['status' => ApplicationStatus::ACTIVE]);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'enrollment_activated', 'application',
                $application->id, $application->training_program_id, ['account_id' => $user->id, 'supervisor_id' => $trainer->id]);
            SendAccountCreatedEmailJob::dispatch($user)->afterCommit();

            return $application->fresh()->load(self::RESOURCE_RELATIONS);
        }, 3);
    }

    public function trainerApplications(Trainer $trainer)
    {
        return Application::query()
            ->visibleToSupervisor($trainer)
            ->with([...self::RESOURCE_RELATIONS, 'trainingProgram'])
            ->latest('created_at')
            ->get()
            ->each(function (Application $application) {
                $application->can_screen = $application->status === ApplicationStatus::ASSIGNED
                    && $this->lifecycle->allows($application->trainingProgram, TrainingProgramOperation::Recruit);
            });
    }

    public function trainerInterviews(Trainer $trainer)
    {
        return $trainer->interviews()
            ->whereNull('cancelled_at')
            ->whereHas('application.trainingProgram', fn (Builder $program) => $program->operational())
            ->with(['trainer.user.roles', 'trainer.department', 'application'])
            ->latest()
            ->get();
    }
}
