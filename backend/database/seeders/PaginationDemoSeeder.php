<?php

namespace Database\Seeders;

use App\Enums\ApplicationStatus;
use App\Enums\City;
use App\Enums\EvaluationRequestStatus;
use App\Enums\FormQuestionType;
use App\Enums\SurveyStatus;
use App\Enums\TraineeStatus;
use App\Enums\TrainingProgramStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\Announcement;
use App\Models\AnnouncementAudience;
use App\Models\Application;
use App\Models\ApplicationAssign;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\GalleryPhoto;
use App\Models\Interview;
use App\Models\Milestone;
use App\Models\Program;
use App\Models\ReevaluationRequest;
use App\Models\Role;
use App\Models\Survey;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Policies\SurveyPolicy;
use App\Services\Certificate\CertificateStorage;
use App\Services\Certificate\CertificateTemplates;
use App\Services\Evaluation\EvaluationLifecycle;
use App\Services\Gallery\GalleryImage;
use App\Services\Surveys\SurveyBuilder;
use App\Services\Training\CurrentProgramRecords;
use App\Services\Training\TrainingProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;
use Throwable;

// Temporary, manual fixtures. Targets are one row beyond page one.
final class PaginationDemoSeeder extends Seeder
{
    private const TABLE = 11;

    private const DOMAIN = '@pagination.example.test';

    private const VECTORS = ['skills' => [1.0], 'academic' => [1.0], 'practical' => [1.0]];

    private const MATCHING_FIELDS = [
        'extraction_status' => 'completed', 'embedding_model_version' => 'pagination-demo',
        'cv_embeddings' => self::VECTORS, 'cv_structured_data' => ['skills' => ['Testing']],
    ];

    private array $files = [];

    private ?string $password = null;

    private CarbonImmutable $today;

    private User $hr;

