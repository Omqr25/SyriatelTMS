<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applicant_export_tasks', function (Blueprint $table) {
            $table->timestamp('artifact_expires_at')->nullable();
        });

        Schema::create('applicant_export_request_aliases', function (Blueprint $table) {
            $table->unsignedBigInteger('program_id');
            $table->uuid('request_key');
            $table->foreignUlid('export_id')->constrained('applicant_exports')->cascadeOnDelete();
            $table->primary(['program_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_export_request_aliases');
        Schema::table('applicant_export_tasks', fn (Blueprint $table) => $table->dropColumn('artifact_expires_at'));
    }
};
