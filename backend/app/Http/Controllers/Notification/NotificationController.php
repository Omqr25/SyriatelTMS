<?php

namespace App\Http\Controllers\Notification;

use App\Services\Audit\AccessDenial;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Notification\NotificationResource;
use App\Services\Notification\NotificationService;
use App\Services\Notification\NotificationDestination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    use ApiResponse;

    public function __construct(protected NotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        return $this->successWithPagination(NotificationResource::collection(
            $this->notifications->sent($request->user(), $this->limit($request))
        ));
    }

    public function myNotifications(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:100',
            'notification_id' => 'sometimes|integer|min:1',
            'filter' => 'sometimes|nullable|in:all,unread,action,announcements',
            'search' => 'sometimes|nullable|string|max:120',
        ]);

        return $this->successWithPagination(NotificationResource::collection(
            $this->notifications->received(
                $request->user(),
                (int) ($validated['limit'] ?? 10),
                $validated['filter'] ?? null,
                $validated['search'] ?? null,
                $validated['notification_id'] ?? null,
            )
        ));
    }

    public function destination(Request $request, int $id, NotificationDestination $destination): JsonResponse
    {
        $user = $request->user();
        $notification = AccessDenial::scopedLookup('notification', fn () => $user->notified()->where('notification_id', $id)
            ->whereHas('notification', fn ($query) => $query->where('type', '<>', \App\Models\Notification::ANNOUNCEMENT_SYNC))
            ->firstOrFail())->notification;
        $role = $user->roles->first()?->role;
        AccessDenial::unless($role, 403);

        return $this->success(['path' => $destination->resolve($notification, $role)]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return $this->success(['unread_count' => $this->notifications->unreadCount($request->user())]);
    }

    public function markAsRead(Request $request, int $id): JsonResponse
    {
        $this->notifications->markAsRead($request->user(), $id);

        return response()->json(['code' => 200, 'message' => 'Notification marked as read.', 'data' => null]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $this->notifications->markAllAsRead($request->user());

        return $this->success(message: 'Notifications marked as read.');
    }

    private function limit(Request $request): int
    {
        return (int) ($request->validate(['limit' => 'sometimes|integer|min:1|max:100'])['limit'] ?? 10);
    }
}
