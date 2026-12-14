<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('last_activity_at')->nullable()->index();
            $table->dateTime('dormant_at')->nullable();
            $table->json('login_failures')->nullable();
            $table->dateTime('locked_until')->nullable();
        });
        // Existing accounts have no reliable activity history. Give them a full window.
        DB::table('users')->update(['last_activity_at' => now()]);

        Schema::table('trainers', function (Blueprint $table) {
            // NULL allows multiple historical profiles, but only one current profile per user.
            $table->boolean('current_profile')->nullable()->default(true);
            $table->unique(['user_id', 'current_profile']);
        });
        Schema::table('trainers', fn (Blueprint $table) => $table->dropUnique(['user_id']));

        Schema::create('supervisor_identity_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('changed_by');
            $table->unsignedBigInteger('department_id');
            $table->text('encrypted_identity');
            $table->dateTime('changed_at');
        });
    }

    public function down(): void
    {
        if (DB::table('supervisor_identity_history')->exists() || DB::table('trainers')->whereNull('current_profile')->exists()) {
            throw new RuntimeException('Rollback would destroy supervisor identity history.');
        }
        Schema::drop('supervisor_identity_history');
        Schema::table('trainers', fn (Blueprint $table) => $table->unique('user_id'));
        Schema::table('trainers', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'current_profile']);
            $table->dropColumn('current_profile');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_activity_at']);
            $table->dropColumn(['last_activity_at', 'dormant_at', 'login_failures', 'locked_until']);
        });
    }
};
