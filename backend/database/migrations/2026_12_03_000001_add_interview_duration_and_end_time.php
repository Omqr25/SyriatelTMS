<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            $table->dateTime('end_time')->nullable();
            $table->index(['trainer_id', 'time'], 'interviews_trainer_time_index');
        });

        DB::table('interviews')->select(['id', 'time'])->whereNull('end_time')->chunkById(500, function ($records) {
            foreach ($records as $record) {
                DB::table('interviews')->where('id', $record->id)->update([
                    'end_time' => CarbonImmutable::parse($record->time, 'Asia/Damascus')->addHour()->toDateTimeString(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('interviews', function (Blueprint $table) {
            $table->dropIndex('interviews_trainer_time_index');
            $table->dropColumn(['duration_minutes', 'end_time']);
        });
    }
};
