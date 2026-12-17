<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('positions')->where('embedding_status', 'completed')
            ->select('id', 'embedding_revision', 'embeddings')
            ->eachById(function ($position) {
                $vectors = json_decode($position->embeddings ?? '[]', true);
                foreach ($vectors as $values) {
                    if (array_filter($values)) {
                        return;
                    }
                }

                DB::table('positions')->where('id', $position->id)
                    ->where('embedding_revision', $position->embedding_revision)
                    ->where('embedding_status', 'completed')
                    ->update(['embedding_status' => 'failed', 'embedding_error' => 'position_embedding_failed']);
            }, 100);
    }

    public function down(): void
    {
        // Reindexing is required before an empty embedding can be marked ready.
    }
};
