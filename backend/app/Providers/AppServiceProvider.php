<?php

namespace App\Providers;

use App\Console\ServeCommand;
use App\Mail\GmailApiTransport;
use App\Models\Interview;
use App\Models\Milestone;
use App\Models\Position;
use App\Models\PositionDefinition;
use App\Models\TrainingProgram;
use App\Models\ReevaluationRequest;
use App\Observers\PositionObserver;
use App\Policies\EvaluationPolicy;
use App\Policies\InterviewPolicy;
use App\Policies\TaskPolicy;
use App\Queue\SafeFailedJobProvider;
use App\Services\Auth\PasswordLink;
use App\Services\Matching\ProgramPositions;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Foundation\Console\ServeCommand as LaravelServeCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend(LaravelServeCommand::class, fn () => new ServeCommand);
        $this->app->extend('queue.failer', static function ($provider, $app) {
            if ($provider::class !== DatabaseUuidFailedJobProvider::class) {
                return $provider;
            }

            $config = $app['config']['queue.failed'];

            return new SafeFailedJobProvider($app['db'], $config['database'], $config['table']);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->isProduction()) {
            $connection = (new ConfigurationUrlParser)->parseConfiguration(
                config('database.connections.'.config('database.default'))
            );
            if ($connection['driver'] !== 'sqlite') {
                $name = strtolower(trim((string) ($connection['username'] ?? '')));
                if (in_array($name, ['', 'root', 'admin', 'administrator', 'postgres', 'sa', 'dba'], true)
                    || strpbrk($name, '*%') !== false) {
                    throw new \RuntimeException('A dedicated non-administrative database user is required.');
                }
            }
        }

        RateLimiter::for('auth-public', static function (Request $request) {
            $action = $request->route()->getActionMethod();
            $limit = match ($action) {
                'login' => 30,
                'forgotPassword' => 12,
                default => 15,
            };
            return Limit::perMinute($limit)->by($action.'|'.$request->ip());
        });

        $tooManyRequests = static function (Request $request, array $headers) {
            $locale = $request->getPreferredLanguage(['en', 'ar']);

            return response()->json([
                'message' => __('messages.too_many_requests', [], $locale),
            ], 429, $headers);
        };

        RateLimiter::for('api-source', static function (Request $request) use ($tooManyRequests) {
            $limits = [Limit::perMinute(config('api_security.ip_per_minute'))
                ->by('ip:'.$request->ip())->response($tooManyRequests)];
            if ($request->routeIs('applicant-exports.ticket', 'applicant-exports.authorize')) {
                $limits[] = Limit::perMinute(config('api_security.ticket_per_minute'))
                    ->by($request->route()->getName().':'.$request->ip())->response($tooManyRequests);
            }

            return $limits;
        });
        RateLimiter::for('api-account', static fn (Request $request) =>
            Limit::perMinute(config('api_security.account_per_minute'))
                ->by((string) $request->user('api')->getAuthIdentifier())->response($tooManyRequests));

        RateLimiter::for('guest-open-program', static fn (Request $request) =>
            Limit::perMinute(60)->by($request->ip())->response($tooManyRequests));
        RateLimiter::for('guest-program-status', static fn (Request $request) =>
            Limit::perMinute(30)->by($request->ip())->response($tooManyRequests));
        RateLimiter::for('guest-application', static fn (Request $request) => [
            Limit::perMinute(5)->by('minute:'.$request->route()->getActionMethod().'|'.$request->ip())->response($tooManyRequests),
            Limit::perHour(20)->by('hour:'.$request->route()->getActionMethod().'|'.$request->ip())->response($tooManyRequests),
        ]);

        Mail::extend('gmail-api', fn (array $config) => new GmailApiTransport($config));

        if ($proxies = config('app.trusted_proxy_ips')) {
            TrustProxies::at($proxies);
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_PROTO);
        }

        URL::forceRootUrl(config('app.url'));
        if (! app()->environment('local', 'development', 'testing')) {
            URL::forceScheme('https');
        }
        ResetPassword::createUrlUsing([PasswordLink::class, 'url']);
        Gate::policy(ReevaluationRequest::class, EvaluationPolicy::class);
        Gate::policy(Milestone::class, TaskPolicy::class);
        Position::observe(PositionObserver::class);
        TrainingProgram::created(function (TrainingProgram $program) {
            DB::afterCommit(fn () => app(ProgramPositions::class)->populate($program->id));
        });
        PositionDefinition::created(function () {
            DB::afterCommit(fn () => app(ProgramPositions::class)->populateAll());
        });
    }

}
