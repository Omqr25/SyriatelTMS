<?php

namespace Tests\Feature;

use App\Models\ApplicantIdentity;
use App\Models\Application;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ApplicantIdentityUpgradeTest extends TestCase
{
    public static function legacyRows(): array
    {
        return [
            'same profile in different programs' => [[], true],
            'contact mismatch' => [['email' => 'conflict@example.test'], false],
            'documents differ' => [['cv' => 'another.pdf'], false],
            'duplicate intake' => [['training_program_id' => 1], false],
        ];
    }

    #[DataProvider('legacyRows')]
    public function test_legacy_rows_without_a_national_id_index(array $difference, bool $compatible): void
    {
        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('legacy');
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_program_id');
            foreach (ApplicantIdentity::PROFILE as $column) {
                $table->text($column);
            }
            $table->boolean('commitment');
            $table->timestamps();
        });
        $profile = Application::factory()->make(['national_id_number' => '01234567890'])->getAttributes();
        $row = array_intersect_key($profile, array_flip(ApplicantIdentity::PROFILE)) + ['commitment' => true];
        DB::table('applications')->insert([$row + ['training_program_id' => 1], $difference + $row + ['training_program_id' => 2]]);
        $migration = require database_path('migrations/2026_12_19_000001_create_applicant_identities.php');

        if (! $compatible) {
            try {
                $migration->up();
                $this->fail('Conflicting rows must stop the upgrade.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Application IDs 1, 2', $error->getMessage());
                $this->assertFalse(Schema::hasTable('applicant_identities'));
                $this->assertFalse(Schema::hasColumn('applications', 'applicant_identity_id'));
            }
        } else {
            $migration->up();
            $identity = DB::table('applicant_identities')->sole();
            $this->assertSame('01234567890', $identity->national_id_number);
            $this->assertSame([$identity->id, $identity->id], DB::table('applications')->pluck('applicant_identity_id')->all());
        }
        $this->assertDatabaseCount('applications', 2);
    }
}
