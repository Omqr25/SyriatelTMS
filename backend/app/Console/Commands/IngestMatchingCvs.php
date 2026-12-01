<?php

namespace App\Console\Commands;

use App\Jobs\IngestApplicationCvJob;
use App\Models\Application;
use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

class IngestMatchingCvs extends Command
{
    protected $signature = 'matching:ingest-cvs
        {program? : Training program ID}
        {--force : Reprocess all stored CVs, including completed ones}';

    protected $description = 'Queue CV ingestion for saved applications';

    public function handle(): int
    {
        if (! MatchingServiceClient::configured()) {
            $this->error('Configure the matching service URL and API key first.');

            return self::FAILURE;
        }

        $program = $this->argument('program');
        if ($program !== null && (! ctype_digit((string) $program) || ! TrainingProgram::query()->whereKey($program)->exists())) {
            $this->error('Training program not found.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $applications = Application::query()->withStoredCv()->select('id')
            ->when($program !== null, fn ($query) => $query->where('training_program_id', $program))
            ->when(! $force, fn ($query) => $query->whereIn('extraction_status', ['pending', 'failed']));

        $queued = 0;
        $applications->eachById(function (Application $application) use ($force, &$queued): void {
            Bus::dispatch(new IngestApplicationCvJob($application->id, $force));
            $queued++;
        });

        $this->info("Queued {$queued} ".($queued === 1 ? 'CV' : 'CVs').' for ingestion.');

        return self::SUCCESS;
    }
}
