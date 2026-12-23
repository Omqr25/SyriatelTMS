<?php

namespace App\Jobs;

use App\Models\TrainingProgram;
use App\Models\Position;
use App\Services\Matching\Recommendations;
use App\Services\MatchingServiceClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class SyncPositionEmbeddingJob implements ShouldQueue
{
    use CorrelatesAuditRequests, Queueable;

    public int $tries = 3;

    public int $timeout = 195;

    public bool $failOnTimeout = true;

    public array $backoff = [30, 120];

    public function __construct(public int $positionId, public string $revision)
    {
        $this->captureAuditRequest();
        $this->onConnection('matching')->onQueue('matching')->afterCommit();
    }

    public function handle(MatchingServiceClient $client): void
    {
        $position = $this->pendingPosition()->with('department')->first();
        if (! $position) {
            return;
        }

        $response = $client->embed($position->embeddingPayload());
        $version = $response['model_version'] ?? null;
        if (($response['position_id'] ?? null) !== (string) $position->id
            || ! is_string($version) || trim($version) === '' || strlen($version) > 255
            || ! MatchingServiceClient::validVectors($response['vectors'] ?? null, requireNonZero: true)) {
            throw new RuntimeException('The matching service returned an invalid position embedding.');
        }

        // A response may arrive after HR edited, retried, or deleted the position.
        $updated = $this->pendingPosition()->update([
            'embedding_status' => 'completed',
            'embedding_error' => null,
            'embedding_model_version' => $version,
            'embeddings' => json_encode($response['vectors'], JSON_THROW_ON_ERROR),
        ]);
        if ($updated) {
            Recommendations::queue($position->training_program_id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->pendingPosition()->update([
            'embedding_status' => 'failed',
            'embedding_error' => 'position_embedding_failed',
        ]);
    }

    private function pendingPosition(): Builder
    {
        return Position::query()->whereKey($this->positionId)
            ->where('embedding_revision', $this->revision)
            ->where('embedding_status', 'pending')
            ->whereIn('training_program_id', TrainingProgram::query()->whereNull('archived_at')
                ->whereNull('completed_on')->where('end_date', '>=', today(TrainingProgram::TIMEZONE))->select('id'));
    }
}
