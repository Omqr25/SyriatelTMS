<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->resize(36);
    }

    public function down(): void
    {
        if (DB::table('security_audit_events')->whereRaw('length(resource_id) > 26')->exists()) {
            throw new RuntimeException('Cannot truncate historical audit identifiers.');
        }
        $this->resize(26);
    }

    private function resize(int $length): void
    {
        Schema::table('security_audit_events', function (Blueprint $table) use ($length) {
            $table->string('resource_id', $length)->nullable()->change();
        });
    }
};
