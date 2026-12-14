<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('last_login_at')->nullable()->index();
            $table->dateTime('restored_at')->nullable();
            $table->text('password_history')->nullable();
        });
        $this->backfillLogins();
    }

    public function backfillLogins(): void
    {
        // Audit timestamps are UTC. User dates use the application timezone.
        $logins = DB::table('security_audit_events')
            ->where('actor_type', 'user')->where('action', 'login')->where('outcome', 'success')
            ->whereNotNull('actor_id')->groupBy('actor_id')
            ->selectRaw('actor_id, MAX(occurred_at) AS last_login')
            ->lazyById(500, 'actor_id');

        foreach ($logins as $login) {
            $when = Carbon::parse($login->last_login, 'UTC')->setTimezone(config('app.timezone'));
            DB::table('users')->where('id', $login->actor_id)->whereNull('last_login_at')
                ->where('created_at', '<=', $when)->update(['last_login_at' => $when]);
        }
    }

    public function down(): void
    {
        throw new LogicException('Rollback would erase password history and account inactivity dates.');
    }
};
