<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROFILE = [
        'national_id_number', 'full_name', 'email', 'phone_number', 'birth_date', 'city', 'home_address',
        'university', 'field_of_study', 'academic_major', 'year_of_study', 'gpa', 'technical_skills',
        'academic_qualification', 'cv', 'national_id', 'personal_photo',
    ];

    public function up(): void
    {
        // Older installations may lack the original national-ID index. Compare exact values before any DDL.
        $duplicates = DB::table('applications')->select('national_id_number')
            ->groupBy('national_id_number')->havingRaw('COUNT(*) > 1');
        foreach ($duplicates->pluck('national_id_number') as $number) {
            $rows = DB::table('applications')->where('national_id_number', $number)->orderBy('id')
                ->get(['id', 'training_program_id', ...self::PROFILE]);
            $profiles = $rows->map(fn ($row) => array_intersect_key((array) $row, array_flip(self::PROFILE)));
            if ($rows->duplicates('training_program_id')->isNotEmpty() || $profiles->uniqueStrict()->count() !== 1) {
                throw new RuntimeException('Resolve conflicting applications before migration. Application IDs '.$rows->pluck('id')->join(', '));
            }
        }

        Schema::create('applicant_identities', function (Blueprint $table) {
            $table->id();
            $table->string('national_id_number', 11)->unique();
            $table->unique(['id', 'national_id_number'], 'identity_number_key');
            foreach (['full_name', 'email', 'phone_number', 'city', 'home_address', 'university', 'field_of_study', 'academic_major', 'year_of_study'] as $field) {
                $table->string($field);
            }
            $table->date('birth_date')->nullable();
            $table->decimal('gpa', 5, 2)->nullable();
            $table->text('technical_skills')->nullable();
            $table->text('academic_qualification')->nullable();
            $table->text('cv');
            $table->text('national_id');
            $table->text('personal_photo');
            $table->timestamps();
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->unsignedBigInteger('applicant_identity_id')->nullable();
        });

        DB::transaction(function () {
            $columns = [...self::PROFILE, 'created_at', 'updated_at'];
            DB::table('applicant_identities')->insertUsing($columns, DB::table('applications')
                ->select($columns)->whereIn('id', DB::table('applications')->selectRaw('MIN(id)')->groupBy('national_id_number')));
            DB::table('applications')->update(['applicant_identity_id' => DB::table('applicant_identities')
                ->select('id')->whereColumn('applicant_identities.national_id_number', 'applications.national_id_number')]);
        });

        Schema::table('applications', function (Blueprint $table) {
            $table->unsignedBigInteger('applicant_identity_id')->nullable(false)->change();
            // The previous intake's availability is not a declaration for the new intake.
            $table->boolean('commitment')->nullable()->default(false)->change();
            $table->unique(['applicant_identity_id', 'training_program_id'], 'identity_program_once');
            $table->unique(['id', 'applicant_identity_id'], 'application_identity_key');
            $table->foreign(['applicant_identity_id', 'national_id_number'], 'application_identity_fk')
                ->references(['id', 'national_id_number'])->on('applicant_identities')->restrictOnDelete();
        });
        foreach (Schema::getIndexes('applications') as $index) {
            if ($index['unique'] && $index['columns'] === ['national_id_number']) {
                Schema::table('applications', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Forward only. Restoring global application uniqueness could discard applicant history.');
    }
};
