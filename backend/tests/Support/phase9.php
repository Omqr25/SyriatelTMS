<?php

// CLI only. The benchmark creates a private, disposable SQLite file before bootstrap.
use App\Enums\FieldOfStudy;
use App\Jobs\IngestApplicationCvJob;
use App\Models\AllocationRun;
use App\Models\Application;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Matching\AllocationSnapshot;
use App\Services\MatchingServiceClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$dir = getenv('PHASE9_DIR');
if (PHP_SAPI !== 'cli' || ! $app->environment('testing') || ! $dir || $app->configurationIsCached()
    || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== "$dir/phase9.sqlite"
    || config('services.matching.url') !== 'http://127.0.0.1:8512') {
    throw new RuntimeException('Isolated benchmark configuration required');
}

function vectors(float $angle): array
{
    $vector = array_fill(0, 1024, 0);
    $vector[0] = cos($angle);
    $vector[1] = sin($angle);

    return array_fill_keys(['skills', 'academic', 'practical'], $vector);
}

function seedCycle(string $scenario): void
{
    $real = $scenario === 'representative';
    $small = $scenario === 'small';
    $count = $small ? 50 : 500;
    $angles = new Randomizer(new Mt19937(90210));
    $angle = fn () => $scenario === 'identical' ? 0.0
        : $angles->getInt(0, 10000) / ($scenario === 'near' ? 200000 : 14000);
    $topics = ['networks', 'analytics', 'databases', 'security', 'automation', 'reporting'];
    $program = TrainingProgram::factory()->recruiting()->create(['name' => "Capacity $scenario"]);
    $department = Department::factory()->create(['name' => "Engineering $scenario"]);
    for ($i = 0; $i < ($small ? 5 : 30); $i++) {
        $topic = $topics[$i % 6];
        $fields = [
            'title' => "Engineering $topic ".($i + 1), 'department_id' => $department->id,
            'max_seats' => $small ? 10 : ($scenario === 'fewer' ? 12 : ($i < 20 ? 17 : 16)),
            'required_skills' => ['Python', 'SQL'], 'preferred_skills' => [$topic],
            'target_majors' => ['Artificial Intelligence'],
            'description' => "Develop and test $topic tools with Python and SQL",
            'constraints' => $real ? ['min_gpa' => 70 + $i % 5, 'required_majors' => ['Artificial Intelligence'],
                'requires_full_time_commitment' => true] : ['min_gpa' => 70, 'required_majors' => ['AI']],
        ];
        if ($real) {
            $program->positions()->create($fields);
        } else {
            // Synthetic control vectors use the isolated server's label solely for contract checks.
            Position::withoutEvents(fn () => $program->positions()->make($fields)->forceFill([
                'embedding_revision' => (string) Str::uuid(), 'embedding_status' => 'completed',
                'embeddings' => vectors($angle()), 'embedding_model_version' => 'BAAI/bge-m3',
            ])->save());
        }
    }
    for ($i = 0; $i < $count; $i++) {
        $topic = $topics[$i % 6];
        $application = Application::factory()->forProgram($program)->create([
            'status' => 'pending', 'academic_major' => $scenario === 'open' ? 'Invented Degree' : ($i % 2 ? 'AI' : 'الذكاء الاصطناعي'),
            'technical_skills' => $real ? "Python, SQL, $topic" : 'Python, SQL',
            'university' => 'Engineering University', 'field_of_study' => FieldOfStudy::AI_IOT,
            'additional_info' => '', 'gpa' => $real ? $angles->getInt(68, 99) : ($scenario === 'partial' && $i % 5 === 0 ? 65 : 85),
            'cv' => "profile-$i.docx", 'extraction_status' => $real ? 'pending' : 'completed',
            ...($real ? [] : ['embedding_model_version' => 'BAAI/bge-m3', 'cv_embeddings' => vectors($angle()),
                'cv_structured_data' => ['skills' => ['Python', 'SQL']]]),
        ]);
        if ($real) {
            IngestApplicationCvJob::dispatch($application->id);
        }
    }
}

if ($argv[1] === 'init') {
    if (filesize("$dir/phase9.sqlite") || Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Fresh database required');
    }
    foreach (['HR', 'SUPERVISOR'] as $role) {
        $user = User::factory()->create(['email' => "$role@example.test", 'password' => bcrypt(getenv('PHASE9_PASSWORD'))]);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
    }
}
if ($argv[1] !== 'work') {
    fake()->seed(90210 + TrainingProgram::count());
    DB::transaction(fn () => seedCycle($argv[2]));
    exit;
}

config(['filesystems.disks.private.root' => $dir]);
$stats = ['queries' => 0, 'requests' => 0, 'jobs' => 0, 'bytes' => 0];
$start = microtime(true);
DB::listen(function () use (&$stats) {
    $stats['queries']++;
});
Queue::before(function ($event) use (&$stats) {
    $stats['jobs']++;
    $stats['first_pickup'] ??= microtime(true);
    $stats['attempt'] = $event->job->attempts();
});
$app->bind(MatchingServiceClient::class, fn () => new class extends MatchingServiceClient
{
    public function solve(array $payload): array
    {
        global $stats;
        $stats['solve_start'] = microtime(true);

        return parent::solve($payload);
    }
});
$app->bind(AllocationSnapshot::class, fn () => new class(app(MatchingServiceClient::class)) extends AllocationSnapshot
{
    public function build(AllocationRun $run): array
    {
        global $stats;
        $stats['snapshot_start'] = microtime(true);
        $result = parent::build($run);
        $stats['persist_start'] = microtime(true);

        return $result;
    }
});
Event::listen(RequestSending::class, function ($event) use (&$stats) {
    $stats['requests']++;
    $stats['send'] ??= microtime(true);
    $stats['bytes'] += $event->request->toPsrRequest()->getBody()->getSize();
});
Event::listen(ResponseReceived::class, function () use (&$stats) {
    $stats['received'] = microtime(true);
});
Queue::after(function () use (&$stats) {
    $stats['end'] = microtime(true);
});
$exit = Artisan::call('queue:work', ['connection' => 'matching', '--queue' => 'matching',
    '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 3, '--timeout' => config('services.matching.run_timeout'),
    '--memory' => 1024, '--quiet' => true]);
$stats['worker_s'] = microtime(true) - $start;
$stats['rss_kib'] = getrusage()['ru_maxrss'];
$stats['php_bytes'] = memory_get_peak_usage(true);
$stats['php_limit'] = ini_get('memory_limit');
$stats['retry_after'] = config('queue.connections.matching.retry_after');
$stats['timeout'] = config('services.matching.run_timeout');
echo json_encode($stats, JSON_THROW_ON_ERROR);
exit($exit);
