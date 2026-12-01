<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('reevaluation_requests')->select('trainee_id')->groupBy('trainee_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate re-evaluation requests exist. Resolve them explicitly before adding the unique index.');
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Validate both changes in one DDL statement, including concurrent duplicates.
            DB::statement('ALTER TABLE reevaluation_requests
                ADD COLUMN decision_actor_id BIGINT UNSIGNED NULL,
                ADD UNIQUE INDEX reevaluation_requests_one_per_trainee (trainee_id)');

            return;
        }

        Schema::table('reevaluation_requests', function (Blueprint $table) {
            // Keep the actor ID even if the account is subsequently removed.
            $table->unsignedBigInteger('decision_actor_id')->nullable();
            $table->unique('trainee_id', 'reevaluation_requests_one_per_trainee');
        });
    }

    public function down(): void
    {
        if (DB::table('reevaluation_requests')->where('status', 'expired')->orWhereNotNull('decision_actor_id')->exists()) {
            throw new RuntimeException('Keep the schema and roll forward to preserve expiration and decision attribution.');
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex('reevaluation_requests', 'reevaluation_requests_trainee_id_foreign')) {
            Schema::table('reevaluation_requests', fn (Blueprint $table) => $table->index('trainee_id', 'reevaluation_requests_trainee_id_foreign'));
        }

        Schema::table('reevaluation_requests', function (Blueprint $table) {
            $table->dropUnique('reevaluation_requests_one_per_trainee');
            $table->dropColumn('decision_actor_id');
        });
    }
};
