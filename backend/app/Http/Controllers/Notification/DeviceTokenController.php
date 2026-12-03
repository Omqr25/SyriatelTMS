<?php

namespace App\Http\Controllers\Notification;

use App\Enums\UserStatus;
use App\Exceptions\TrainingProgramEnded;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\StoreDeviceTokenRequest;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeviceTokenController extends Controller
{
    use ApiResponse;
    public function storeToken(StoreDeviceTokenRequest $request)
    {
        $data = $request->validated();
        $authenticated = $request->user('api');

        $device = DB::transaction(function () use ($authenticated, $data) {
            // A request admitted before revocation must not restore a deleted push registration.
            $user = User::lockForUpdate()->find($authenticated->id);
            if (! $user || $user->status !== UserStatus::ACTIVE || (int) $user->session_version !== (int) $authenticated->session_version) {
                throw new AuthenticationException(guards: ['api']);
            }
            if ($user->hasCompletedTraining()) {
                throw new TrainingProgramEnded;
            }

            return DeviceToken::updateOrCreate(
                ['token' => $data['token']],
                ['user_id' => $user->id, 'platform' => $data['platform'] ?? 'web', 'last_used_at' => now()],
            );
        }, 3);

        return $this->success($device);
    }

    public function deleteToken(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:'.DeviceToken::MAX_TOKEN_LENGTH],
        ]);

        $request->user('api')->deviceTokens()
            ->where('token', $validated['token'])
            ->delete();

        return response()->json([
            'code' => 200,
            'message' => 'Browser unregistered from push notifications.',
            'data' => null,
        ]);
    }

}
