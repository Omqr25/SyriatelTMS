<?php

namespace App\Http\Controllers\Attendance;

use App\Services\Audit\SecurityAudit;
use App\Services\Audit\AccessDenial;
use App\Enums\VacationRequestStatus;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\DecideVacationRequest;
use App\Http\Requests\Attendance\StoreVacationRequest;
use App\Http\Requests\Attendance\UpdateVacationRequest;
use App\Http\Resources\Attendance\VacationRequestResource;
use App\Services\Attendance\AttendanceAccess;
use App\Services\Attendance\AttendanceEnrollment;
use App\Services\Attendance\VacationRequestService;
use Illuminate\Http\Request;

class VacationRequestController extends Controller
{
    use ApiResponse;
    public function __construct(
        protected VacationRequestService $vacationRequestService
    ) {}

    public function ListForTrainer(Request $request)
    {
        $requests = $this->vacationRequestService->listForTrainer($request);
        return $this->successWithPagination(VacationRequestResource::collection($requests));
    }
    public function ListForTrainee(Request $request)
    {
        $requests = $this->vacationRequestService->listForTrainee($request);

        $trainee = $request->user('api')->trainee;
        $program = $trainee->application?->trainingProgram;
        $today = today();
        $date = $today->toDateString();
        $earliest = max($date, $program?->start_date?->toDateString() ?? $date);
        $latest = $program?->end_date?->toDateString();

        return $this->successWithPagination(VacationRequestResource::collection($requests), [
            'earliest_leave_date' => $earliest,
            'latest_leave_date' => $latest,
            'can_request' => AttendanceEnrollment::isOpen($trainee, $today) && $earliest <= $latest && $trainee->trainer_id !== null,
        ]);
    }

    public function approved(Request $request, bool $current = false)
    {
        AccessDenial::unless(AttendanceAccess::isHr($request->user('api')), 403);

        return $this->successWithPagination(VacationRequestResource::collection($this->vacationRequestService->list($request, $current)));
    }

    public function store(StoreVacationRequest $request)
    {
        $vacation_request = $this->vacationRequestService->create($request->user('api'),$request->validated());
        return $this->success(VacationRequestResource::make($vacation_request));
    }

    public function find(int $request_id)
    {
        $vacationRequest = $this->vacationRequestService->find($request_id);
        $actor = auth('api')->user();
        if (AttendanceAccess::isHr($actor) || AttendanceAccess::supervisorId($actor)) {
            app(SecurityAudit::class)->access('view', 'leave_request', $vacationRequest->id,
                $vacationRequest->trainee?->application?->training_program_id);
        }

        return $this->success(
            new VacationRequestResource($vacationRequest),
            'Vacation request retrieved successfully.'
        );
    }

    public function update(UpdateVacationRequest $request, int $request_id)
    {
        $vacation_request = $this->vacationRequestService->update($request_id, $request->validated());
        return $this->success( VacationRequestResource::make($vacation_request));
    }

    public function cancel(int $request_id)
    {
        return $this->success(VacationRequestResource::make($this->vacationRequestService->cancel($request_id, VacationRequestStatus::PENDING)));
    }

    public function cancelApproved(int $request_id)
    {
        return $this->success(VacationRequestResource::make(
            $this->vacationRequestService->cancel($request_id, VacationRequestStatus::ACCEPTED),
        ));
    }

    public function decide(int $request_id ,DecideVacationRequest $request)
    {
        $vacation_request = $this->vacationRequestService->decide($request_id, VacationRequestStatus::from($request->validated('status')));
        return $this->success(VacationRequestResource::make($vacation_request));
    }
}
