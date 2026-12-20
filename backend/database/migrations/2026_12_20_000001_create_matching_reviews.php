<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->uuid('matching_revision')->nullable();
        });

        Schema::create('matching_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('training_programs')->restrictOnDelete();
            $table->unsignedBigInteger('created_by');
            $table->string('policy_version', 32);
            $table->string('registry_version', 32);
            $table->char('fingerprint', 64);
            $table->enum('status', ['queued', 'completed', 'failed']);
            $table->string('error', 64)->nullable();
            $table->timestamps();
            $table->index(['program_id', 'id']);
        });

        Schema::create('matching_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('matching_assessments')->restrictOnDelete();
            // Preserve historical references when a live record is removed.
            $table->unsignedBigInteger('application_id');
            $table->unsignedBigInteger('position_id');
            $table->char('fingerprint', 64);
            $table->string('state', 16);
            $table->string('primary_reason', 48)->nullable();
            $table->json('rules');
            $table->unique(['assessment_id', 'application_id', 'position_id'], 'matching_pair_once');
        });

        Schema::create('matching_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pair_id')->constrained('matching_pairs')->restrictOnDelete();
            $table->string('rule', 48);
            $table->integer('keyword_index')->default(-1);
            $table->char('fingerprint', 64);
            $table->enum('status', ['open', 'approved', 'declined']);
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->unique(['pair_id', 'rule', 'keyword_index']);
        });

        Schema::create('matching_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('matching_cases')->restrictOnDelete();
            $table->foreignId('pair_id')->constrained('matching_pairs')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('actor_id');
            $table->enum('action', ['approve', 'decline', 'reopen']);
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->unique(['case_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matching_decisions');
        Schema::dropIfExists('matching_cases');
        Schema::dropIfExists('matching_pairs');
        Schema::dropIfExists('matching_assessments');
        Schema::table('applications', fn (Blueprint $table) => $table->dropColumn('matching_revision'));
    }
};
