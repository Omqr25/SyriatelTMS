<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureApiSessionIsCurrent;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class A1RouteTest extends TestCase
{
    public function test_all_private_routes_have_session_and_authorization_checks(): void
    {
        $this->assertSame(0, Artisan::call('route:list', ['--path' => 'api/v1', '--json' => true]));
        $routes = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($routes);
        $public = [
            'POST application', 'POST application/verify', 'GET|HEAD auth/password-policy', 'POST auth/login', 'POST auth/forgotPassword', 'POST auth/reset-password',
            'GET|HEAD gallery', 'GET|HEAD gallery/{photo}/image', 'GET|HEAD training_program',
            'GET|HEAD training_program/openProgram', 'GET|HEAD training_program/{training_program_id}',
            'GET|HEAD training_program/{training_program_id}/checkProgramStatus',
        ];
        // Pin individually reviewed actor-scoped actions. No wildcard controller exemptions.
        $scoped = [
            'GET|HEAD absence/findAll' => 'Attendance\\AbsenceController@findAll',
            'GET|HEAD vacation_request/find/{request_id}' => 'Attendance\\VacationRequestController@find',
            'POST auth/changePassword' => 'Auth\\AuthController@changePassword',
            'POST auth/activity' => 'Auth\AuthController@activity',
            'GET|HEAD auth/logout' => 'Auth\\AuthController@logout',
            'GET|HEAD notification' => 'Notification\\NotificationController@index',
            'GET|HEAD notification/sentByMe' => 'Notification\\NotificationController@index',
            'GET|HEAD notification/myNotifications' => 'Notification\\NotificationController@myNotifications',
            'GET|HEAD notification/unread-count' => 'Notification\\NotificationController@unreadCount',
            'GET|HEAD notification/{id}/destination' => 'Notification\\NotificationController@destination',
            'PATCH notification/{id}/read' => 'Notification\\NotificationController@markAsRead',
            'PATCH notification/read-all' => 'Notification\\NotificationController@markAllAsRead',
            'POST notification/device-tokens' => 'Notification\\DeviceTokenController@storeToken',
            'DELETE notification/device-tokens' => 'Notification\\DeviceTokenController@deleteToken',
        ];
        $gaps = [];
        foreach ($routes as $route) {
            $key = $route['method'].' '.substr($route['uri'], strlen('api/v1/'));
            if (in_array($key, $public, true)) {
                continue;
            }
            $middleware = $route['middleware'];
            $missing = array_diff(['auth:api', EnsureApiSessionIsCurrent::class], $middleware);
            if (!preg_grep('/^role:(HR|TRAINEE|SUPERVISOR)(,(HR|TRAINEE|SUPERVISOR))*$/D', $middleware)
                && (!isset($scoped[$key]) || $route['action'] !== 'App\\Http\\Controllers\\'.$scoped[$key])) {
                $missing[] = 'role or reviewed action';
            }
            if ($missing) {
                $gaps[$key] = $missing;
            }
        }
        $this->assertSame([], $gaps);
    }
}
