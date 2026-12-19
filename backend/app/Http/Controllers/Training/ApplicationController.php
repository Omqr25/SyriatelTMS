<?php

namespace App\Http\Controllers\Training;

use App\Services\Audit\SecurityAudit;
use App\Enums\ApplicationAttachmentTypes;
use App\Enums\ApplicationStatus;
use App\Exceptions\ErrorException;
use App\Helpers\ApiCode;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\InterviewResultRequest;
use App\Http\Requests\Training\StoreApplicationRequest;
use App\Http\Requests\Training\StoreInterviewRequest;
use App\Http\Resources\Training\AllApplicationResource;
use App\Http\Resources\Training\ApplicationAnswerResource;
use App\Http\Resources\Training\ApplicationResource;
use App\Http\Resources\Training\ApplicationFormResource;
use Illuminate\Validation\Rule;
use App\Http\Resources\Training\ApplicationSummaryResource;
use App\Http\Resources\Training\AssignedApplicationResource;
use App\Http\Resources\Training\InterviewApplicationResource;
use App\Http\Resources\Training\InterviewResource;
use App\Models\Application;
use App\Models\Interview;
use App\Services\File\FileStorageService;
use App\Services\Training\ApplicationService;
use App\Services\Training\ApplicantReuse;
use App\Services\Training\ProgramWorkspace;
use App\Services\Training\TrainingProgramService;
use App\Enums\UserRole;
use App\Services\Training\CurrentProgramRecords;
use App\Services\Training\GuestApplicationSession;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ApplicationController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;
    public function __construct(protected ApplicationService $applicationService ) {}

    public function verify()
    {
        try {
            $session = GuestApplicationSession::issue();
        } catch (QueryException $exception) {
            Log::warning('Turnstile verification unavailable.', [
                'reason' => 'session_storage_failed',
                'sqlstate' => $exception->errorInfo[0] ?? null,
                'driver_code' => $exception->errorInfo[1] ?? null,
            ]);

            return response()->json(['message' => __('messages.turnstile_unavailable')], 503);
        }

        return response()->json(['session' => $session])->header('Cache-Control', 'no-store');
    }

    public function store(StoreApplicationRequest $request)
    {
        $this->applicationService->create(
            $request->validated(), $request->header('X-Application-Session')
        );

        return $this->success(null, __('application.create'), ApiCode::CREATED);
    }


    public function delete(int $application_id)
    {
        $this->applicationService->delete($application_id);

        return $this->success(__('application.delete'));
    }


    public function find( int $application_id )
    {
        $application = $this->applicationService->find($application_id);
        $this->authorize('view', $application);
        if (auth('api')->user()->roles->containsStrict('role', UserRole::TRAINING_TEAM)) {
            $application->load('reassignment.recognizedInterview', 'reassignment.trainingSupervisor.user');
        }
        app(SecurityAudit::class)->access('view', 'application', $application->id, $application->training_program_id);
        return $this->success(ApplicationResource::make($application));
    }

    public function answers(int $application_id)
    {
        $application = Application::findOrFail($application_id);
        $this->authorize('view', $application);
        ProgramWorkspace::verifyOwner($application->training_program_id);
        $application->load('answers.question', 'answers.options');
        $extra = [];
        if (auth('api')->user()->roles->containsStrict('role', UserRole::TRAINING_TEAM)
            && $application->application_form_id && $application->reassignment()->exists()) {
            $form = $application->applicationForm()->where('training_program_id', $application->training_program_id)
                ->whereNotNull('published_at')->with('questions.options')->firstOrFail();
            $answered = $application->answers->pluck('form_question_id');
            $form->setRelation('questions', $form->questions->whereNotIn('id', $answered)->values());
            $extra['missing_questions'] = ApplicationFormResource::make($form)->resolve(request())['questions'];
        }
        app(SecurityAudit::class)->access('view', 'application_answers', $application->id, $application->training_program_id);

        return $this->success([
            'application_form_id' => $application->application_form_id,
            'answers' => ApplicationAnswerResource::collection(
                $application->answers->sortBy(fn ($answer) => [$answer->question->display_order, $answer->question->id])->values(),
            ),
        ] + $extra)->header('Cache-Control', 'private, no-store');
    }

    public function supplement(int $application_id, Request $request)
    {
        $data = $request->validate([
            ...StoreApplicationRequest::answerRules(),
            'application_form_id' => ['prohibited'],
            'answers' => ['required', 'array', 'list', 'min:1'],
            'verification_source' => ['required', 'string', Rule::in(['phone', 'email', 'in_person', 'document'])],
        ]);
        $this->applicationService->supplement($application_id, $data['answers'], $data['verification_source']);

        return $this->answers($application_id);
    }

    public function findAll(Request $request, bool $current = false)
    {
        $applications = $this->applicationService->findAll($request, $current);
        return $this->successWithPagination(AllApplicationResource::collection($applications),['total_number'=>$applications->total()]);
    }

    public function previous(Request $request, TrainingProgramService $programs, ApplicantReuse $reuse)
    {
        $destination = ProgramWorkspace::selected() ?? $programs->openForRegistration();
        if (! $destination) {
            return $this->success([], __('training_program.no_open_program'));
        }
        $query = $reuse->candidates($destination)->with('trainingProgram:id,name');
        $rows = $this->applicationService->paginateApplicants($request, $query);

        return $this->successWithPagination(AllApplicationResource::collection($rows), [
            'destination' => $destination->only('id', 'name'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function reuse(int $application_id, Request $request, ApplicantReuse $reuse)
    {
        $data = $request->validate(['training_program_id' => ['required', 'integer', 'min:1']]);
        $target = $reuse->create($application_id, (int) $data['training_program_id']);

        return $this->success($target->only('id', 'status', 'training_program_id'), __('application.create'), ApiCode::CREATED);
    }

    public function admitRecognized(int $application_id, Request $request)
    {
        $data = $request->validate(['training_supervisor_id' => ['required', 'integer', 'min:1']]);
        $target = $this->applicationService->acceptOrRejectApplicant(
            $application_id, ApplicationStatus::ACCEPTED, (int) $data['training_supervisor_id']
        );

        return $this->success(ApplicationResource::make($target));
    }

    public function assignedAndQualifiedApplications(bool $current = false)
    {
        $applications = $this->applicationService->assignedAndQualifiedApplications($current);
        return $this->success(AssignedApplicationResource::collection($applications));
    }

    public function interviewApplications(bool $current = false)
    {
        $applications=$this->applicationService->interviewApplications($current);
        return $this->success(InterviewApplicationResource::collection($applications));
    }

    public function interviewFeedback(Interview $interview, bool $current = false)
    {
        abort_if($current && ! $interview->application()
            ->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id'))->exists(), 404);
        abort_if($interview->evaluation === null, 404, __('interview.feedback_pending'));
        app(SecurityAudit::class)->access('view', 'interview', $interview->id,
            $interview->application?->training_program_id);

        return $this->success([
            'evaluation' => $interview->evaluation,
            'feedback' => $interview->evaluation_feedback,
            'interview_note' => $interview->interview_note,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function downloadAttachment(int $application_id, ApplicationAttachmentTypes $type, Request $request)
    {
        return $this->applicationService->downloadApplicationAttachment(
            $application_id,
            $type,
            $request->query('format') === 'json',
        );
    }

    public function assignApplication(int $application_id, int $trainer_id)
    {
        $application = $this->applicationService->assignApplication($application_id, $trainer_id);
        return $this->success(ApplicationResource::make($application),__('application.assign_application'));
    }

    public function trainerAcceptOrRejectApplicant(int $application_id, ApplicationStatus $type)
    {
        $application = $this->applicationService->trainerAcceptOrRejectApplicant($application_id, $type);

        return $this->success(ApplicationSummaryResource::make($application));
    }

    public function scheduleInterview($application_id, StoreInterviewRequest $request)
    {
         $interview=$this->applicationService->scheduleInterview($application_id, $request->validated());
         return $this->success(InterviewResource::make($interview));
    }

    public function rescheduleInterview(int $application_id, int $interview_id, StoreInterviewRequest $request)
    {
        $interview = $this->applicationService->rescheduleInterview($application_id, $interview_id, $request->validated());

        return $this->success(InterviewResource::make($interview));
    }

    public function cancelInterview(int $application_id, int $interview_id, Request $request)
    {
        $data = $request->validate(['schedule_version' => 'required|integer|min:0']);
        $this->applicationService->cancelInterview($application_id, $interview_id, (int) $data['schedule_version']);

        return $this->success(null, __('interview.cancelled_title'));
    }

    public function setInterviewResult(int $interview_id, InterviewResultRequest $request)
    {
        $interview = $this->applicationService->setInterviewResult($interview_id, $request->validated());
        return $this->success(InterviewResource::make($interview), __('interview.saved'));
    }

    public function acceptOrRejectApplicant( int $application_id , ApplicationStatus $type)
    {
        $application=$this->applicationService->acceptOrRejectApplicant($application_id,$type);
        return $this->success(ApplicationResource::make($application));
    }
    public function activateTrainee(int $application_id)
    {
        $application=$this->applicationService->activateTrainee($application_id);
        return $this->success(ApplicationResource::make($application));
    }

    public function trainerApplications()
    {
        $trainer=auth('api')->user()->trainer;
        $trainerApplications = $this->applicationService->trainerApplications($trainer);
        return $this->success(ApplicationResource::collection($trainerApplications));
    }

    public function trainerInterviews()
    {

        $trainer=auth('api')->user()->trainer;
        $trainerInterviews = $this->applicationService->trainerInterviews($trainer);
        return $this->success(InterviewResource::collection($trainerInterviews));
    }


}
