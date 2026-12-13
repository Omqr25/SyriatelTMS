<?php

namespace App\Http\Controllers\Attendance;

use App\Services\Audit\SecurityAudit;
use App\Services\Audit\AccessDenial;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Attendance\TraineeAttendanceResource;
use App\Services\Attendance\AttendanceAccess;
use App\Services\Attendance\AttendanceLists;
use Illuminate\Http\Request;

class AttendanceRecordsController extends Controller
{
    use ApiResponse;

    public function __construct(private AttendanceLists $lists) {}

    public function index(Request $request)
    {
        $this->authorizeStaff($request);

        return $this->successWithPagination(TraineeAttendanceResource::collection($this->lists->records($request)));
    }

    public function summary(Request $request, bool $current = false)
    {
        AccessDenial::unless(AttendanceAccess::isHr($request->user('api')), 403);

        return $this->successWithPagination(TraineeAttendanceResource::collection($this->lists->summary($request, $current)));
    }

    public function show(Request $request, int $trainee, bool $current = false)
    {
        $this->authorizeStaff($request);
        $record = $this->lists->record($request->user('api'), $trainee, $current);

        app(SecurityAudit::class)->access('view', 'attendance_record', $record->id, $record->application?->training_program_id);

        return $this->success(TraineeAttendanceResource::make($record));
    }

    public function options(Request $request, bool $current = false)
    {
        $this->authorizeStaff($request);

        return $this->success($this->lists->options($request->user('api'), $current));
    }

    private function authorizeStaff(Request $request): void
    {
        $user = $request->user('api');
        AccessDenial::unless(AttendanceAccess::isHr($user) || AttendanceAccess::supervisorId($user), 403);
    }
}
