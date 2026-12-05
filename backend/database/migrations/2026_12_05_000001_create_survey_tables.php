<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_program_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_survey_id')->nullable()->constrained('surveys')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->boolean('is_anonymous')->default(false);
            $table->boolean('include_completed_trainees')->default(false);
            $table->boolean('include_late_joiners')->default(false);
            $table->unsignedInteger('duration_value')->default(24);
            $table->string('duration_unit', 1)->default('h');
            $table->dateTime('opens_at')->nullable();
            $table->dateTime('closes_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('closed_early_at')->nullable();
            $table->dateTime('closing_reminder_sent_at')->nullable();
            $table->timestamps();
            $table->index(['training_program_id', 'status']);
            $table->index(['status', 'opens_at']);
            $table->index(['status', 'closes_at']);
        });

        Schema::create('survey_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $table->foreignId('origin_question_id')->nullable()->constrained('survey_questions')->nullOnDelete();
            $table->string('prompt');
            $table->text('helper_text')->nullable();
            $table->string('type', 24);
            $table->boolean('required')->default(false);
            $table->unsignedInteger('display_order');
            $table->unsignedSmallInteger('max_length')->nullable();
            $table->decimal('min_value', 12, 4)->nullable();
            $table->decimal('max_value', 12, 4)->nullable();
            $table->string('ui_variant', 20)->nullable();
            $table->timestamps();
            $table->index(['survey_id', 'display_order']);
            $table->unique(['id', 'survey_id'], 'survey_questions_survey_key');
        });

        Schema::create('survey_question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_question_id')->constrained()->cascadeOnDelete();
            $table->string('label');
            $table->unsignedInteger('display_order');
            $table->timestamps();
            $table->index(['survey_question_id', 'display_order'], 'survey_options_order_idx');
            $table->unique(['id', 'survey_question_id'], 'survey_options_question_key');
        });

        Schema::create('survey_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trainee_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('participation_status', 16)->default('pending');
            $table->dateTime('enrolled_at');
            $table->dateTime('draft_started_at')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('excluded_at')->nullable();
            $table->dateTime('last_reminded_at')->nullable();
            $table->unsignedInteger('reminder_count')->default(0);
            $table->timestamps();
            $table->unique(['id', 'survey_id'], 'survey_recipients_survey_key');
            $table->unique(['survey_id', 'trainee_id']);
            $table->unique(['survey_id', 'user_id']);
            $table->index(['survey_id', 'participation_status', 'last_reminded_at'], 'survey_recipients_reminder_idx');
        });

        Schema::create('survey_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trainee_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('anonymous_key')->nullable()->unique();
            $table->dateTime('last_saved_at')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'survey_id'], 'survey_responses_survey_key');
            $table->unique(['survey_id', 'trainee_id']);
            $table->index(['survey_id', 'status']);
        });

        Schema::create('survey_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_response_id');
            $table->foreignId('survey_question_id');
            $table->foreignId('survey_id');
            $table->text('text_value')->nullable();
            $table->decimal('numeric_value', 12, 4)->nullable();
            $table->timestamps();
            $table->unique(['survey_response_id', 'survey_question_id'], 'survey_answers_once');
            $table->unique(['id', 'survey_question_id'], 'survey_answers_question_key');
            $table->index(['survey_response_id', 'survey_id'], 'survey_answers_response_survey_idx');
            $table->index(['survey_question_id', 'survey_id'], 'survey_answers_question_survey_idx');
            $table->foreign(['survey_response_id', 'survey_id'], 'survey_answers_response_survey_fk')
                ->references(['id', 'survey_id'])->on('survey_responses')->cascadeOnDelete();
            $table->foreign(['survey_question_id', 'survey_id'], 'survey_answers_question_survey_fk')
                ->references(['id', 'survey_id'])->on('survey_questions')->restrictOnDelete();
        });

        Schema::create('survey_answer_options', function (Blueprint $table) {
            $table->foreignId('survey_answer_id');
            $table->foreignId('survey_question_option_id');
            $table->foreignId('survey_question_id');
            $table->timestamps();
            $table->primary(['survey_answer_id', 'survey_question_option_id']);
            $table->index(['survey_answer_id', 'survey_question_id'], 'survey_answer_options_answer_idx');
            $table->index(['survey_question_option_id', 'survey_question_id'], 'survey_answer_options_option_idx');
            $table->foreign(['survey_answer_id', 'survey_question_id'], 'survey_answer_options_answer_fk')
                ->references(['id', 'survey_question_id'])->on('survey_answers')->cascadeOnDelete();
            $table->foreign(['survey_question_option_id', 'survey_question_id'], 'survey_answer_options_option_fk')
                ->references(['id', 'survey_question_id'])->on('survey_question_options')->restrictOnDelete();
        });

        Schema::create('survey_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id');
            $table->foreignId('survey_recipient_id');
            $table->foreignId('notification_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reminder_type', 16);
            $table->string('period_key', 24);
            $table->dateTime('sent_at');
            $table->timestamps();
            $table->unique(['survey_recipient_id', 'reminder_type', 'period_key'], 'survey_reminder_logs_once');
            $table->index(['survey_recipient_id', 'survey_id'], 'survey_reminder_logs_recipient_idx');
            $table->foreign(['survey_recipient_id', 'survey_id'], 'survey_reminder_logs_recipient_fk')
                ->references(['id', 'survey_id'])->on('survey_recipients')->cascadeOnDelete();
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->foreignId('training_program_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('survey_id')->nullable()->constrained()->nullOnDelete();
            $table->unique('survey_id');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('training_program_id');
            $table->dropForeign(['survey_id']);
            $table->dropUnique(['survey_id']);
            $table->dropColumn('survey_id');
        });

        Schema::dropIfExists('survey_reminder_logs');
        Schema::dropIfExists('survey_answer_options');
        Schema::dropIfExists('survey_answers');
        Schema::dropIfExists('survey_responses');
        Schema::dropIfExists('survey_recipients');
        Schema::dropIfExists('survey_question_options');
        Schema::dropIfExists('survey_questions');
        Schema::dropIfExists('surveys');
    }
};
