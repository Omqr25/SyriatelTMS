<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainers', fn (Blueprint $table) => $table->string('job_title', 150)->nullable());
    }

    public function down(): void
    {
        Schema::table('trainers', fn (Blueprint $table) => $table->dropColumn('job_title'));
    }
};
