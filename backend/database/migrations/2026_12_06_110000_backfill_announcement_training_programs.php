<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('announcements')->whereNull('training_program_id')->select('id')->chunkById(500, function ($announcements) {
            // Leave ambiguous or missing recipient history unassigned.
            $links = DB::table('announcement_audiences as audiences')
                ->leftJoin('trainees', 'trainees.user_id', '=', 'audiences.audience_id')
                ->leftJoin('applications', 'applications.id', '=', 'trainees.application_id')
                ->whereIn('audiences.announcement_id', $announcements->pluck('id'))
                ->groupBy('audiences.announcement_id')
                ->havingRaw('COUNT(DISTINCT applications.training_program_id) = 1')
                ->havingRaw('COUNT(applications.training_program_id) = COUNT(*)')
                ->selectRaw('audiences.announcement_id, MIN(applications.training_program_id) as program_id')
                ->get();

            foreach ($links->groupBy('program_id') as $programId => $group) {
                DB::table('announcements')->whereNull('training_program_id')
                    ->whereIn('id', $group->pluck('announcement_id'))
                    ->update(['training_program_id' => $programId]);
            }
        });
    }

    public function down(): void
    {
        // Retain links because historical and newly published announcements share the same column.
    }
};
