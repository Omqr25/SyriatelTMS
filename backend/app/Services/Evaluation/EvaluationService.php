<?php

namespace App\Services\Evaluation;


use App\Enums\EvaluationRequestStatus;
use App\Enums\UserRole;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Models\Evaluation;
use App\Models\ReevaluationRequest;
use App\Models\Trainee;
use App\Models\User;
use App\Services\Notification\InboxPublisher;
use App\Services\Training\TrainingProgramService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EvaluationService
{
    private const DETAILS = ['criteria', 'trainer.user.roles', 'trainer.department', 'trainee.user.roles',
        'trainee.department', 'latestAcceptedReevaluation'];

    public function __construct(
        private TrainingProgramService $trainingProgramService,
        private InboxPublisher $inbox,
        private EvaluationCatalog $catalog,
    ) {}

    public function findAll(Request $request)
    {
        return DB::transaction(fn () => Evaluation::with(self::DETAILS)->latest()->get());
    }

    public function initialForm(User $user, int $traineeId): array
    {
        Gate::forUser($user)->authorize('create', [Evaluation::class, $traineeId]);

        return $this->form($user, Trainee::findOrFail($traineeId));
    }

    public function reevaluationForm(User $user, int $requestId): array
    {
        $request = $this->findRequest($requestId);
        Gate::forUser($user)->authorize('decideReevaluation', $request);
        Gate::forUser($user)->authorize('update', $this->requestedEvaluation($request));

        return $this->form($user, $request->trainee) + ['request_reason' => $request->reason];
    }

    private function form(User $user, Trainee $trainee): array
    {
        return $this->catalog->form() + [
            'profile' => $this->profile($user, $trainee),
            'date' => now()->toDateString(),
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

    private function requestedEvaluation(ReevaluationRequest $request): Evaluation
    {
        return $request->evaluation
            ?? throw new ErrorException(__('evaluation.no_evaluation_yet'), ApiCode::NOT_FOUND);
    }

    public function create(User $user, int $trainee_id, array $data)
    {
        return DB::transaction(function () use ($user, $trainee_id, $data)
        {
            $trainee = Trainee::whereKey($trainee_id)->lockForUpdate()->first();
            Gate::forUser($user)->authorize('create', [Evaluation::class, $trainee_id]);

            $submission = $this->catalog->result($data);
            $evaluation = Evaluation::create($submission['result'] + [
                'trainee_id' => $trainee_id,
                'trainer_id' => $user->trainer->id,
                'evaluation_profile' => $this->profile($user, $trainee),
            ]);
            $evaluation->criteria()->createMany($submission['criteria']);
            $recipients = User::whereHas('roles', fn ($query) => $query->where('role', UserRole::TRAINING_TEAM->value))
                ->pluck('id')->push($evaluation->trainee->user_id)->unique();
            $this->inbox->publish(
                $user, $recipients, 'evaluation_completed', (string) $evaluation->id,
                'Evaluation Completed', 'A trainee evaluation has been completed.',
                ['evaluation_id' => $evaluation->id],
            );

            return $evaluation->load(self::DETAILS);
        });
    }

    public function showTrainee(int $trainee_id)
    {
        Gate::forUser(auth('api')->user())->authorize('viewAny',[Evaluation::class, $trainee_id]);
        return DB::transaction(fn () => Evaluation::with(self::DETAILS)->where('trainee_id', $trainee_id)->get());
    }

    public function reevaluationRequests(Request $request)
    {
        $training_program=$this->trainingProgramService->openProgram();
        $trainer=$request->user('api')->trainer;
        return DB::transaction(fn () => ReevaluationRequest::with(['trainee', 'evaluation' => fn ($query) => $query->with(self::DETAILS)])
            ->whereHas('trainee.application', function ($query) use ($training_program) {
                $query->where('training_program_id', $training_program?->id);
            })->where('trainer_id', $trainer->id)->whereIn('status', [
                EvaluationRequestStatus::PENDING->value,
                EvaluationRequestStatus::ACCEPTED->value,
                EvaluationRequestStatus::REJECTED->value,
            ])
            ->orderBy('created_at','desc')->get());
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
        $reevaluation_request=ReevaluationRequest::where('trainee_id', $trainee->id)->first();
        Gate::forUser($user)->authorize('view', $evaluation);
        return [$evaluation , (bool)$reevaluation_request];
    }

    public function myEvaluations(User $user)
    {
        $training_program=$this->trainingProgramService->openProgram();
        $trainer = $user->trainer;
        return DB::transaction(fn () => Evaluation::with(self::DETAILS)
            ->where('trainer_id', $trainer->id)
            ->whereHas('trainee.application', function ($query) use ($training_program) {
                $query->where('training_program_id', $training_program?->id);})
            ->orderBy('created_at', 'desc')->get());

    }

    public function requestReevaluate(string $reason)
    {
        return DB::transaction(function () use ($reason) {
            $user = auth('api')->user();
            if ($user->trainee) {
                Trainee::whereKey($user->trainee->id)->lockForUpdate()->first();
            }
            $evaluation = $user->trainee
                ? Evaluation::where('trainee_id', $user->trainee->id)->first()
                : null;
            // Without this guard a null evaluation reaches the Gate and fails with a generic 403.
            if (! $evaluation) {
                throw new ErrorException(__('evaluation.no_evaluation_for_trainee'), ApiCode::NOT_FOUND);
            }
            Gate::forUser($user)->authorize('requestReevaluation',$evaluation);
            $reevaluation_request= ReevaluationRequest::create([
                    'trainee_id' => $user->trainee->id,
                    'trainer_id' => $evaluation->trainer_id,
                    'reason' => $reason,
                    'evaluation_id' => $evaluation->id,
                    'status' => EvaluationRequestStatus::PENDING,
                ]);

            $this->inbox->publish(
                $user, [$evaluation->trainer->user_id], 'reevaluation_request_created', (string) $reevaluation_request->id,
                'New Reevaluation Request', $user->name . ' has submitted a reevaluation request.',
                ['reevaluation_request_id' => $reevaluation_request->id],
            );
            return $reevaluation_request->setRelation('evaluation', $evaluation->load(self::DETAILS));
        });
    }

    public function decide(int $request_id, array $data)
    {
        return DB::transaction(function () use ($request_id, $data) {
            $reevaluation = ReevaluationRequest::lockForUpdate()->find($request_id)
                ?? $this->findRequest($request_id);
            $user = auth('api')->user();
            Gate::forUser($user)->authorize('decideReevaluation', $reevaluation);
            $reevaluation->update([
                'status' => $data['decision'],
                'decision_note' => $data['decision_note'] ?? null,
            ]);
            if ($data['decision'] === EvaluationRequestStatus::ACCEPTED->value) {
                $evaluation = $this->requestedEvaluation($reevaluation);
                Gate::forUser($user)->authorize('update', $evaluation);
                $submission = $this->catalog->result($data);

                $evaluation->update($submission['result'] + [
                    'evaluation_profile' => $this->profile($user, $evaluation->trainee),
                ]);
                $evaluation->criteria()->delete();
                $evaluation->criteria()->createMany($submission['criteria']);

                $this->inbox->publish(
                    $user, [$evaluation->trainee->user_id], 'reevaluation_completed', (string) $reevaluation->id,
                    'Reevaluation Completed', 'Your trainer has completed your reevaluation. View your updated result.',
                    ['evaluation_id' => $evaluation->id],
                );
            }

            return $reevaluation->load(['trainee', 'evaluation' => fn ($query) => $query->with(self::DETAILS)]);
        });

    }
}
