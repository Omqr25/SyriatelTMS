<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->text('responsibilities')->nullable();
            $table->json('required_skills')->nullable();
            $table->json('preferred_skills')->nullable();
            $table->json('target_majors')->nullable();
            $table->string('academic_level')->nullable();
            $table->string('experience_level')->nullable();
            $table->json('constraints')->nullable();
            $table->unsignedInteger('min_seats')->default(0);
            $table->unsignedInteger('max_seats');
            $table->json('embeddings')->nullable();
            $table->string('embedding_model_version')->nullable();
            $table->enum('embedding_status', ['pending', 'completed', 'failed'])->default('pending');
            $table->uuid('embedding_revision');
            $table->text('embedding_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};
