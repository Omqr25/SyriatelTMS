<?php

namespace App\Services\Certificate;

use App\Models\Certificate;
use App\Models\CertificateBatch;
use App\Models\CertificateTemplateVersion;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CertificateIssuanceRoster
{
    public const STATUSES = ['ready', 'excluded', 'fired', 'program_not_ended', 'queued', 'generating', 'issued', 'failed'];

    public function __construct(
        private CertificateRoster $roster,
        private CertificateNames $names,
        private CertificatePreparation $preparation,
        private CertificateTemplates $templates,
    ) {}

    public function page(TrainingProgram $program, array $filters): array
    {
        $base = $this->query($program);
        $search = $filters['search'] ?? '';
        $counts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $query = (clone $base)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search) {
                if (ctype_digit($search) && (string) (int) $search === ltrim($search, '0')) {
                    $query->where('id', (int) $search);

                    return;
                }
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(fn (Builder $query) => $query
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("application_name LIKE ? ESCAPE '!'", [$like]));
            });
        $field = $filters['sort'] ?? 'id';
        $direction = $filters['direction'] ?? 'desc';
        // Certificate names depend on the same validation and fallback rules used for issuance.
        if ($field === 'certificate_name') {
            $rows = $query->orderByDesc('id')->get();
        } else {
            $query->orderBy($field, $direction);
            if ($field !== 'id') {
                $query->orderByDesc('id');
            }
            $page = $query->paginate(12);
            $rows = $page->getCollection();
        }

        $trainees = Trainee::with(['user', 'application'])->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
        $frozen = Certificate::whereIn('id', $rows->pluck('certificate_id')->filter())->get()->keyBy('id');
        $names = $this->names->entriesFor($program, $trainees->modelKeys());
        $rows->each(function ($row) use ($program, $trainees, $frozen, $names) {
            $certificate = $frozen->get($row->certificate_id);
            $trainee = $trainees->get($row->id);
            $resolved = ! $certificate && $trainee ? $this->names->resolve($program, $trainee, $names[$row->id] ?? []) : null;
            $row->certificate_name = $certificate ? ($certificate->snapshot['trainee_name'] ?? $row->name) : ($resolved['name'] ?? null);
        });

        if ($field === 'certificate_name') {
            $current = LengthAwarePaginator::resolveCurrentPage();
            $sorted = $rows->sortBy('certificate_name', SORT_NATURAL | SORT_FLAG_CASE, $direction === 'desc');
            $page = new LengthAwarePaginator($sorted->forPage($current, 12)->values(), $rows->count(), 12, $current,
                ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        }

        return [
            'roster' => $page, 'counts' => $counts,
            'ready_ids' => (clone $base)->where('status', 'ready')->pluck('id'),
            'name_window' => $this->names->window($program),
            'batches' => CertificateBatch::where('training_program_id', $program->id)->select('id', 'confirmed_at')
                ->withCount(['certificates as total', 'certificates as issued' => fn ($query) => $query->where('state', 'issued'),
                    'certificates as failed' => fn ($query) => $query->where('state', 'failed')])
                ->latest('id')->limit(5)->get(),
        ];
    }

    public function hasIssuanceActions(TrainingProgram $program): bool
    {
        return $program->archived_at === null && $program->hasEnded()
            && $this->query($program)->whereIn('status', ['ready', 'excluded', 'fired', 'failed'])->exists();
    }

    /** Aggregate the issuance roster without loading identities, templates, or certificates. */
    public function statusCounts(TrainingProgram $program): array
    {
        return $this->query($program)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    public function plan(TrainingProgram $program, CertificateTemplateVersion $version, array $selection): array
    {
        app(ProgramLifecycleGuard::class)->ensureNotArchived($program);
        if ($version->template->archived_at !== null) {
            throw ValidationException::withMessages(['issuance' => __('certificates.template_archived')]);
        }
        $now = $this->roster->time();
        if ($now->lt($this->roster->cutoff($program))) {
            throw ValidationException::withMessages(['issuance' => __('certificates.program_not_ended')]);
        }
        $this->templates->requireIssuable($version);
        $override = isset($selection['override_reason']);
        $query = $this->query($program)->orderBy('id');
        $requested = array_unique($selection['trainee_ids'] ?? []);
        if ($selection['mode'] === 'explicit') {
            if ($override && count($requested) !== 1) {
                throw ValidationException::withMessages(['issuance' => __('certificates.override_individual')]);
            }
            if ($override) {
                CertificateText::reason($selection['override_reason']);
            }
            $query->whereIn('id', $requested);
        } else {
            $query->where('status', 'ready')->whereNotIn('id', $selection['except_ids'] ?? []);
        }

        $ids = [];
        $blocked = [];
        $seen = [];
        $max = CertificateReservations::MAX_BATCH_SIZE;
        if ((clone $query)->limit($max + 1)->pluck('id')->count() > $max) {
            throw ValidationException::withMessages(['issuance' => __('certificates.issuance_batch_limit', ['max' => $max])]);
        }

        $query->limit($max + 1)->chunkById(100, function ($rows) use ($program, $version, $override, $now, &$ids, &$blocked, &$seen) {
            $trainees = Trainee::with(['application', 'user', 'department'])->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
            $names = $this->names->entriesFor($program, $trainees->modelKeys());
            foreach ($rows as $row) {
                $seen[] = $row->id;
                try {
                    if ($override ? ! in_array($row->status, ['excluded', 'fired'], true) : $row->status !== 'ready') {
                        throw ValidationException::withMessages(['issuance' => __('certificates.not_eligible', ['trainee' => $row->id])]);
                    }
                    $trainee = $trainees->get($row->id);
                    if (! $trainee) {
                        throw ValidationException::withMessages(['issuance' => __('certificates.wrong_program')]);
                    }
                    // Confirmation rechecks fit using the exact allocated number and issue date.
                    $this->preparation->snapshot($program, $trainee, $version, $now->toDateString(), 'CERT-'.$now->year.'-888888', $names[$row->id] ?? []);
                    $ids[] = $row->id;
                } catch (ValidationException $failure) {
                    $blocked[] = ['id' => $row->id, 'name' => $row->name, 'reason' => $failure->validator->errors()->first()];
                }
            }
        });
        foreach (array_diff($requested, $seen) as $missing) {
            $blocked[] = ['id' => $missing, 'name' => null, 'reason' => __('certificates.wrong_program')];
        }

        if (count($seen) > $max) {
            throw ValidationException::withMessages(['issuance' => __('certificates.issuance_batch_limit', ['max' => $max])]);
        }

        return ['trainee_ids' => $ids, 'blocked' => $blocked];
    }

    private function query(TrainingProgram $program): Builder
    {
        $subquery = DB::table('trainees as t')->join('applications as a', 'a.id', '=', 't.application_id')
            ->join('users as u', 'u.id', '=', 't.user_id')->leftJoin('certificates as c', function ($join) {
                $join->on('c.trainee_id', '=', 't.id')->on('c.training_program_id', '=', 'a.training_program_id');
            })
            ->where('a.training_program_id', $program->id)
            ->select('t.id', 'u.name', 'u.email', 'a.full_name as application_name', 'c.id as certificate_id', 'c.failure_code', 'c.number')
            ->selectRaw("CASE WHEN c.id IS NOT NULL THEN c.state
                WHEN ? = 0 THEN 'program_not_ended'
                WHEN (SELECT action FROM certificate_events WHERE trainee_id = t.id AND training_program_id = a.training_program_id
                    AND action IN ('excluded', 'restored') ORDER BY id DESC LIMIT 1) = 'excluded' THEN 'excluded'
                WHEN t.status = 'fired' THEN 'fired' ELSE 'ready' END as status",
                [(int) $this->roster->time()->gte($this->roster->cutoff($program))]);

        return DB::query()->fromSub($subquery, 'roster_rows');
    }
}
