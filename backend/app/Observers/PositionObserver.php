<?php

namespace App\Observers;

use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\Position;
use App\Services\MatchingServiceClient;

class PositionObserver
{
    public function saving(Position $position): void
    {
        if (! $position->exists || $position->isDirty(Position::EMBEDDING_REQUIREMENTS)) {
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
    }

    private function dispatch(Position $position): void
    {
        if (MatchingServiceClient::configured()) {
            SyncPositionEmbeddingJob::dispatch($position->id, $position->embedding_revision);
        }
    }
}
