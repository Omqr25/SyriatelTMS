<?php

use App\Http\Controllers\Announcemnts\AnnoncementController;
use App\Http\Controllers\Attendance\AbsenceController;
use App\Http\Controllers\Attendance\AttendanceRecordsController;
use App\Http\Controllers\Attendance\VacationRequestController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\ProfilePhotoController;
use App\Http\Controllers\Gallery\GalleryController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Evaluation\EvaluationController;
use App\Http\Controllers\Notification\DeviceTokenController;
use App\Http\Controllers\Notification\NotificationController;
use App\Http\Controllers\Organization\DepartmentController;
use App\Http\Controllers\Organization\TraineeController;
use App\Http\Controllers\Organization\TrainerController;
use App\Http\Controllers\Survey\HrSurveyController;
use App\Http\Controllers\Survey\TraineeSurveyController;
use App\Http\Controllers\Task\ProgramController;
use App\Http\Controllers\Task\TaskController;
use App\Http\Controllers\Training\ApplicationController;
use App\Http\Controllers\Training\EnrollmentPlacementController;
use App\Http\Controllers\Training\ApplicationFormController;
use App\Http\Controllers\Training\EnglishScoreImportController;
use App\Http\Controllers\Training\MatchingAllocationController;
use App\Http\Controllers\Training\MatchingPositionController;
use App\Http\Controllers\Training\MatchingRecommendationController;
use App\Http\Controllers\Training\MatchingReviewController;
use App\Http\Controllers\Training\MatchingTerminologyController;
use App\Http\Controllers\Training\PositionDefinitionController;
use App\Http\Controllers\Training\TrainingProgramController;
use App\Http\Middleware\EnsureApiSessionIsCurrent;
use App\Http\Middleware\UseRequestLocale;
use App\Http\Resources\Dashboard\HrDashboardResource;
use Illuminate\Support\Facades\Route;

// Route::post('/debug-device-token', [
//     \App\Http\Controllers\Notification\DeviceTokenController::class,
//     'storeToken',
// ])->middleware(['auth:api', EnsureApiSessionIsCurrent::class]);

Route::get('/health-check', function () {
    return response()->json([
        'status' => 'ok',
    ]);
});

