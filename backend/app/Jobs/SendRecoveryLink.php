<?php

namespace App\Jobs;

use App\Services\Auth\AuthService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendRecoveryLink implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(private string $email) {}

    public function handle(AuthService $auth): void
    {
        $auth->sendResetPasswordLink($this->email);
    }
}
