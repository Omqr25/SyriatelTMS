<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            // Existing plans need their actual start dates entered before scheduling resumes.
            $table->date('start_date')->nullable();
            $table->index(['training_program_id', 'trainer_id', 'start_date'], 'plan_schedule');
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropIndex('plan_schedule');
            $table->dropColumn('start_date');
        });
    }
};
