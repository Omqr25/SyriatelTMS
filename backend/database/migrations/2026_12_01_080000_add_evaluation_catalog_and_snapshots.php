<?php

use Database\Seeders\EvaluationCriteriaSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('evaluations')->select('trainee_id')->groupBy('trainee_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Resolve duplicate trainee evaluations before adding the Evaluation V1 schema.');
        }

        Schema::create('evaluation_criteria', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->id();
            $table->string('code')->unique();
            $table->string('name_en');
            $table->string('name_ar');
            $table->text('description_en');
            $table->text('description_ar');
            $table->decimal('weight', 8, 4)->default(1);
            $table->unsignedInteger('display_order');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('evaluations', function (Blueprint $table) {
            $table->decimal('overall_rating', 3, 2)->nullable();
            $table->boolean('potential_for_hiring')->nullable();
            $table->json('evaluation_profile')->nullable();
            $table->unique('trainee_id', 'evaluations_one_per_trainee');
        });

        Schema::table('criterias', function (Blueprint $table) {
            // The saved identifier is independent of the live catalog and survives catalog deletion.
            $table->unsignedBigInteger('catalog_criterion_id')->nullable();
            $table->json('criterion_snapshot')->nullable();
            $table->unique(['evaluation_id', 'catalog_criterion_id'], 'evaluations_unique_saved_criterion');
        });

        app(EvaluationCriteriaSeeder::class)->run();
    }

    public function down(): void
    {
        if (DB::table('evaluations')->whereNotNull('overall_rating')->exists()) {
            throw new RuntimeException('Evaluation V1 results exist. Keep the schema and roll forward to preserve saved evaluations.');
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            // InnoDB may replace implicit foreign-key indexes with the new unique indexes.
            if (! Schema::hasIndex('criterias', 'criterias_evaluation_id_foreign')) {
                Schema::table('criterias', fn (Blueprint $table) => $table->index('evaluation_id', 'criterias_evaluation_id_foreign'));
            }
            if (! Schema::hasIndex('evaluations', 'evaluations_trainee_id_foreign')) {
                Schema::table('evaluations', fn (Blueprint $table) => $table->index('trainee_id', 'evaluations_trainee_id_foreign'));
            }
        }

        Schema::table('criterias', function (Blueprint $table) {
            $table->dropUnique('evaluations_unique_saved_criterion');
            $table->dropColumn(['catalog_criterion_id', 'criterion_snapshot']);
        });

        Schema::table('evaluations', function (Blueprint $table) {
            $table->dropUnique('evaluations_one_per_trainee');
            $table->dropColumn(['overall_rating', 'potential_for_hiring', 'evaluation_profile']);
        });

        Schema::dropIfExists('evaluation_criteria');
    }
};
