<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $anonymous = DB::table('survey_responses')->where('status', 'submitted')->whereNotNull('anonymous_key');
        $answers = DB::table('survey_answers')->whereIn('survey_response_id', (clone $anonymous)->select('id'));
        $timestamps = ['created_at' => null, 'updated_at' => null];

        DB::transaction(function () use ($anonymous, $answers, $timestamps) {
            DB::table('survey_answer_options')->whereIn('survey_answer_id', (clone $answers)->select('id'))
                ->update($timestamps);
            $answers->update($timestamps);
            $anonymous->update($timestamps + ['last_saved_at' => null, 'submitted_at' => null, 'revision' => 1]);
        });
    }

    public function down(): void
    {
        // Anonymous response metadata cannot be restored.
    }
};
