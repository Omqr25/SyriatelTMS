<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_placements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('training_programs')->restrictOnDelete();
            $table->foreignId('application_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unique(['application_id', 'version']);
            // Retain original labels even after a released position is edited or deleted.
            $table->unsignedBigInteger('position_id')->nullable()->index();
            $table->string('position_title')->nullable();
            $table->unsignedBigInteger('reserved_position_id')->nullable()->index();
            $table->string('reserved_position_title')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_placements');
    }
};
