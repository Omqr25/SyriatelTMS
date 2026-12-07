<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TIMEZONE = 'Asia/Damascus';

    public function up(): void
    {
        if (! Schema::hasColumn('training_programs', 'drafted_at')) {
            Schema::table('training_programs', fn (Blueprint $table) => $table->dateTime('drafted_at')->nullable());
        }
        if (! Schema::hasColumn('training_programs', 'completed_on')) {
            // Effective completion is midnight on this Damascus calendar date.
            Schema::table('training_programs', fn (Blueprint $table) => $table->date('completed_on')->nullable());
        }

        $today = today(self::TIMEZONE)->toDateString();
        DB::table('training_programs')->chunkById(100, function ($programs) use ($today) {
            $audits = DB::table('training_program_audits')
                ->whereIn('training_program_id', $programs->pluck('id'))
                ->whereIn('action', ['create', 'archive', 'restore', 'update'])
                ->orderBy('id')->get()->groupBy('training_program_id');

            foreach ($programs as $program) {
                if ($program->drafted_at !== null || $program->completed_on !== null) {
                    continue;
                }
                $history = $audits->get($program->id, collect());
                $visibilityChange = $history->last(fn ($entry) => $entry->action !== 'update');
                $created = $visibilityChange?->action === 'create'
                    ? json_decode($visibilityChange->after_values ?? 'null', true)
                    : null;

                // Only audited, never-opened drafts can be separated from legacy archives.
                if ($program->archived_at !== null && $program->registration_has_opened !== null
                    && ! $program->registration_has_opened && ! empty($created['archived_at'])
                    && ! DB::table('applications')->where('training_program_id', $program->id)->exists()
                    && ! DB::table('programs')->where('training_program_id', $program->id)->exists()
                    && ! DB::table('certificates')->where('training_program_id', $program->id)->exists()) {
                    DB::table('training_programs')->where('id', $program->id)->update([
                        'drafted_at' => $program->archived_at, 'archived_at' => null,
                    ]);

                    continue;
                }

                $cutoff = $program->end_date < $today ? $this->cutoff($program->end_date) : null;
                foreach ($history->where('action', 'update') as $entry) {
                    $before = json_decode($entry->before_values ?? 'null', true);
                    $oldEnd = $before['end_date'] ?? null;
                    if ($oldEnd === null || $entry->created_at === null
                        || (! empty($before['archived_at']) && empty($before['registration_has_opened']))) {
                        continue;
                    }
                    $oldCutoff = $this->cutoff($oldEnd);
                    if ($oldCutoff <= substr($entry->created_at, 0, 10) && $oldCutoff <= $today
                        && ($cutoff === null || $oldCutoff < $cutoff)) {
                        $cutoff = $oldCutoff;
                    }
                }
                if ($cutoff !== null) {
                    DB::table('training_programs')->where('id', $program->id)->update(['completed_on' => $cutoff]);
                }
            }
        });
    }

    private function cutoff(string $date): string
    {
        return CarbonImmutable::parse($date, self::TIMEZONE)->addDay()->toDateString();
    }

    public function down(): void
    {
        throw new RuntimeException('Rolling back would erase training program completion and draft history.');
    }
};
