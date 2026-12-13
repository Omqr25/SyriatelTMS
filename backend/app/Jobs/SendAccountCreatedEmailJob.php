<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendAccountCreatedEmailJob implements ShouldQueue
{
    use Queueable, CorrelatesAuditRequests;

    public function __construct(public User $user)
    {
        $this->captureAuditRequest();
    }

    public function handle(AuthService $auth): void
    {
        $auth->sendResetPasswordLink($this->user->email, $this->user->id);
    }
}
