<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\AssessMatchingJob;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Auth\AccountLifecycle;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

final class MatchingAssessments
{
    public static function queueVisible(int $programId): bool
    {
        return config('services.matching.review_programs') !== null && self::enabled($programId);
    }

    public static function listed(int $programId): bool
    {
        $ids = explode(',', (string) config('services.matching.review_programs'));

        return in_array((string) $programId, array_map('trim', $ids), true);
    }

    public static function enabled(int $programId): bool
    {
        // An unset allowlist preserves the Phase 3 API without enabling the dashboard.
        $programs = config('services.matching.review_programs');

        return app()->environment('local', 'development', 'testing', 'test')
            && config('services.matching.shadow_enabled')
            && ($programs === null || self::listed($programId));
    }

    public function authorize(int $programId, int $actor, bool $write): TrainingProgram
    {
        if (! self::enabled($programId)) {
            throw new AllocationProblem('matching_disabled', 404);
        }
        $program = TrainingProgram::query()->when($write, fn ($q) => $q->lockForUpdate())->findOrFail($programId);
        if (! self::activeReviewer($actor, $write)) {
            throw new AllocationProblem('review_forbidden', 403);
        }
        app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);

        return $program;
    }

    public static function activeReviewer(int $actor, bool $write): bool
    {
        $user = User::where('status', UserStatus::ACTIVE)->when($write, fn ($q) => $q->sharedLock())->find($actor);

        return $user && ! $user->locked_until?->isFuture() && ! $user->dormant_at && ! $user->must_change_password
            && ! AccountLifecycle::overdue($user) && $user->roles()->where('role', UserRole::TRAINING_TEAM)
                ->when($write, fn ($q) => $q->sharedLock())->first();
    }

    public function queue(int $programId, int $actor): int
    {
        return DB::transaction(function () use ($programId, $actor) {
            $program = $this->authorize($programId, $actor, true);

            return $this->enqueueLocked($program, $actor);
        }, 3);
    }

    /** Caller holds the recruiting program lock and has authorized the actor. */
    public function enqueueLocked(TrainingProgram $program, int $actor): int
    {
        $programId = $program->id;
        if (! MatchingServiceClient::configured()) {
            throw new AllocationProblem('matching_disabled', 409);
        }
        $batch = new AssessmentBatch($program, true);
        $latest = DB::table('matching_assessments')->where('program_id', $programId)->latest('id')->first();
        if ($latest?->status === 'queued') {
            if ($latest->fingerprint !== $batch->fingerprint) {
                throw new AllocationProblem('assessment_pending');
            }

            return $latest->id;
        }
        $id = DB::table('matching_assessments')->insertGetId([
            'program_id' => $programId, 'created_by' => $actor, ...$batch->pins,
            'status' => 'queued', 'fingerprint' => $batch->fingerprint,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Bus::dispatch((new AssessMatchingJob($id))->beforeCommit());

        return $id;
    }

    public function currentInputs(object $assessment, TrainingProgram $program, bool $lock): AssessmentBatch
    {
        $batch = new AssessmentBatch($program, $lock);
        if ($assessment->fingerprint !== $batch->fingerprint
            || $assessment->policy_version !== $batch->pins['policy_version']
            || $assessment->registry_version !== $batch->pins['registry_version']) {
            throw new AllocationProblem('review_stale');
        }

        return $batch;
    }

    public function assess(int $id, MatchingServiceClient $client): void
    {
        $assessment = DB::table('matching_assessments')->where('status', 'queued')->find($id);
        if (! $assessment) {
            return;
        }
        $program = $this->authorize($assessment->program_id, $assessment->created_by, false);
        $batch = $this->currentInputs($assessment, $program, false);
        $pairs = $batch->validate($client->assess($batch->payload()));

        DB::transaction(function () use ($assessment, $pairs, $id) {
            $program = $this->authorize($assessment->program_id, $assessment->created_by, true);
            $current = DB::table('matching_assessments')->where('status', 'queued')->lockForUpdate()->find($id);
            if (! $current) {
                return;
            }
            $this->currentInputs($current, $program, true);
            // Only the immediately preceding successful batch can carry a decision forward.
            $previous = DB::table('matching_assessments')->where('program_id', $program->id)
                ->where('status', 'completed')->max('id');
            $cases = DB::table('matching_cases as c')->join('matching_pairs as p', 'p.id', '=', 'c.pair_id')
                ->where('p.assessment_id', $previous)->pluck('c.id', 'c.fingerprint');
            foreach ($pairs as $pair) {
                $pairId = DB::table('matching_pairs')->insertGetId(['assessment_id' => $id, ...$pair]);
                if ($pair['state'] !== 'needs_review') {
                    continue;
                }
                foreach (json_decode($pair['rules'], true, flags: JSON_THROW_ON_ERROR) as $rule) {
                    if ($rule['state'] !== 'needs_review') {
                        continue;
                    }
                    $fingerprint = AssessmentBatch::digest([$pair['fingerprint'], $rule['rule'], $rule['keyword_index']]);
                    if (isset($cases[$fingerprint])) {
                        DB::table('matching_cases')->where('id', $cases[$fingerprint])->update(['pair_id' => $pairId]);
                    } else {
                        DB::table('matching_cases')->insert([
                            'pair_id' => $pairId, 'fingerprint' => $fingerprint,
                            'rule' => $rule['rule'], 'keyword_index' => $rule['keyword_index'] ?? -1,
                            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
            DB::table('matching_assessments')->where('id', $id)->update(['status' => 'completed', 'updated_at' => now()]);
            Recommendations::queue($program->id);
        }, 3);
    }
}
