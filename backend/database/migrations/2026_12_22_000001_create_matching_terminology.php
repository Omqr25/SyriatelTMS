<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matching_terminology', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('case_id')->nullable();
            $table->string('action', 20);
            $table->string('base', 32);
            $table->string('revision', 32);
            // Preserve exact bytes even on databases which reorder JSON keys.
            $table->mediumText('snapshot');
            $table->unsignedBigInteger('proposed_by');
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('published_from', 32)->nullable()->unique();
        });

        Schema::create('matching_major_exceptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('program_id')->index();
            $table->unsignedBigInteger('position_id');
            $table->unsignedBigInteger('case_id');
            $table->char('requirements', 64);
            $table->string('major');
            $table->unsignedBigInteger('actor_id');
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('revocation_reason', 500)->nullable();
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matching_major_exceptions');
        Schema::dropIfExists('matching_terminology');
    }
};
