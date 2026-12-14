<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['lower(email)', 'phone_number'] as $field) {
            if (DB::table('applications')->select('training_program_id')
                ->groupBy('training_program_id')->groupByRaw($field)->havingRaw('count(*) > 1')->exists()) {
                throw new RuntimeException("Resolve duplicate application $field values within each intake before migrating.");
            }
        }

        Schema::table('applications', function (Blueprint $table) {
            $table->unique(['training_program_id', 'email']);
            $table->unique(['training_program_id', 'phone_number']);
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropUnique(['training_program_id', 'email']);
            $table->dropUnique(['training_program_id', 'phone_number']);
        });
    }
};