Route::prefix('v1')->middleware(\App\Http\Middleware\CheckApiRequest::class)->group(function () {


    Route::get('gallery', [GalleryController::class, 'index']);
    Route::get('gallery/{photo}/image', [GalleryController::class, 'image'])->whereNumber('photo')->name('gallery.image');

    Route::prefix('auth')->group(function () {
        Route::get('password-policy', [AuthController::class, 'passwordPolicy']);
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth-public');
        Route::post('forgotPassword', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-public');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-public');
    });

    Route::prefix('training_program')->group(function () {
        Route::get('/', [TrainingProgramController::class, 'findAll']);
        Route::get('openProgram', [TrainingProgramController::class, 'openProgram'])
            ->middleware(['throttle:guest-open-program', \App\Http\Middleware\RequireApplicationSession::class]);
        Route::get('{training_program_id}', [TrainingProgramController::class, 'find']);
        Route::get('{training_program_id}/checkProgramStatus', [TrainingProgramController::class, 'checkProgramStatus'])
            ->middleware('throttle:guest-program-status');
    });






    Route::middleware(['auth:api', EnsureApiSessionIsCurrent::class, 'throttle:api-account'])->group(function () {



        Route::prefix('auth')->group(function () {
            Route::post('activity', [AuthController::class, 'activity'])->name('auth.activity');
            Route::get('logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::post('changePassword', [AuthController::class, 'changePassword'])->name('auth.change-password');
        });

        Route::prefix('profile/photo')->middleware('role:HR,SUPERVISOR,TRAINEE')
            ->controller(ProfilePhotoController::class)->group(function () {
                Route::get('/', 'show');
                Route::post('/', 'store')->middleware('throttle:12,1,photo-');
                Route::delete('/', 'destroy');
            });

        Route::prefix('notification')->group(function () {
            Route::post('/device-tokens', [DeviceTokenController::class, 'storeToken']);
            Route::delete('/device-tokens', [DeviceTokenController::class, 'deleteToken']);
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('myNotifications', [NotificationController::class, 'myNotifications']);
            Route::get('sentByMe', [NotificationController::class, 'index']);
            Route::get('{id}/destination', [NotificationController::class, 'destination'])->whereNumber('id');
            Route::get('unread-count', [NotificationController::class, 'unreadCount']);
            Route::patch('read-all', [NotificationController::class, 'markAllAsRead']);
            Route::patch('{id}/read', [NotificationController::class, 'markAsRead'])->whereNumber('id');

        });

        Route::prefix('hr/surveys')->middleware(['role:HR', UseRequestLocale::class])
            ->controller(HrSurveyController::class)->group(function () {
                Route::get('/', 'index');
                Route::post('/', 'store');
                Route::get('history', 'history');
                Route::get('history/{survey}', 'historyPreview')->whereNumber('survey');
                Route::get('eligible-count', 'eligibleCount');
                Route::prefix('{survey}')->where(['survey' => '[0-9]+'])->group(function () {
                    Route::get('/', 'show');
                    Route::put('/', 'update');
                    Route::delete('/', 'destroy');
                    Route::post('/', 'archive');
                    Route::post('clone', 'clone');
                    Route::post('publish', 'publish');
                    Route::post('unpublish', 'unpublish');
                    Route::patch('deadline', 'deadline');
                    Route::post('close', 'close');
                    Route::post('archive', 'archive');
                    Route::get('analytics', 'analytics');
                    Route::get('responses', 'responses');
                    Route::get('export', 'export');
                });
            });

        Route::prefix('trainee/surveys')->name('trainee.surveys.')
            ->middleware(['role:TRAINEE', UseRequestLocale::class])
            ->controller(TraineeSurveyController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::prefix('{id}')->where(['id' => '[0-9]+'])->group(function () {
                    Route::get('/', 'show')->name('show');
                    Route::put('draft', 'saveDraft')->name('draft');
                    Route::post('submit', 'submit')->name('submit');
                });
            });

        Route::prefix('certificates')->middleware('role:HR,TRAINEE')->group(function () {
            Route::prefix('templates')->middleware(['role:HR', UseRequestLocale::class])
                ->controller(\App\Http\Controllers\Certificate\CertificateTemplateController::class)->group(function () {
                    Route::get('/', 'index');
                    Route::post('/', 'store');
                    Route::get('assets', 'assets');
                    Route::get('fonts/{family}/{style}', 'font');
                    Route::post('backgrounds', 'upload')->middleware('throttle:12,1,certificate-background-');
                    Route::post('draft-background', 'draft');
                    Route::get('versions/{version}/background', 'background')->whereNumber('version');
                    Route::post('proof', 'proof')->middleware('throttle:12,1,certificate-proof-');
                    Route::get('{template}', 'show')->whereNumber('template');
                    Route::put('{template}', 'update')->whereNumber('template');
                    Route::post('{template}/duplicate', 'duplicate')->whereNumber('template');
                    Route::post('{template}/archive', 'archive')->whereNumber('template');
                });
            Route::get('/', [\App\Http\Controllers\Certificate\CertificateController::class, 'index']);
            Route::match(['get', 'put'], 'name', [\App\Http\Controllers\Certificate\CertificateIssuanceController::class, 'ownName'])
                ->middleware(['role:TRAINEE', UseRequestLocale::class]);
            Route::prefix('issuance')->middleware(['role:HR', UseRequestLocale::class])
                ->can('manage', \App\Models\Certificate::class)
                ->controller(\App\Http\Controllers\Certificate\CertificateIssuanceController::class)->group(function () {
                    Route::get('options', 'options');
                    Route::prefix('programs/{program}')->group(function () {
                        Route::get('roster', 'roster');
                        Route::post('plan', 'plan');
                        Route::post('confirm', 'confirm');
                        Route::post('retry', 'retry');
                        Route::post('name-window', 'open');
                        Route::put('trainees/{trainee}/name', 'manualName');
                        Route::put('trainees/{trainee}/exclusion', 'exclusion');
                    });
                });
            Route::prefix('archive/programs')->middleware(['role:HR', UseRequestLocale::class])
                ->can('manage', \App\Models\Certificate::class)
                ->controller(\App\Http\Controllers\Certificate\CertificateArchiveController::class)->group(function () {
                    Route::get('/', 'programs');
                    Route::get('{program}/certificates', 'certificates')->whereNumber('program');
                    Route::get('{program}/packages', 'packages')->whereNumber('program');
                    Route::post('{program}/packages', 'build')->whereNumber('program');
                    Route::post('{program}/packages/{package}/retry', 'retry')->whereNumber('program')->whereUuid('package');
                    Route::get('{program}/packages/{package}/download', 'download')->whereNumber('program')->whereUuid('package');
                });
            Route::post('trainees/{trainee}', [\App\Http\Controllers\Certificate\CertificateController::class, 'store'])->middleware(['role:HR', UseRequestLocale::class]);
            Route::get('{certificate}/preview', [\App\Http\Controllers\Certificate\CertificateController::class, 'preview']);
            Route::get('{certificate}/download', [\App\Http\Controllers\Certificate\CertificateController::class, 'download']);
        });

        Route::prefix('attendance')->middleware(UseRequestLocale::class)->group(function () {
            Route::get('absences', [AbsenceController::class, 'index'])->middleware('role:HR,SUPERVISOR,TRAINEE');
            Route::get('leaves', [VacationRequestController::class, 'approved'])->middleware('role:HR');
            Route::get('summary', [AttendanceRecordsController::class, 'summary'])->middleware('role:HR');
            Route::middleware('role:HR,SUPERVISOR')->group(function () {
                Route::get('options', [AttendanceRecordsController::class, 'options']);
                Route::get('trainees', [AttendanceRecordsController::class, 'index']);
                Route::get('trainees/{trainee}', [AttendanceRecordsController::class, 'show'])->whereNumber('trainee');
            });
        });

        Route::prefix('absence')->middleware(UseRequestLocale::class)->group(function () {
            Route::get('findAll', [AbsenceController::class, 'findAll']);
        });


        Route::middleware(['role:HR', UseRequestLocale::class])->group(function () {
            Route::get('hr/profile', [AuthController::class, 'hrProfile']);

            Route::prefix('hr/current')->group(function () {
                Route::get('surveys', [HrSurveyController::class, 'index'])->defaults('current', true);
                Route::get('english-score-imports', [EnglishScoreImportController::class, 'index'])->defaults('current', true);
                Route::get('previous-applicants', [ApplicationController::class, 'previous']);
                Route::get('applicants', [ApplicationController::class, 'findAll'])->defaults('current', true);
                Route::get('trainees', [TraineeController::class, 'findAll'])->defaults('current', true);
                Route::get('announcements', [AnnoncementController::class, 'getSentByMe'])->defaults('current', true);
                Route::get('assigned-applications', [ApplicationController::class, 'assignedAndQualifiedApplications'])->defaults('current', true);
                Route::get('interviews', [ApplicationController::class, 'interviewApplications'])->defaults('current', true);
                Route::get('interviews/{interview}/feedback', [ApplicationController::class, 'interviewFeedback'])->whereNumber('interview')->defaults('current', true);
                Route::get('evaluations', [EvaluationController::class, 'findAll'])->defaults('current', true);
                Route::prefix('attendance')->group(function () {
                    Route::get('summary', [AttendanceRecordsController::class, 'summary'])->defaults('current', true);
                    Route::get('options', [AttendanceRecordsController::class, 'options'])->defaults('current', true);
                    Route::get('trainees/{trainee}', [AttendanceRecordsController::class, 'show'])->whereNumber('trainee')->defaults('current', true);
                    Route::get('absences', [AbsenceController::class, 'index'])->defaults('current', true);
                    Route::get('leaves', [VacationRequestController::class, 'approved'])->defaults('current', true);
                });
            });

            Route::prefix('hr/historical-records/{program}')->where(['program' => '[0-9]+', 'record' => '[0-9]+'])
                ->controller(\App\Http\Controllers\Training\HistoricalRecordsController::class)->group(function () {
                    Route::get('/', 'overview');
                    Route::get('application-form', 'applicationForm');
                    Route::get('applicants/{record}/attachments/{type}', 'attachment');
                    Route::get('certificates/{record}/file/{action}', 'certificateFile')->whereIn('action', ['preview', 'download']);
                    Route::get('english-score-imports', 'englishScoreImports');
                    Route::get('english-score-imports/{record}/rows', 'englishScoreRows');
                    Route::get('english-score-imports/{record}/exceptions', 'englishScoreExceptions');
                    Route::get('{kind}', 'index');
                    Route::get('{kind}/{record}', 'show');
                });

            Route::prefix('position-definitions')->middleware(UseRequestLocale::class)
                ->where(['definition' => '[1-9][0-9]*'])->controller(PositionDefinitionController::class)->group(function () {
                    Route::get('/', 'index');
                    Route::post('/', 'save');
                    Route::patch('{definition}', 'save');
                    Route::post('{definition}/archive', 'archive');
                });
            Route::prefix('training-programs/{program}/matching')
                ->where(['program' => '[0-9]+', 'run' => '[0-9]+', 'position' => '[0-9]+', 'application' => '[0-9]+'])
                ->middleware(UseRequestLocale::class)
                ->group(function () {
                    Route::match(['get', 'post'], 'terminology', MatchingTerminologyController::class)
                        ->middleware('throttle:60,1,matching-terminology-');
                    Route::get('positions/{position}/applicants', [MatchingRecommendationController::class, 'applicants']);
                    Route::get('recommendations/{application}', MatchingRecommendationController::class);
                    Route::controller(MatchingReviewController::class)->group(function () {
                        Route::post('assessments', 'store')->middleware('throttle:10,1,matching-assess-');
                        Route::get('reviews', 'index');
                        Route::post('reviews/search', 'index');
                        Route::get('reviews/{case}/suggestions', 'suggestions')->whereNumber('case')
                            ->middleware('throttle:30,1,matching-suggestions-');
                        Route::get('reviews/{case}', 'show')->whereNumber('case');
                        Route::post('reviews/{case}/{action}', 'decide')->whereNumber('case')
                            ->whereIn('action', ['approve', 'decline', 'reopen']);
                    });
                    Route::controller(MatchingAllocationController::class)->group(function () {
                        Route::get('runs', 'index');
                        Route::post('runs', 'store')->middleware('throttle:10,1,matching-run-');
                        Route::get('runs/{run}', 'show');
                        Route::put('locks/{application}', 'lock');
                        Route::delete('locks/{application}', 'unlock');
                    });
                    Route::controller(MatchingPositionController::class)->group(function () {
                        Route::get('positions', 'index');
                        Route::post('positions', 'store');
                        Route::get('positions/{position}/sync', 'preview');
                        Route::post('positions/{position}/sync', 'sync');
                        Route::patch('positions/{position}', 'update');
                        Route::delete('positions/{position}', 'destroy');
                        Route::post('positions/{position}/retry', 'retry')->middleware('throttle:10,1,matching-retry-');
                    });
                });
            Route::prefix('training_program/{program}/applicant-exports')
                ->where(['program' => '[0-9]+', 'snapshot' => '[0-9A-HJKMNP-TV-Z]{26}'])
                ->middleware(UseRequestLocale::class)
                ->controller(\App\Http\Controllers\Training\ApplicantExportController::class)->group(function () {
                    Route::get('/', 'index');
                    Route::post('/', 'store')->middleware('throttle:10,1,export-start-');
                    Route::post('{snapshot}/retry', 'retry')->middleware('throttle:10,1,export-retry-');
                    Route::post('{snapshot}/cancel', 'cancel');
                    Route::get('{snapshot}/manifest', 'manifest');
                    Route::get('{snapshot}/report', 'report')->middleware('throttle:10,1,export-report-');
                });

            Route::post('gallery', [GalleryController::class, 'store']);
            Route::patch('gallery/{photo}', [GalleryController::class, 'update'])->whereNumber('photo');
            Route::delete('gallery/{photo}', [GalleryController::class, 'destroy'])->whereNumber('photo');

            Route::get('dashboard/hr', [DashboardController::class, 'HR']);
            Route::get('dashboard/hr/overview', [DashboardController::class, 'overview'])->middleware(UseRequestLocale::class);
            Route::prefix('dashboard/hr/analytics')->controller(DashboardController::class)->group(function () {
                Route::get('/', 'administrative');
                Route::get('options', 'administrativeOptions');
                Route::get('supervisors', 'administrativeSupervisors');
            });
            Route::get('dashboard/hr/programs/{program}', [DashboardController::class, 'program'])->whereNumber('program')->middleware(UseRequestLocale::class);
            Route::prefix('dashboard/hr/executive')->controller(DashboardController::class)->group(function () {
                Route::get('overview', 'executive');
                Route::get('options', 'executiveOptions');
                Route::get('departments/{department}', 'executiveDepartment')->whereNumber('department');
            });
            Route::get('dashboard/hr/programs/{program}/history/{kind}', [\App\Http\Controllers\Dashboard\ProgramHistoryController::class, 'index'])->whereNumber('program')->middleware(UseRequestLocale::class);
            Route::get('/reports/training_cycle', [DashboardController::class, 'trainingCycle',]);
            Route::get('evaluation/allEvaluations',[EvaluationController::class,'findAll']);
            Route::prefix('training_program')->middleware(UseRequestLocale::class)->group(function () {
                Route::get('management/list', [TrainingProgramController::class, 'management']);
                Route::get('{training_program_id}/application-form', [ApplicationFormController::class, 'show']);
                Route::put('{training_program_id}/application-form', [ApplicationFormController::class, 'save'])
                    ->middleware(UseRequestLocale::class);
                Route::post('{training_program_id}/application-form/publish', [ApplicationFormController::class, 'publish'])
                    ->middleware(UseRequestLocale::class);
                Route::post('/', [TrainingProgramController::class, 'store']);
                Route::put('{training_program_id}', [TrainingProgramController::class, 'update']);
                Route::get('{program}/archive-readiness', [TrainingProgramController::class, 'archiveReadiness'])->whereNumber('program');
                Route::post('{training_program_id}/archive', [TrainingProgramController::class, 'archive']);
                Route::post('{training_program_id}/restore', [TrainingProgramController::class, 'restore']);
                Route::delete('{training_program_id}', [TrainingProgramController::class, 'delete']);
            });

            Route::prefix('english-score-imports')->middleware(UseRequestLocale::class)->group(function () {
                Route::get('/', [EnglishScoreImportController::class, 'index']);
                Route::get('template', [EnglishScoreImportController::class, 'template']);
                Route::post('preview', [EnglishScoreImportController::class, 'preview'])->middleware('throttle:10,1,english-preview-');
                Route::post('{id}/confirm', [EnglishScoreImportController::class, 'confirm'])->whereNumber('id');
                Route::get('{id}/rows', [EnglishScoreImportController::class, 'rows'])->whereNumber('id');
                Route::get('{id}/exceptions', [EnglishScoreImportController::class, 'downloadExceptions'])->whereNumber('id');
            });

            Route::prefix('application')->group(function () {
                Route::get('/', [ApplicationController::class, 'findAll']);
                Route::post('{application_id}/answers', [ApplicationController::class, 'supplement'])->whereNumber('application_id');
                Route::post('{application_id}/reuse', [ApplicationController::class, 'reuse'])->whereNumber('application_id');
                Route::post('{application_id}/admit-recognized', [ApplicationController::class, 'admitRecognized'])->whereNumber('application_id');
                Route::get('assignedAndQualifiedApplications', [ApplicationController::class, 'assignedAndQualifiedApplications']);
                Route::get('interviewApplications', [ApplicationController::class, 'interviewApplications']);
                Route::get('interviews/{interview}/feedback', [ApplicationController::class, 'interviewFeedback'])
                    ->whereNumber('interview')->middleware(UseRequestLocale::class);
                Route::controller(EnrollmentPlacementController::class)->where(['application_id' => '[1-9][0-9]*'])->group(function () {
                    Route::post('{application_id}/activate', 'activate');
                    Route::get('{application_id}/placement', 'show');
                    Route::put('{application_id}/placement', 'update');
                });
                Route::get('activateTrainee/{application_id}', [ApplicationController::class, 'activateTrainee'])->name('applications.activate')
                    ->middleware(UseRequestLocale::class);
                Route::get('{application_id}/assign/{trainer_id}', [ApplicationController::class, 'assignApplication'])->name('applications.assign');
                Route::post('{application_id}/interview', [ApplicationController::class, 'scheduleInterview'])
                    ->middleware(UseRequestLocale::class);
                Route::patch('{application_id}/interview/{interview_id}', [ApplicationController::class, 'rescheduleInterview'])
                    ->whereNumber(['application_id', 'interview_id'])->middleware(UseRequestLocale::class);
                Route::patch('{application_id}/interview/{interview_id}/cancel', [ApplicationController::class, 'cancelInterview'])
                    ->whereNumber(['application_id', 'interview_id'])->middleware(UseRequestLocale::class);
                Route::get('acceptOrRejectApplicant/{application_id}/{type}', [ApplicationController::class, 'acceptOrRejectApplicant'])->name('applications.decision');
                Route::delete('{application_id}', [ApplicationController::class, 'delete']);
            });

            Route::prefix('trainer')->group(function () {
                Route::get('/', [TrainerController::class, 'findAll']);
                Route::post('/', [TrainerController::class, 'store']);
                Route::get('{trainer_id}/trainees', [TrainerController::class, 'trainees'])->whereNumber('trainer_id');
                Route::get('{trainer_id}', [TrainerController::class, 'find']);
                Route::put('{trainer_id}', [TrainerController::class, 'update']);
                Route::delete('{trainer_id}', [TrainerController::class, 'delete']);
            });

            Route::prefix('department')->group(function () {
                Route::get('/', [DepartmentController::class, 'findAll']);
                Route::post('/', [DepartmentController::class, 'store']);
                Route::get('{department_id}', [DepartmentController::class, 'find']);
                Route::put('{department_id}', [DepartmentController::class, 'update']);
                Route::delete('{department_id}', [DepartmentController::class, 'delete']);
            });

            Route::prefix('trainee')->group(function () {
                Route::get('/', [TraineeController::class, 'findAll']);
                Route::post('fire/{trainee_id}', [TraineeController::class, 'fireTrainee']);
            });

            Route::prefix('announcement')->group(function () {
                Route::post('hrSendAnnouncement', [AnnoncementController::class, 'hrSendAnnouncement']);
                Route::put('{announcement}', [AnnoncementController::class, 'update'])->whereNumber('announcement');
                Route::delete('{announcement}', [AnnoncementController::class, 'destroy'])->whereNumber('announcement');
            });

        });

        Route::middleware(['role:SUPERVISOR', UseRequestLocale::class])->group(function () {
            Route::get('dashboard/trainer', [DashboardController::class, 'trainer']);
            Route::get('supervisor/profile', [TrainerController::class, 'getProfile']);
            Route::patch('supervisor/profile', [TrainerController::class, 'updateJobTitle']);
            Route::prefix('application/trainer')->group(function () {
                Route::get('assigned', [ApplicationController::class, 'trainerApplications']);
                Route::get('interview', [ApplicationController::class, 'trainerInterviews']);
                Route::get('{application_id}/{type}', [ApplicationController::class, 'trainerAcceptOrRejectApplicant'])->name('applications.trainer-decision');
                Route::patch('{interview_id}/interview/result', [ApplicationController::class, 'setInterviewResult'])
                    ->whereNumber('interview_id')->middleware(UseRequestLocale::class);
            });

            Route::prefix('program')->group(function () {
                Route::get('ownedPrograms', [ProgramController::class, 'ownedPrograms']);
                Route::post('/', [ProgramController::class, 'store']);
                Route::get('task-candidates', [ProgramController::class, 'taskCandidates']);
                Route::get('{program_id}/task-candidates', [ProgramController::class, 'taskCandidates'])->whereNumber('program_id');
                Route::get('{program_id}', [ProgramController::class, 'find']);
                Route::put('{program_id}', [ProgramController::class, 'update']);
                Route::put('{programId}/date-reviews/{revision}', [ProgramController::class, 'reviewDates'])->whereNumber(['programId', 'revision']);
            });

            Route::get('trainee/trainer', [TraineeController::class, 'myTrainees']);
            Route::get('trainee/trainer/roster', [TraineeController::class, 'supervisorRoster']);

            Route::prefix('task')->group(function () {
                Route::get('{milestone_id}',[TaskController::class, 'findAll'])->whereNumber('milestone_id');
                Route::get('{milestone_id}/{task_id}',[TaskController::class, 'findInMilestone'])->whereNumber(['milestone_id', 'task_id']);
                Route::post('{milestone_id}/tasks', [TaskController::class, 'store']);
                Route::put('tasks/{task}', [TaskController::class, 'update']);
                Route::delete('tasks/{task}', [TaskController::class, 'delete']);
                Route::post('tasks/{task_id}/feedback', [TaskController::class, 'addTaskFeedback']);
            });

            Route::prefix('evaluation')->middleware(UseRequestLocale::class)->group(function () {
                Route::get('trainee/{trainee_id}/form', [EvaluationController::class, 'initialForm'])->whereNumber('trainee_id');
                Route::get('reevaluation_requests/{request_id}/form', [EvaluationController::class, 'reevaluationForm'])->whereNumber('request_id');
                Route::post('trainee/{trainee_id}', [EvaluationController::class, 'store']);
                Route::get('trainer/reevaluation_requests', [EvaluationController::class, 'reevaluationRequests']);
                Route::patch('reevaluation_requests/{request_id}/decision', [EvaluationController::class, 'decide']);
                Route::get('myEvaluations', [EvaluationController::class, 'myEvaluations']);
                Route::get('trainer/roster', [EvaluationController::class, 'supervisorRoster']);
            });
            Route::prefix('vacation_request')->middleware(UseRequestLocale::class)->group(function () {
                Route::patch('decide/{request_id}',[VacationRequestController::class, 'decide']);
                Route::get('listForTrainer', [VacationRequestController::class, 'listForTrainer']);
                Route::patch('{request_id}/cancel-approved', [VacationRequestController::class, 'cancelApproved'])->whereNumber('request_id');
            });

            Route::prefix('absence')->middleware(UseRequestLocale::class)->group(function () {
                Route::get('eligible-trainees', [AbsenceController::class, 'eligibleTrainees']);
                Route::post('recordAbsence/{trainee_id}', [AbsenceController::class, 'recordAbsence']);
                Route::patch('{absence}', [AbsenceController::class, 'update'])->whereNumber('absence');
                Route::delete('{absence}', [AbsenceController::class, 'delete'])->whereNumber('absence');
            });
            Route::prefix('announcement')->group(function () {
                Route::post('trainerSendAnnouncement', [AnnoncementController::class, 'trainerSendAnnouncement']);
            });

        });

        Route::middleware('role:HR,SUPERVISOR')->group(function () {
            Route::prefix('evaluation')->group(function () {
                Route::get('trainee/{trainee_id}', [EvaluationController::class, 'showTrainee']);
            });
            Route::prefix('trainee')->group(function () {
                Route::get('{trainee_id}', [TraineeController::class, 'find']);
            });

            Route::prefix('announcement')->group(function () {
                Route::get('getSentByMe', [AnnoncementController::class, 'getSentByMe']);
            });

        });

        Route::middleware('role:SUPERVISOR,TRAINEE')->group(function () {
            Route::prefix('task')->group(function () {
                Route::get('{milestone_id}/tasks', [TaskController::class, 'findAll']);
                Route::get('tasks/{task}', [TaskController::class, 'find']);
                Route::get('{evidence_id}/download/{fileIndex?}', [TaskController::class, 'downloadEvidence'])->whereNumber(['evidence_id', 'fileIndex'])->name('evidences.download');
            });
        });


        Route::middleware('role:TRAINEE')->group(function () {
            Route::get('dashboard/trainee', [DashboardController::class, 'trainee']);
            Route::prefix('task')->group(function () {
                Route::post('tasks/{task_id}/start', [TaskController::class, 'startTask']);
                Route::post('tasks/{task_id}/evidence', [TaskController::class, 'addEvidence']);
            });

            Route::prefix('evaluation')->middleware(UseRequestLocale::class)->group(function () {
                Route::get('me', [EvaluationController::class, 'myEvaluation']);
                Route::post('me/reevaluation_request', [EvaluationController::class, 'requestReevaluate']);
            });
             Route::get('myProgram', [ProgramController::class, 'myProgram']);

            Route::prefix('vacation_request')->middleware(UseRequestLocale::class)->group(function () {
                Route::post('/',[VacationRequestController::class, 'store']);
                Route::delete('/{request_id}',[VacationRequestController::class, 'cancel']);
                Route::get('listForTrainee', [VacationRequestController::class, 'listForTrainee']);
                Route::put('update/{request_id}', [VacationRequestController::class, 'update']);

            });

            Route::prefix('announcement')->group(function () {
                Route::get('traineeAnnouncements', [AnnoncementController::class, 'traineeAnnouncements']);
            });
            Route::get('/profile', [TraineeController::class, 'getProfile']);


        });

        Route::prefix('application')->group(function () {
            Route::get('{application_id}/attachments/{type}', [ApplicationController::class, 'downloadAttachment'])
                ->middleware('role:HR,SUPERVISOR,TRAINEE')
                ->name('applications.attachments.download')->whereNumber('application_id');
            Route::middleware('role:HR,SUPERVISOR')->group(function () {
                Route::get('{application_id}', [ApplicationController::class, 'find'])->whereNumber('application_id');
                Route::get('{application_id}/answers', [ApplicationController::class, 'answers'])->whereNumber('application_id');
            });
        });

        Route::prefix('vacation_request')->middleware(UseRequestLocale::class)->group(function () {
            Route::get('find/{request_id}',[VacationRequestController::class, 'find']);
        });

    });
    Route::prefix('applicant-export-downloads/{snapshot}/{artifact}')
        ->where(['snapshot' => '[0-9A-HJKMNP-TV-Z]{26}', 'artifact' => '[0-9]+'])
        ->middleware([\App\Http\Middleware\UseApplicantExportToken::class, 'auth:api', EnsureApiSessionIsCurrent::class, 'throttle:api-account', 'role:HR'])
        ->controller(\App\Http\Controllers\Training\ApplicantExportDownloadController::class)->group(function () {
            Route::post('authorize', 'authorizeDownload')->name('applicant-exports.authorize');
            Route::post('ticket', 'redeem')->name('applicant-exports.ticket');
            Route::get('download', 'download')->name('applicant-exports.download');
        });

    Route::prefix('application')->group(function () {
        Route::post('verify', [ApplicationController::class, 'verify'])
            ->middleware([UseRequestLocale::class, 'throttle:guest-application', \App\Http\Middleware\VerifyApplicationTurnstile::class]);
        Route::post('/', [ApplicationController::class, 'store'])
            ->middleware([UseRequestLocale::class, 'throttle:guest-application', \App\Http\Middleware\RequireApplicationSession::class]);
    });


});
