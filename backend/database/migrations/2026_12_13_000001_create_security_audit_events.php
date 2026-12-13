<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_audit_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('action', 32);
            $table->string('outcome', 12);
            $table->dateTime('occurred_at', 6)->index();
            $table->string('actor_type', 12);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_role', 16)->nullable();
            $table->string('resource_type', 24);
            $table->string('resource_id', 26)->nullable();
            $table->unsignedBigInteger('program_id')->nullable();
            $table->ipAddress('source_ip')->nullable();
            $table->uuid('request_id')->nullable()->index();
            $table->string('os_username')->nullable();
            $table->string('computer_name')->nullable();
            $table->json('metadata');

            $table->index(['actor_id', 'occurred_at']);
            $table->index(['resource_type', 'resource_id', 'occurred_at'], 'security_audit_resource_time_index');
            $table->index(['program_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('security_audit_events')->exists()) {
            throw new RuntimeException('Cannot roll back a populated security audit table.');
        }

        Schema::dropIfExists('security_audit_events');
    }
};