    private Trainer $trainer;

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('PaginationDemoSeeder requires APP_ENV=local.');
        }

        $this->today = CarbonImmutable::today(TrainingProgram::TIMEZONE);
        $this->password = null;
        $this->files = [];
        try {
            DB::transaction(function () {
                $this->people();
                $active = $this->activeCycle();
                $recruitment = app(TrainingProgramService::class)->upcomingTrainingProgram();
                if (! $recruitment || $recruitment->application_start_date->toDateString() > $this->today->toDateString()) {
                    $this->command->warn('No eligible recruitment cycle selected by the supervisor API. Skipped recruitment fixtures.');
                } else {
                    $this->recruitment($recruitment);
                }
                $trainee = $this->roster($active);
                $this->plans($active, $trainee);
                $this->communications($active, $trainee);
                $this->history($trainee);
                $this->media();
                $this->command->info("HR {$this->hr->email}, supervisor {$this->trainer->user->email}, trainee {$trainee->user->email}");
            });
        } catch (Throwable $error) {
            foreach ($this->files as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }
            throw $error;
        }
        if ($this->password !== null) {
            $this->command->info("New demo accounts only: {$this->password}");
        }
    }

    private function account(UserRole $role, ?TrainingProgram $completed = null): User
    {
        $user = User::factory()->create([
            'name' => 'Demo '.fake()->name(), 'email' => Str::uuid().self::DOMAIN,
            'password' => $this->password ??= Str::password(20), 'phone_number' => fake()->unique()->numerify('09########'),
            'status' => $completed ? UserStatus::INACTIVE : UserStatus::ACTIVE,
            'training_completion_program_id' => $completed?->id,
        ]);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role->value]), ['assigned_at' => now()]);

        return $user;
    }

    private function people(): void
    {
        // DepartmentFactory has only six unique names.
        for ($i = Department::count(); $i < 13; $i++) {
            Department::create(['name' => 'Demo '.Str::random(10), 'location' => City::DAMASCUS->value]);
        }
        $this->hr = User::whereRelation('roles', 'role', UserRole::TRAINING_TEAM->value)
            ->where('status', UserStatus::ACTIVE)->first() ?? $this->account(UserRole::TRAINING_TEAM);
        $department = Department::firstOrFail();
        for ($i = Trainer::current()->count(); $i < self::TABLE; $i++) {
            Trainer::factory()->forDepartment($department)->forUser($this->account(UserRole::TRAINER))->create();
        }
        $this->trainer = Trainer::current()->whereHas('user.roles', fn ($q) => $q->where('role', UserRole::TRAINER))
            ->withCount('trainees')->orderByDesc('trainees_count')
            ->orderByDesc('id')->firstOrFail();
    }

    private function cycle(CarbonImmutable $registration, CarbonImmutable $start, CarbonImmutable $end): TrainingProgram
    {
        $registrationEnd = $registration->addDays(3)->min($start->subDay());
        foreach ([['application_start_date', 'application_end_date', $registration, $registrationEnd],
            ['start_date', 'end_date', $start, $end]] as [$from, $to, $first, $last]) {
            if (TrainingProgram::visible()->whereDate($from, '<=', $last)->whereDate($to, '>=', $first)->exists()) {
                throw new RuntimeException('Demo dates overlap an existing cycle. Use a separate local database.');
            }
        }
        $open = $this->today->betweenIncluded($registration, $registrationEnd);

        return TrainingProgram::factory()->create([
            'name' => 'Pagination '.$start->toDateString(), 'description' => 'Local pagination demo', 'application_start_date' => $registration->toDateString(),
            'application_end_date' => $registrationEnd->toDateString(), 'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(), 'registration_has_opened' => $registration <= $this->today,
            'status' => $open ? TrainingProgramStatus::OPEN : TrainingProgramStatus::CLOSED,
            'completed_on' => $end < $this->today ? $end->addDay()->toDateString() : null,
        ]);
    }

    private function activeCycle(): TrainingProgram
    {
        $active = TrainingProgram::operational()->whereDate('start_date', '<=', $this->today)->first()
            ?? $this->cycle($this->today->subDays(30), $this->today->subDays(15), $this->today->addDays(5));
        if (! TrainingProgram::operational()->whereDate('application_start_date', '<=', $this->today)
            ->whereDate('application_end_date', '>=', $this->today)->exists()) {
            $start = $this->nextStart();
            $registration = $this->today->subDay();
            if (TrainingProgram::visible()->whereDate('application_end_date', $registration)->exists()) {
                $registration = $this->today;
            }
            $this->cycle($registration, $start, $start->addDays(20));
        }

        return $active;
    }

    private function nextStart(): CarbonImmutable
    {
        return CarbonImmutable::parse(TrainingProgram::max('end_date'), TrainingProgram::TIMEZONE)
            ->max($this->today)->addDays(14);
    }

    private function application(TrainingProgram $cycle, ApplicationStatus $status, array $attributes = []): Application
    {
        return Application::factory()->forProgram($cycle)->create($attributes + [
            'status' => $status, 'gpa' => 85, 'english_test_score' => 80, 'email' => Str::uuid().self::DOMAIN,
            'phone_number' => fake()->unique()->numerify('09########'),
        ]);
    }

    private function recruitment(TrainingProgram $cycle): void
    {
        // Never mix offline demo vectors with a live matching index or an in-flight run.
        $demoMatching = ! AllocationRun::forProgram($cycle->id)->inProgress()->exists()
            && ! $cycle->positions()->where(fn ($q) => $q->whereNull('embedding_model_version')
                ->orWhere('embedding_model_version', '!=', 'pagination-demo'))->exists()
            && ! $cycle->applications()->whereNotNull('embedding_model_version')
                ->where('embedding_model_version', '!=', 'pagination-demo')->exists();
        $assigned = $cycle->applications()->assignedTo($this->trainer)->count();
        $interviews = $this->trainer->interviews()->whereNull('cancelled_at')
            ->whereRelation('application', 'training_program_id', $cycle->id)->count();
        $slot = now()->addDay()->startOfHour()->max($this->trainer->interviews()->max('end_time'))->addHour();
        foreach ([ApplicationStatus::ASSIGNED->value => $assigned, ApplicationStatus::FOR_INTERVIEW->value => $interviews] as $status => $count) {
            for ($i = $count; $i < self::TABLE; $i++) {
                $interview = $status === ApplicationStatus::FOR_INTERVIEW->value;
                $application = $this->application($cycle, ApplicationStatus::from($status), ($interview || ! $demoMatching) ? [] : self::MATCHING_FIELDS);
                ApplicationAssign::factory()->create([
                    'trainer_id' => $this->trainer->id, 'application_id' => $application->id,
                    'status' => ApplicationStatus::ASSIGNED,
                ]);
                if ($interview) {
                    Interview::factory()->create([
                        'trainer_id' => $this->trainer->id, 'application_id' => $application->id,
                        'time' => $slot->copy(), 'end_time' => $slot->copy()->addHour(), 'duration_minutes' => 60,
                        'evaluation' => null, 'interview_note' => null,
                    ]);
                    $slot->addHour();
                }
            }
        }
        if ($demoMatching) {
            $this->matching($cycle);
        } else {
            $this->command->warn('Skipped matching fixtures to preserve the existing index or active run.');
        }
    }

    private function matching(TrainingProgram $cycle): void
    {
        $positions = $cycle->positions()->get();
        $locks = AllocationLock::where('program_id', $cycle->id)->count();
        $candidates = $cycle->applications()->where('embedding_model_version', 'pagination-demo')->get();
        for ($i = $candidates->count(); $i < self::TABLE; $i++) {
            $candidates->push($this->application($cycle, ApplicationStatus::PENDING, self::MATCHING_FIELDS));
        }
        $snapshot = [];
        $results = [];
        for ($i = $positions->count(); $i < self::TABLE; $i++) {
            $position = $cycle->positions()->make([
                'department_id' => $this->trainer->department_id, 'title' => 'Demo position '.($i + 1),
                'min_seats' => 2, 'max_seats' => 3,
            ]);
            $position->embedding_revision = Str::uuid();
            $position->embedding_status = 'completed';
            $position->embedding_model_version = 'pagination-demo';
            $position->embeddings = self::VECTORS;
            // Keep the local snapshot offline. The observer would dispatch a remote embedding job.
            $position->saveQuietly();
            $positions->push($position);
        }
        foreach ($positions as $position) {
            $candidate = $candidates->shift();
            if ($locks < self::TABLE && $candidate && ! AllocationLock::where('application_id', $candidate->id)->exists()
                && AllocationLock::where('position_id', $position->id)->count() < $position->max_seats) {
                AllocationLock::create(['program_id' => $cycle->id, 'application_id' => $candidate->id,
                    'position_id' => $position->id, 'locked_by' => $this->hr->id]);
                $locks++;
            }
            if (! $candidate) {
                continue;
            }
            $results[] = [
                'application_id' => $candidate->id, 'application_name' => $candidate->full_name,
                'position_id' => $position->id, 'position_title' => $position->title, 'score' => 0.8,
                'score_breakdown' => array_fill_keys(array_keys(AllocationRun::SCORING_CONFIGURATION['weights']), 0.8),
                'alternatives' => [], 'explanation' => ['supporting_evidence' => [], 'missing_requirements' => [], 'uncertainty' => null],
                'uncertainty_flag' => false, 'is_locked' => true, 'review_reasons' => [], 'disqualification_summary' => (object) [],
            ];
            $snapshot[] = ['position_id' => $position->id, 'position_title' => $position->title,
                'min_seats' => 2, 'max_seats' => 3, 'assigned_count' => 1, 'deficit' => 1];
        }
        if ($locks < self::TABLE || count($snapshot) < self::TABLE) {
            $this->command->warn('Existing matching data retained. Only demo positions and candidates are used for demo locks and snapshots.');
        } elseif (! AllocationRun::forProgram($cycle->id)->get()->contains(fn ($run) => count($run->unfilled_positions ?? []) >= self::TABLE)) {
            $run = AllocationRun::create([
                'program_id' => $cycle->id, 'created_by' => $this->hr->id, 'status' => 'completed',
                'weights_version' => AllocationRun::WEIGHTS_VERSION, 'scoring_configuration' => AllocationRun::SCORING_CONFIGURATION,
                'model_version' => 'pagination-demo', 'solver_status' => 'OPTIMAL', 'finished_at' => now(),
                'counts' => ['applications' => count($results), 'assigned' => count($results), 'unassigned' => 0, 'needs_review' => 0],
                'position_titles' => array_column($snapshot, 'position_title', 'position_id'), 'unfilled_positions' => $snapshot,
            ]);
            $run->results()->createMany($results);
        }
    }

    private function enrollment(TrainingProgram $cycle, bool $historical): Trainee
    {
        $user = $this->account(UserRole::TRAINEE, $historical ? $cycle : null);
        $application = $this->application($cycle, $historical ? ApplicationStatus::COMPLETED : ApplicationStatus::ACTIVE, [
            'full_name' => $user->name, 'email' => $user->email, 'phone_number' => $user->phone_number,
        ]);

        return Trainee::factory()->create([
            'application_id' => $application->id, 'trainer_id' => $this->trainer->id,
            'department_id' => $this->trainer->department_id, 'user_id' => $user->id,
            'status' => $historical ? TraineeStatus::COMPLETED : TraineeStatus::ACTIVE,
        ]);
    }

    private function roster(TrainingProgram $cycle): Trainee
    {
        $team = $this->trainer->trainees()->whereRelation('application', 'training_program_id', $cycle->id)
            ->where('status', TraineeStatus::ACTIVE)->whereRelation('user', 'status', UserStatus::ACTIVE)->get();
        $requests = $this->trainer->trainees()->whereHas('reevaluationRequest')
            ->whereHas('application', fn ($q) => $q->whereIn('training_program_id', CurrentProgramRecords::evaluationProgramIds()))->count();
        $canEvaluate = $this->today->gte($cycle->completionAt()->subDays(EvaluationLifecycle::GRACE_DAYS + 1));
        $needed = $canEvaluate ? max(0, self::TABLE - $requests) : 0;
        if (! $canEvaluate) {
            $this->command->warn('Evaluation window has not opened. Skipped current evaluation and request fixtures.');
        }
        while ($team->count() < self::TABLE || $needed > 0) {
            $person = $this->enrollment($cycle, false);
            $team->push($person);
            if ($needed > 0) {
                $this->evaluation($person, $cycle, false);
                $needed--;
            }
        }

        return $team->first(fn ($row) => str_ends_with($row->user->email, self::DOMAIN)) ?? $team->first();
    }

    private function evaluation(Trainee $person, TrainingProgram $cycle, bool $historical): void
    {
        $date = $historical ? $cycle->end_date->copy()->subDay() : now();
        $evaluation = Evaluation::factory()->create([
            'trainee_id' => $person->id, 'trainer_id' => $this->trainer->id,
            'created_at' => $date, 'overall_rating' => 4, 'score' => 80,
        ]);
        ReevaluationRequest::factory()->create([
            'evaluation_id' => $evaluation->id, 'trainee_id' => $person->id, 'trainer_id' => $this->trainer->id,
            'created_at' => $date, 'status' => $historical ? EvaluationRequestStatus::EXPIRED : EvaluationRequestStatus::PENDING,
            'decision_note' => null, 'reason' => 'Please review my demo evaluation.',
        ]);
    }

    private function plan(TrainingProgram $cycle): Program
    {
        $existing = $this->trainer->programs()->where('training_program_id', $cycle->id)->first();
        if ($existing) {
            return $existing;
        }
        $plan = Program::factory()->create([
            'title' => 'Demo plan '.$cycle->id, 'description' => 'Local pagination demo',
            'trainer_id' => $this->trainer->id, 'department_id' => $this->trainer->department_id,
            'training_program_id' => $cycle->id, 'deadline' => $cycle->end_date->copy()->subDay()->toDateString(),
        ]);
        Milestone::factory()->create(['program_id' => $plan->id, 'description' => 'Demo phase']);

        return $plan;
    }

    private function plans(TrainingProgram $active, Trainee $trainee): void
    {
        $plan = $active->end_date->toDateString() > $this->today->addDay()->toDateString() ? $this->plan($active) : null;
        $deadline = $plan ? CarbonImmutable::parse($plan->deadline)->min($active->end_date)->subHour() : null;
        if ($deadline?->isFuture()) {
            $phase = $plan->milestones()->withCount(['tasks' => fn ($q) => $q->where('trainee_id', $trainee->id)])
                ->orderByDesc('tasks_count')->firstOrFail();
            for ($i = $phase->tasks_count; $i < 10; $i++) {
                Task::factory()->create([
                    'milestone_id' => $phase->id, 'trainee_id' => $trainee->id, 'priority' => 2,
                    'name' => 'Demo task '.($i + 1), 'assignment_group_id' => Str::uuid(), 'deadline' => $deadline,
                ]);
            }
        } else {
            $this->command->warn('No future task deadline available for this plan.');
        }
        $plans = $this->trainer->programs()->whereHas('trainingProgram', fn ($q) => $q->operational());
        $available = TrainingProgram::operational()->whereDate('end_date', '>', $this->today->addDay())
            ->whereNotIn('id', $plans->pluck('training_program_id'))->get();
        for ($i = $plans->count(); $i < 5; $i++) {
            $start = $this->nextStart();
            $cycle = $available->shift() ?? $this->cycle($start->subDays(10), $start, $start->addDays(20));
            $this->plan($cycle);
        }
    }

    private function communications(TrainingProgram $cycle, Trainee $trainee): void
    {
        $received = Announcement::whereRelation('audiences', 'audience_id', $trainee->user_id)
            ->where(fn ($q) => $q->whereNull('training_program_id')->orWhereHas('trainingProgram', fn ($p) => $p->operational()))->count();
        $other = $this->trainer->trainees()->whereRelation('application', 'training_program_id', $cycle->id)
            ->where('status', TraineeStatus::ACTIVE)->whereKeyNot($trainee->id)
            ->whereRelation('user', 'email', 'like', '%'.self::DOMAIN)->value('user_id');
        foreach ([$this->hr, $this->trainer->user] as $sender) {
            $sent = Announcement::where('publisher_id', $sender->id)
                ->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id'))->count();
            $needed = max(9 - $sent, 9 - $received);
            for ($i = 0; $i < $needed; $i++) {
                $item = Announcement::factory()->create(['publisher_id' => $sender->id, 'training_program_id' => $cycle->id]);
                AnnouncementAudience::factory()->create([
                    'announcement_id' => $item->id, 'audience_id' => $received >= 9 && $other ? $other : $trainee->user_id, 'read' => false,
                ]);
                $received++;
            }
        }

        // Closed, non-archived surveys are visible in all three lists.
        $visible = app(SurveyPolicy::class)->visibleSurveys($trainee->user)->count();
        $history = app(SurveyBuilder::class)->history($cycle->id, 'same')->count();
        $current = Survey::where('training_program_id', $cycle->id)->where('status', '!=', SurveyStatus::ARCHIVED)->count();
        $opened = now()->subDays(2);
        for ($i = min($visible, $history, $current); $i < 11; $i++) {
            $survey = Survey::create([
                'training_program_id' => $cycle->id, 'created_by' => $this->hr->id, 'title' => 'Demo survey '.($i + 1),
                'status' => SurveyStatus::CLOSED, 'published_at' => $opened, 'opens_at' => $opened, 'closes_at' => $opened->copy()->addDay(),
            ]);
            $survey->questions()->create(['prompt' => 'What did you learn?', 'type' => FormQuestionType::Text, 'display_order' => 1, 'max_length' => 500]);
            $survey->recipients()->create([
                'trainee_id' => $trainee->id, 'user_id' => $trainee->user_id, 'enrolled_at' => $opened,
                'department_snapshot_id' => $trainee->department_id, 'department_snapshot_name' => $trainee->department->name,
            ]);
        }
    }

    private function history(Trainee $trainee): void
    {
        $past = $this->trainer->trainees()->whereHas('reevaluationRequest')->with('application.trainingProgram')
            ->get()->filter(fn ($row) => EvaluationLifecycle::historical($row->application->trainingProgram));
        $archive = TrainingProgram::whereHas('certificates', fn ($q) => $q->issued())->count();
        // Legacy certificates predate batches and are unique by owner and past program.
        $personal = max(0, self::TABLE - $trainee->certificates()->issued()->count());
        if ($personal && ! str_ends_with($trainee->user->email, self::DOMAIN)) {
            $this->command->warn('Skipped legacy certificates for an existing non-demo trainee.');
            $personal = 0;
        }
        $count = max(0, 13 - $archive, $personal, 7 - TrainingProgram::visible()->count(), $past->isEmpty() ? 1 : 0);
        $end = CarbonImmutable::parse(TrainingProgram::min('application_start_date'), TrainingProgram::TIMEZONE)
            ->min($this->today->subMonth())->subDay();
        for ($i = 0; $i < $count; $i++) {
            $cycle = $this->cycle($end->subDays(30), $end->subDays(20), $end);
            $end = $end->subDays(31);
            $person = null;
            $historyCycle = $cycle;
            if ($i + $past->count() < self::TABLE) {
                $person = $this->enrollment($cycle, true);
                $this->evaluation($person, $cycle, true);
            }
            if ($i < $personal || $i + $archive < 13) {
                $owner = $i < $personal ? $trainee : ($person ?? $this->enrollment($cycle, true));
                $path = 'certificates/'.Str::uuid().'.pdf';
                $this->write('local', $path, $this->pdf('Demo certificate '.$cycle->id));
                Certificate::factory()->create([
                    'trainee_id' => $owner->id, 'training_program_id' => $cycle->id,
                    'path' => $path, 'issue_date' => $cycle->end_date,
                ]);
            }
        }
        for ($i = $past->count() + $count; $i < self::TABLE; $i++) {
            $historyCycle ??= $past->first()->application->trainingProgram;
            $this->evaluation($this->enrollment($historyCycle, true), $historyCycle, true);
        }
    }

    private function pdf(string $title): string
    {
        $pdf = new Mpdf(['tempDir' => storage_path('framework/cache/pagination-demo')]);
        $pdf->WriteHTML('<h1>'.$title.'</h1>');

        return $pdf->OutputBinaryData();
    }

    private function write(string $disk, string $path, string $contents): void
    {
        if (Storage::disk($disk)->exists($path) || ! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException('Cannot write demo file.');
        }
        $this->files[] = [$disk, $path];
    }

    private function media(): void
    {
        for ($i = GalleryPhoto::count(); $i < 13; $i++) {
            $path = app(GalleryImage::class)->store(UploadedFile::fake()->image('demo.png', 640, 360));
            $this->files[] = ['private', $path];
            GalleryPhoto::create(['title' => 'Demo image '.($i + 1), 'image_path' => $path]);
        }
        for ($i = CertificateTemplate::whereNull('archived_at')->count(); $i < 7; $i++) {
            $name = 'Demo template '.($i + 1);
            $path = app(CertificateStorage::class)->backgroundPath('pdf');
            $this->write('private', $path, $this->pdf($name));
            app(CertificateTemplates::class)->create($this->hr, $name, $path, [
                'page' => ['width' => 210, 'height' => 297], 'boxes' => [],
            ]);
        }
    }
}
