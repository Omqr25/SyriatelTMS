<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', fn (Blueprint $table) => $table->unique(['id', 'application_id'], 'interview_owner_key'));
        Schema::create('application_reassignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_identity_id')->unique()->constrained()->restrictOnDelete();
            foreach (['source', 'target'] as $side) {
                $table->unsignedBigInteger($side.'_application_id')->unique();
                $table->foreign([$side.'_application_id', 'applicant_identity_id'], $side.'_application_fk')
                    ->references(['id', 'applicant_identity_id'])->on('applications')->restrictOnDelete();
            }
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unsignedBigInteger('recognized_interview_id')->nullable();
            $table->foreign(['recognized_interview_id', 'source_application_id'], 'recognized_interview_fk')
                ->references(['id', 'application_id'])->on('interviews')->restrictOnDelete();
            $table->foreignId('training_supervisor_id')->nullable()->constrained('trainers')->restrictOnDelete();
        });
        Schema::table('application_answers', function (Blueprint $table) {
            $table->foreignId('supplemented_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('verification_source', 32)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Forward only. Reassignment and answer provenance must be retained.');
    }
};
