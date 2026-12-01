<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->char('cv_hash', 64)->nullable()->index();
            $table->enum('extraction_status', ['pending', 'completed', 'needs_ocr', 'failed'])->default('pending');
            $table->text('extraction_error')->nullable();
            $table->json('cv_structured_data')->nullable();
            $table->json('cv_embeddings')->nullable();
            $table->string('embedding_model_version')->nullable();
            $table->index(['extraction_status', 'training_program_id']);
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropIndex(['extraction_status', 'training_program_id']);
            $table->dropIndex(['cv_hash']);
            $table->dropColumn([
                'cv_hash', 'extraction_status', 'extraction_error', 'cv_structured_data',
                'cv_embeddings', 'embedding_model_version',
            ]);
        });
    }
};
