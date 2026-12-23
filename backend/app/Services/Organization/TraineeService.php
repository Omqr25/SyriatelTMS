<?php

namespace App\Services\Organization;

use App\Services\TableSort;
use App\Services\Training\ProgramWorkspace;
use App\Services\Attendance\AttendanceEnrollment;
use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Models\Trainee;
use App\Services\Training\CurrentProgramRecords;
use App\Services\Training\TrainingProgramService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TraineeService
{
    /**
     * Create a new class instance.
     */
    public function __construct(protected TrainingProgramService $trainingProgramService)
    {
        //
    }

    public function findAll(Request $request, bool $current = false)
    {
        $filters = $request->validate([
            'trainer_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', $current
                ? Rule::in(['all', ...array_column(TraineeStatus::cases(), 'value')])
                : Rule::enum(TraineeStatus::class)->only([TraineeStatus::ACTIVE, TraineeStatus::COMPLETED])],
        ]);

        $program = $current ? null : ProgramWorkspace::selected();
        $historical = $program && ($program->hasEnded() || ! $program->isVisible());

        $query = Trainee::filter($filters)
            ->when($filters['trainer_id'] ?? null, fn ($query, $id) => $query->where('trainer_id', $id))
            ->when($current, fn ($query) => $query->whereHas('application', fn ($query) => $query
                ->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id'))))
            ->when($program, fn ($query) => $query->whereHas('application', fn ($query) => $query->where('training_program_id', $program->id)))
            ->when(($filters['status'] ?? null) !== 'all' && (! $historical || isset($filters['status'])), fn ($query) => $query->where('status', $filters['status'] ?? TraineeStatus::ACTIVE))
            ->with(['user', 'department', 'trainer.user']);

        return TableSort::apply($request, $query, ['id' => 'id'] + TableSort::TRAINEES, 'created_at')
            ->paginate($filters['limit'] ?? 10)
            ->withQueryString();
    }
    public function myTrainees(Request $request)
    {
        $training_program=$this->trainingProgramService->openProgram();
        $trainer=$request->user('api')->trainer;
        if (! $training_program || ! $trainer) {
            return Trainee::whereRaw('1 = 0')->get();
        }
        return DB::transaction(fn () => Trainee::where('status', TraineeStatus::ACTIVE)
            ->where('trainer_id', $trainer->id)
            ->whereHas('application', function ($query) use ($training_program) {
                $query->where('training_program_id', $training_program->id);
            })
            ->with(['user', 'department', 'trainer.user', 'application', 'evaluation.criteria',
                'evaluation.latestAcceptedReevaluation', 'evaluation.trainer.user.roles', 'evaluation.trainer.department'])
            ->get());
//        return Trainee::where('status' , TraineeStatus::ACTIVE)
//            ->where('trainer_id',$trainer->id)
//            ->with(['user','department', 'trainer'])->paginate(
//            perPage: $request['limit'] ?? 10,
//            page: $request['page'] ?? 1
//        );
    }

    public function supervisorRoster(Request $request)
    {
        $trainer = $request->user('api')->trainer;
        if (! $trainer) {
            return collect();
        }

        return DB::transaction(fn () => Trainee::where('status', TraineeStatus::ACTIVE)
            ->where('trainer_id', $trainer->id)
            ->whereHas('application.trainingProgram', fn ($query) => $query->operational())
            ->with(['user', 'department', 'trainer.user'])
            ->get());
    }

    public function find(int $trainee_id): Trainee
    {
        return Trainee::findOrFail($trainee_id);
    }

    public function fireTrainee(int $trainee_id, array $data,$actor)
    {
        return DB::transaction(function () use ($trainee_id, $data , $actor) {
            $trainee = AttendanceEnrollment::lock($trainee_id);
            AttendanceEnrollment::ensureProgramOpen($trainee);
            if ($trainee->status !== TraineeStatus::ACTIVE) {
                throw new ErrorException(__('trainee.not_active'), 400);
            }
            if ($trainee->fire()->exists()) {
                throw new ErrorException(__('trainee.already_fired'));
            }

            $fire = $trainee->fire()->create([
                'fired_at' => now(),
                'reason' => $data['reason'],
                'fired_by' => $actor->id,
            ]);

            $trainee->status = TraineeStatus::FIRED;
            $trainee->save();
            $user = $trainee->user()->lockForUpdate()->firstOrFail();
            $user->status = UserStatus::FIRED;
            $user->session_version++;
            $user->save();
            $user->deviceTokens()->delete();
            $application=$trainee->application;
            $application->status=ApplicationStatus::FIRED;
            $application->save();
            return $fire->load(['trainee.user', 'firedBy']);
        });
    }


}
