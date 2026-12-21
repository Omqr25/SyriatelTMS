<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'allocation_runs' => 'review_snapshot',
        'allocation_results' => 'eligibility',
        'allocation_locks' => 'review_check',
    ];

    public function up(): void
    {
        Schema::table('training_programs', fn (Blueprint $t) => $t->unsignedBigInteger('matching_lock_revision')->default(0));
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->json($column)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('training_programs', fn (Blueprint $t) => $t->dropColumn('matching_lock_revision'));
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
        }
    }
};
