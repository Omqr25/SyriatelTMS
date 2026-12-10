<?php

namespace App\Providers;

use App\Console\ServeCommand;
use App\Mail\GmailApiTransport;
use App\Models\Interview;
use App\Models\Milestone;
use App\Models\Position;
use App\Models\ReevaluationRequest;
use App\Observers\PositionObserver;
use App\Policies\EvaluationPolicy;
use App\Policies\InterviewPolicy;
use App\Policies\TaskPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Console\ServeCommand as LaravelServeCommand;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('gmail-api', fn (array $config) => new GmailApiTransport($config));

        URL::forceRootUrl(config('app.url'));
        ResetPassword::createUrlUsing(function ($user, string $token) {
            $baseUrl = config('app.frontend_url') ?: config('app.url');

            return rtrim($baseUrl, '/') . '/reset-password'
                . '?token=' . urlencode($token)
                . '&email=' . urlencode($user->email);
        });
        Gate::policy(ReevaluationRequest::class, EvaluationPolicy::class);
        Gate::policy(Milestone::class, TaskPolicy::class);
        Position::observe(PositionObserver::class);
    }

}
