<?php

namespace App\Observers;

use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\Position;
use App\Services\Matching\Recommendations;
use App\Services\MatchingServiceClient;

class PositionObserver
{
    public function saving(Position $position): void
    {
        // The editor expands null lists and omitted constraint defaults on a seat-only edit.
        if (! $position->exists || ($position->isDirty(Position::EMBEDDING_REQUIREMENTS)
            && $position->requirementsChanged())) {
            $position->resetEmbedding();
        }
    }

    public function created(Position $position): void
    {
        $this->dispatch($position);
    }

    public function updated(Position $position): void
    {
        if ($position->wasChanged('embedding_revision')) {
            $this->dispatch($position);
        }
        if ($position->wasChanged('enabled') || ($position->enabled && $position->wasChanged(['embeddings', 'embedding_model_version'])
            && $position->embedding_status === 'completed')) {
            Recommendations::queue($position->training_program_id);
        }
    }

    public function deleted(Position $position): void
    {
        if ($position->enabled) {
            Recommendations::queue($position->training_program_id);
        }
    }

    private function dispatch(Position $position): void
    {
        if (MatchingServiceClient::configured()) {
            SyncPositionEmbeddingJob::dispatch($position->id, $position->embedding_revision);
        }
    }
}
