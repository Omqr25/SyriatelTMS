<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_date_reviews', function (Blueprint $table) {
            $table->foreignId('program_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('revision');
            $table->date('previous_start');
            $table->date('previous_end');
            $table->date('new_start');
            $table->date('new_end');
            $table->timestamp('reviewed_at')->nullable();
            $table->primary(['program_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_date_reviews');
    }
};
