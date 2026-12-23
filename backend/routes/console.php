<?php

use App\Jobs\TestQueueJob;
use App\Services\Surveys\SurveyLifecycle;
use App\Services\Surveys\SurveyReminderService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
if (app()->environment('local')) {
    Artisan::command('tms:test-email {recipient}', function (string $recipient) {
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $this->error('Enter a valid recipient email address.');

            return \Symfony\Component\Console\Command\Command::INVALID;
        }

        Mail::raw('This is a test email from Syriatel TMS.', function ($message) use ($recipient) {
            $message->to($recipient)->subject('Syriatel TMS Email Test');
        });
        $this->info('Test email submitted to the configured mail transport.');
    })->purpose('Test the configured mail transport from a local environment');

    Artisan::command('tms:test-queue', function () {
        TestQueueJob::dispatch();
        $this->info('Test job dispatched to the configured queue.');
    })->purpose('Dispatch a test job from a local environment');
}

Artisan::command('notifications:deliver {--limit=25}', function (\App\Services\Notification\InboxPushDelivery $delivery) {
    $remaining = $delivery->recover(max(1, min(100, (int) $this->option('limit'))));
    $this->info("Due notification deliveries remaining: $remaining");
})->purpose('Deliver pending inbox pushes and recover missed queue dispatches');

Artisan::command('applicant-exports:reconcile', function (\App\Services\Training\ApplicantExport\ExportQueue $queue) {
    $queue->reconcile();
})->purpose('Reconcile interrupted applicant exports and enqueue bounded work');
Schedule::command('applicant-exports:reconcile')->everyMinute()->withoutOverlapping(5);

Schedule::call([\App\Services\Training\EnglishScoreWorkbook::class, 'cleanScratch'])->hourly();
Schedule::command('model:prune', ['--model' => [\App\Models\EnglishScoreImport::class]])->daily();
Schedule::command('notifications:deliver')->everyMinute()->withoutOverlapping(10)->runInBackground();
Artisan::command('surveys:lifecycle', function (SurveyLifecycle $lifecycle) {
    $lifecycle->tick();
})->purpose('Open scheduled surveys and close expired surveys');
Artisan::command('surveys:send-reminders', function (SurveyReminderService $reminders) {
    $reminders->run();
})->purpose('Send due daily and closing-soon survey reminders');
Schedule::command('surveys:lifecycle')->everyMinute()->withoutOverlapping(5);
Schedule::command('surveys:send-reminders')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('training-programs:remind-hr')->hourly()->withoutOverlapping();
Schedule::command('training-programs:remind-hr-to-archive')->hourly()->withoutOverlapping();
Schedule::command('evaluations:expire-requests')->everyMinute()->withoutOverlapping();
Schedule::command('training-programs:update-status')
    ->everyMinute()->withoutOverlapping(10);
Schedule::command('app:update-overdue-tasks')
    ->everyMinute();


Artisan::command('certificates:clean-packages', function (\App\Services\Certificate\CertificateTemporaryCleanup $cleanup) {
    $this->info($cleanup->run().' expired certificate packages or temporary artifacts removed.');
})->purpose('Remove expired private certificate packages and abandoned certificate work');
Schedule::command('certificates:clean-packages')->hourly()->withoutOverlapping(10);

Artisan::command('accounts:disable-dormant', function () {
    $this->info('Accounts disabled: '.\App\Services\Auth\AccountLifecycle::disableDormant());
})->purpose('Revoke accounts past the configured inactivity window');
Schedule::command('accounts:disable-dormant')->hourly()->withoutOverlapping();

Artisan::command('accounts:restore {id}', function () {
    $id = (string) $this->argument('id');
    if (! ctype_digit($id) || ! \App\Services\Auth\AccountLifecycle::restore((int) $id)) {
        $this->error('No eligible locked or dormant account.');
        return 1;
    }
    $this->info('Restored. The user must request a password reset.');
})->purpose('Restore a verified locked or dormant account without reinstating its credentials');

Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('guest_application_sessions')
    ->where('expires_at', '<=', now())->delete())->hourly();

// Laravel's database cache normally removes expired keys when read again. Nonces are unique.
Artisan::command('api:prune-credentials', function () {
    $store = \Illuminate\Support\Facades\Cache::getStore();
    if ($store instanceof \Illuminate\Cache\DatabaseStore) {
        $table = config('cache.stores.'.config('cache.default').'.table');
        $store->getConnection()->table($table)->where('expiration', '<=', now()->timestamp)
            ->where(fn ($q) => $q->where('key', 'like', $store->getPrefix().'api-nonce:%')
                ->orWhere('key', 'like', $store->getPrefix().'export:handoff:%')
                ->orWhere('key', 'like', $store->getPrefix().'export:download:%'))
            ->delete();
    }
})->purpose('Remove expired request nonces and applicant export credentials from the database cache');
Schedule::command('api:prune-credentials')->everyTenMinutes()->withoutOverlapping();

// Catch pre-existing programs and additions deferred while an allocation was running.
Artisan::command('matching:populate-positions', function (\App\Services\Matching\ProgramPositions $positions) {
    $positions->populateAll();
});
Schedule::command('matching:populate-positions')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('matching:reconcile-recommendations', function () {
    if (\App\Services\MatchingServiceClient::configured()) {
        \App\Models\TrainingProgram::operational()->select('id')->eachById(
            fn ($program) => \App\Services\Matching\Recommendations::queue($program->id)
        );
    }
})->purpose('Recover missed or interrupted individual recommendations');
Schedule::command('matching:reconcile-recommendations')->everyFifteenMinutes()->withoutOverlapping();
