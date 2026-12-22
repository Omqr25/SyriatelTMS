<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('programs')->whereNotNull('trainer_id')
            ->select('training_program_id', 'trainer_id')
            ->groupBy('training_program_id', 'trainer_id')->havingRaw('COUNT(*) > 1')->first();
        if ($duplicate) {
            throw new LogicException("Duplicate plans for training program {$duplicate->training_program_id}, trainer {$duplicate->trainer_id}. Review these records before migrating.");
        }

        Schema::table('programs', function (Blueprint $table) {
            $table->unique(['training_program_id', 'trainer_id'], 'programs_cycle_trainer_unique');
        });
    }

    public function down(): void
    {
        // InnoDB may have replaced the original foreign-key index with the unique index.
        if (DB::getDriverName() === 'mysql' && ! Schema::hasIndex('programs', ['training_program_id'])) {
            Schema::table('programs', fn (Blueprint $table) => $table->index('training_program_id'));
        }
        Schema::table('programs', fn (Blueprint $table) => $table->dropUnique('programs_cycle_trainer_unique'));
    }
};
