<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', fn (Blueprint $table) => $table->text('description')->nullable());

        Schema::create('position_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->text('responsibilities')->nullable();
            $table->json('required_skills')->nullable();
            $table->json('preferred_skills')->nullable();
            $table->json('target_majors')->nullable();
            $table->string('academic_level')->nullable();
            $table->string('experience_level')->nullable();
            $table->json('constraints')->nullable();
            // The same names as positions, used as defaults when copying the definition.
            $table->unsignedInteger('min_seats')->default(0);
            $table->unsignedInteger('max_seats');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::table('positions', function (Blueprint $table) {
            $table->foreignId('position_definition_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('definition_revision')->nullable();
            $table->unsignedInteger('inherited_min_seats')->nullable();
            $table->unsignedInteger('inherited_max_seats')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->boolean('enabled')->default(true);
            // Keep MySQL's existing training_program_id foreign key index independent for rollback.
            $table->unique(['position_definition_id', 'training_program_id'], 'program_definition_once');
        });
    }

    public function down(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->dropForeign(['position_definition_id']);
            $table->dropUnique('program_definition_once');
            $table->dropColumn(['position_definition_id', 'definition_revision', 'inherited_min_seats', 'inherited_max_seats', 'revision', 'enabled']);
        });
        Schema::dropIfExists('position_definitions');
        Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('description'));
    }
};
