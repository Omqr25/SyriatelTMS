<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->char('cv_vector_fingerprint', 64)->nullable();
        });
        Schema::create('matching_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('training_programs')->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->constrained()->cascadeOnDelete();
            $table->unique(['program_id', 'application_id', 'position_id'], 'recommendation_pair');
            $table->uuid('generation');
            $table->char('input_fingerprint', 64);
            $table->string('model_version');
            $table->string('weights_version', 32);
            $table->string('policy_version', 32);
            $table->string('registry_version', 32)->nullable();
            $table->string('status', 16);
            $table->double('score')->nullable();
            $table->json('score_breakdown')->nullable();
            $table->string('eligibility', 16)->nullable();
            $table->json('explanation')->nullable();
            $table->json('evidence')->nullable();
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matching_recommendations');
        Schema::table('applications', fn (Blueprint $table) => $table->dropColumn('cv_vector_fingerprint'));
    }
};
