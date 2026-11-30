<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allocation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('training_programs')->restrictOnDelete();
            $table->enum('status', ['queued', 'running', 'completed', 'failed']);
            $table->string('weights_version', 32);
            $table->json('scoring_configuration');
            $table->string('model_version')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('solver_status', 16)->nullable();
            $table->string('error', 64)->nullable();
            $table->json('counts')->nullable();
            $table->json('unfilled_positions')->nullable();
            $table->json('position_titles')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['program_id', 'status']);
        });

        Schema::create('allocation_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('allocation_runs')->restrictOnDelete();
            // Keep the IDs and labels as recorded even if either live record is removed.
            $table->unsignedBigInteger('application_id');
            $table->string('application_name');
            $table->unsignedBigInteger('position_id')->nullable();
            $table->string('position_title')->nullable();
            $table->double('score')->nullable();
            $table->json('score_breakdown')->nullable();
            $table->json('alternatives');
            $table->json('explanation');
            $table->boolean('uncertainty_flag');
            $table->boolean('is_locked');
            $table->string('unassigned_reason', 32)->nullable();
            $table->json('review_reasons');
            $table->json('disqualification_summary');
            $table->unique(['run_id', 'application_id']);
        });

        Schema::create('allocation_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('training_programs')->cascadeOnDelete();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('locked_by');
            $table->timestamps();
            $table->index(['program_id', 'position_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allocation_locks');
        Schema::dropIfExists('allocation_results');
        Schema::dropIfExists('allocation_runs');
    }
};
