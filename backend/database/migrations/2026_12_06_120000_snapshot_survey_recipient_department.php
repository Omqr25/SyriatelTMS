<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_recipients', function (Blueprint $table) {
            $table->unsignedBigInteger('department_snapshot_id')->nullable();
            $table->string('department_snapshot_name')->nullable();
            $table->index(['survey_id', 'department_snapshot_id'], 'survey_department_snapshot_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rolling back would erase historical survey department snapshots.');
    }
};
