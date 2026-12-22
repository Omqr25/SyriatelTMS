<?php

namespace App\Services\Evaluation;


use App\Services\Audit\SecurityAudit;
use App\Services\Training\ProgramWorkspace;
use App\Services\Training\CurrentProgramRecords;
use App\Enums\EvaluationRequestStatus;
use App\Enums\UserRole;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Models\Application;
use App\Models\Evaluation;
use App\Models\ReevaluationRequest;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Notification\InboxPublisher;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EvaluationService
{
    private const DETAILS = ['criteria', 'trainer.user.roles', 'trainer.department', 'trainee.user.roles',
        'trainee.department', 'trainee.application.trainingProgram', 'latestAcceptedReevaluation'];

    public function __construct(
        private InboxPublisher $inbox,
        private EvaluationCatalog $catalog,
    ) {}

    public function findAll(Request $request, bool $current = false)
    {
        $filters = $current ? $request->validate(['employability' => ['nullable', 'in:all,yes,no,unspecified']]) : [];

        return DB::transaction(fn () => Evaluation::with(self::DETAILS)
            ->employability($filters['employability'] ?? null)
            ->when($current, fn ($query) => $query->whereHas('trainee.application',
                fn ($application) => $application->whereIn('training_program_id', CurrentProgramRecords::evaluationProgramIds())))
            ->when($current ? null : ProgramWorkspace::selected(), fn ($query, $program) => $query->whereHas('trainee.application',
                fn ($application) => $application->where('training_program_id', $program->id)))
            ->latest()->get());
    }

    public function initialForm(User $user, int $traineeId): array
    {
        $trainee = Trainee::with('application.trainingProgram')->findOrFail($traineeId);
        Gate::forUser($user)->authorize('create', [Evaluation::class, $trainee]);

        return $this->form($user, $trainee);
    }

    public function reevaluationForm(User $user, int $requestId): array
    {
        $request = $this->findRequest($requestId);
        Gate::forUser($user)->authorize('decideReevaluation', $request);

        return $this->form($user, $request->trainee) + ['request_reason' => $request->reason];
    }

    private function form(User $user, Trainee $trainee): array
    {
        return $this->catalog->form() + [
            'profile' => $this->profile($user, $trainee),
            'date' => EvaluationLifecycle::today()->toDateString(),
        ];
    }

    private function profile(User $user, Trainee $trainee): array
    {
        return [
            'trainee_name' => $trainee->user->name,
            'supervisor_name' => $user->name,
            'department' => $user->trainer->department?->name,
        ];
    }

    /**
     * Resolve the enrollment before the transaction, then lock in program → trainee
     * → application order. The program lock also coordinates with completion and date edits.
     */
    private function enrollment(Trainee $candidate): Trainee
    {
        $programId = $candidate->application?->training_program_id;
        $program = $programId ? TrainingProgram::sharedLock()->find($programId) : null;
        $trainee = Trainee::lockForUpdate()->findOrFail($candidate->id);
        $application = $trainee->application_id ? Application::sharedLock()->find($trainee->application_id) : null;
        if ($application?->training_program_id !== $programId) {
            throw new ErrorException(__('evaluation.invalid_enrollment'), 409);
        }
        $application?->setRelation('trainingProgram', $program);
        $trainee->setRelation('application', $application);

        return $trainee;
    }

    private function currentActor(User $user, UserRole $role): User
    {
        $fresh = User::sharedLock()->findOrFail($user->id);
        if ($fresh->status !== UserStatus::ACTIVE
            || (int) $fresh->session_version !== (int) $user->session_version
            || ! $fresh->roles()->where('role', $role)->sharedLock()->first()) {
            request()->attributes->set('audit.denial', true);
            throw new ErrorException(__('evaluation.unauthorized_view'), 403);
        }
        return $fresh;
    }

    public function create(User $user, int $trainee_id, array $data)
    {
        $candidate = Trainee::with('application')->findOrFail($trainee_id);
        return DB::transaction(function () use ($user, $trainee_id, $data, $candidate) {
            $trainee = $this->enrollment($candidate);
            $user = $this->currentActor($user, UserRole::TRAINER);
            $trainee->setRelation('evaluation', $trainee->evaluation()->lockForUpdate()->first());
            Gate::forUser($user)->authorize('create', [Evaluation::class, $trainee]);

            $submission = $this->catalog->result($data);
            $evaluation = Evaluation::create($submission['result'] + [
                'trainee_id' => $trainee_id,
                'trainer_id' => $user->trainer->id,
                'evaluation_profile' => $this->profile($user, $trainee),
            ]);
            $evaluation->criteria()->createMany($submission['criteria']);
            app(SecurityAudit::class)->mutation(UserRole::TRAINER, 'evaluation_submitted', 'evaluation',
                $evaluation->id, $trainee->application->training_program_id, actor: $user);
            $recipients = User::whereHas('roles', fn ($query) => $query->where('role', UserRole::TRAINING_TEAM->value))
                ->pluck('id')->push($evaluation->trainee->user_id)->unique();
            $this->inbox->publish(
                $user, $recipients, 'evaluation_completed', (string) $evaluation->id,
                'Evaluation Completed', 'A trainee evaluation has been completed.',
                [
                    'evaluation_id' => $evaluation->id,
                    'training_program_id' => $trainee->application->training_program_id,
                    'record_type' => 'evaluation',
                    'record_id' => $evaluation->id,
                ],
            );

            return $evaluation->load(self::DETAILS);
        }, 3);
    }

    public function showTrainee(int $trainee_id)
    {
        return DB::transaction(function () use ($trainee_id) {
            Gate::forUser(auth('api')->user())->authorize('viewAny', [Evaluation::class, $trainee_id]);
            $evaluations = Evaluation::with(self::DETAILS)->where('trainee_id', $trainee_id)->get();
            foreach ($evaluations as $evaluation) {
                app(SecurityAudit::class)->access('view', 'evaluation', $evaluation->id,
                    $evaluation->trainee?->application?->training_program_id);
            }

            return $evaluations;
        });
    }

    public function supervisorRoster(User $user)
    {
        $trainerId = $this->trainerId($user);
        return DB::transaction(fn () => Trainee::where('trainer_id', $trainerId)
            ->where(fn ($query) => $query->whereIn('status', [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED])
                ->orWhereHas('evaluation'))
            ->with(['user', 'department', 'trainer.user', 'application.trainingProgram',
                'evaluation' => fn ($query) => $query->with(self::DETAILS)])
            ->get()->filter(fn (Trainee $trainee) => $trainee->evaluation
                || ($trainee->application?->trainingProgram && ! EvaluationLifecycle::historical($trainee->application->trainingProgram)))
            ->map(function (Trainee $trainee) use ($user) {
                $permission = Gate::forUser($user)->inspect('create', [Evaluation::class, $trainee]);
                return $trainee->setAttribute('evaluation_eligibility', [
                    'allowed' => $permission->allowed(),
                    'reason' => $permission->message(),
                ])->setAttribute('evaluation_historical', EvaluationLifecycle::historical($trainee->application?->trainingProgram));
            })->values());
    }

    public function reevaluationRequests(Request $request)
    {
        $trainerId = $this->trainerId($request->user('api'));
        return DB::transaction(fn () => ReevaluationRequest::with([
                'trainee.application.trainingProgram', 'trainee.user.roles', 'trainee.department',
                'evaluation' => fn ($query) => $query->with(self::DETAILS),
            ])->whereHas('trainee', fn ($query) => $query->where('trainer_id', $trainerId))
            ->orderByDesc('created_at')->get());
    }

    private function trainerId(User $user): int
    {
        if (! $user->trainer) {
            request()->attributes->set('audit.denial', true);
            throw new ErrorException(__('evaluation.unauthorized_create'), 403);
        }

        return $user->trainer->id;
    }

    public function findRequest(int $request_id)
    {
        $reevaluation_request=ReevaluationRequest::find($request_id);
        if (!$reevaluation_request) {
            throw new ErrorException(__('evaluation.reevaluation_request_not_found'), ApiCode::NOT_FOUND);
        }
        return $reevaluation_request;
    }

    public function myEvaluation(User $user)
    {
        $trainee = $user->trainee;
        if (! $trainee) {
            throw new ErrorException(__('evaluation.no_evaluation_yet'), ApiCode::NOT_FOUND);
        }
        $evaluation = DB::transaction(fn () => Evaluation::with(self::DETAILS)->where('trainee_id', $trainee->id)->first());
        if (! $evaluation) {
            throw new ErrorException(__('evaluation.no_evaluation_yet'), ApiCode::NOT_FOUND);
        }
        $reevaluation_request = $trainee->reevaluationRequest()->first();
        $trainee->setRelation('reevaluationRequest', $reevaluation_request);
        Gate::forUser($user)->authorize('view', $evaluation);
        return [$evaluation, $reevaluation_request];
    }

    public function myEvaluations(User $user)
    {
        $trainerId = $this->trainerId($user);
        return DB::transaction(fn () => Evaluation::with(self::DETAILS)
            ->whereHas('trainee', fn ($query) => $query->where('trainer_id', $trainerId))
            ->latest()->get());
    }

    public function requestReevaluate(string $reason)
    {
        $user = auth('api')->user();
        $candidate = $user->trainee()->with('application')->first();
        if (! $candidate) {
            throw new ErrorException(__('evaluation.no_evaluation_for_trainee'), ApiCode::NOT_FOUND);
        }

        return DB::transaction(function () use ($user, $candidate, $reason) {
            $trainee = $this->enrollment($candidate);
            $user = $this->currentActor($user, UserRole::TRAINEE);
            $evaluation = $trainee->evaluation()->lockForUpdate()->first();
            if (! $evaluation) {
                throw new ErrorException(__('evaluation.no_evaluation_for_trainee'), ApiCode::NOT_FOUND);
            }
            $trainee->setRelation('reevaluationRequest', $trainee->reevaluationRequest()->lockForUpdate()->first());
            Gate::forUser($user)->authorize('requestReevaluation', [$evaluation, $trainee]);
            try {
                $reevaluation_request = ReevaluationRequest::create([
                    'trainee_id' => $trainee->id,
                    'trainer_id' => $trainee->trainer_id,
                    'reason' => $reason,
                    'evaluation_id' => $evaluation->id,
                    'status' => EvaluationRequestStatus::PENDING,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ErrorException(__('evaluation.request_reevaluation_error'), 409);
            }

            $this->inbox->publish(
                $user, [$trainee->trainer->user_id], 'reevaluation_request_created', (string) $reevaluation_request->id,
                'New Reevaluation Request', $user->name . ' has submitted a reevaluation request.',
                [
                    'reevaluation_request_id' => $reevaluation_request->id,
                    'training_program_id' => $trainee->application->training_program_id,
                    'record_type' => 'reevaluation_request',
                    'record_id' => $reevaluation_request->id,
                ],
            );
            return $reevaluation_request->setRelation('evaluation', $evaluation->load(self::DETAILS));
        }, 3);
    }

    public function decide(int $request_id, array $data)
    {
        $candidate = $this->findRequest($request_id)->trainee()->with('application')->firstOrFail();
        $user = auth('api')->user();
        return DB::transaction(function () use ($request_id, $data, $candidate, $user) {
            $trainee = $this->enrollment($candidate);
            $user = $this->currentActor($user, UserRole::TRAINER);
            $reevaluation = ReevaluationRequest::lockForUpdate()->find($request_id)
                ?? throw new ErrorException(__('evaluation.reevaluation_request_not_found'), 404);
            if ((int) $reevaluation->trainee_id !== (int) $trainee->id) {
                throw new ErrorException(__('evaluation.invalid_enrollment'), 409);
            }
            $reevaluation->setRelation('trainee', $trainee);
            $evaluation = $reevaluation->evaluation()->lockForUpdate()->first();
            $reevaluation->setRelation('evaluation', $evaluation);
            Gate::forUser($user)->authorize('decideReevaluation', $reevaluation);

            $reevaluation->update([
                'status' => $data['decision'],
                'decision_note' => $data['decision_note'] ?? null,
                'decision_actor_id' => $user->id,
            ]);
            $accepted = $data['decision'] === EvaluationRequestStatus::ACCEPTED->value;
            if ($accepted) {
                $submission = $this->catalog->result($data);
                $evaluation->update($submission['result']);
                $evaluation->criteria()->delete();
                $evaluation->criteria()->createMany($submission['criteria']);
            }

            app(SecurityAudit::class)->mutation(UserRole::TRAINER,
                $accepted ? 'reevaluation_accepted' : 'reevaluation_rejected', 'reevaluation_request',
                $reevaluation->id, $trainee->application->training_program_id, ['evaluation_id' => $evaluation->id], $user);

            if ($accepted) {
                $this->inbox->publish(
                    $user, [$evaluation->trainee->user_id], 'reevaluation_completed', (string) $reevaluation->id,
                    'Reevaluation Completed', 'Your trainer has completed your reevaluation. View your updated result.',
                    [
                        'evaluation_id' => $evaluation->id,
                        'training_program_id' => $trainee->application->training_program_id,
                        'record_type' => 'evaluation',
                        'record_id' => $evaluation->id,
                    ],
                );
            }

            return $reevaluation->load(['trainee.application.trainingProgram', 'evaluation' => fn ($query) => $query->with(self::DETAILS)]);
        }, 3);

    }
}
