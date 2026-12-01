<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', fn (Blueprint $table) => $table->json('evaluation_feedback')->nullable());
    }

    public function down(): void
    {
        Schema::table('interviews', fn (Blueprint $table) => $table->dropColumn('evaluation_feedback'));
    }
};
