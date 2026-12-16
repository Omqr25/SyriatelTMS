<?php

namespace App\Services\Notification;

use App\Services\Audit\AccessDenial;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class NotificationService
{
    private const ACTIONABLE_TYPES = [
        'task_assigned',
        'task_evidence_submitted',
        'task_feedback_added',
        'application_assigned',
        'interview',
        'interview_evaluated',
        'reevaluation_request_created',
        'vacation_request_created',
        'vacation_request_decided',
        Notification::SURVEY_PUBLISHED,
        Notification::SURVEY_REMINDER,
        Notification::SURVEY_CLOSING_SOON,
    ];

    public function sent(User $user, int $limit): LengthAwarePaginator
    {
        return $user->sentNotifications()->visibleInInbox()->latest()->orderByDesc('id')->paginate($limit);
    }

    public function received(User $user, int $limit, ?string $filter = null, ?string $search = null, ?int $notificationId = null): LengthAwarePaginator
    {
        $query = Notification::query()
            ->join('notifieds', 'notifications.id', '=', 'notifieds.notification_id')
            ->where('notifieds.notified_id', $user->id)
            ->visibleInInbox()
            ->when($notificationId, fn ($query) => $query->where('notifications.id', $notificationId))
            ->with('notifier:id,name')
            ->select('notifications.*', 'notifieds.read_at as recipient_read_at')
            ->withCasts(['recipient_read_at' => 'datetime']);

        match ($filter) {
            'unread' => $query->whereNull('notifieds.read_at'),
            'action' => $query->whereIn('notifications.type', self::ACTIONABLE_TYPES),
            'announcements' => $query->whereIn('notifications.type', ['announcement', Notification::SURVEY_PUBLISHED]),
            default => null,
        };

        $search = trim($search ?? '');
        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search, 'UTF-8')).'%';
            $query->where(function (Builder $subQuery) use ($like) {
                $subQuery->whereRaw("LOWER(notifications.title) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(notifications.description) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        return $query
            ->latest('notifications.created_at')
            ->orderByDesc('notifications.id')
            ->paginate($limit);
    }

    public function unreadCount(User $user): int
    {
        return $user->notified()->whereNull('read_at')
            ->whereHas('notification', fn ($query) => $query->visibleInInbox())
            ->count();
    }

    public function markAsRead(User $user, int $notificationId): void
    {
        $recipient = AccessDenial::scopedLookup('notification', fn () => $user->notified()->where('notification_id', $notificationId)
            ->whereHas('notification', fn ($query) => $query->visibleInInbox())
            ->firstOrFail());
        $user->notified()->whereKey($recipient->id)->whereNull('read_at')
            ->update(['read_at' => now(), 'read' => true]);
    }

    public function markAllAsRead(User $user): void
    {
        $user->notified()->whereNull('read_at')
            ->whereHas('notification', fn ($query) => $query->visibleInInbox())
            ->update(['read_at' => now(), 'read' => true]);
    }

    public function markViewedAnnouncements(User $user, array $announcementIds): void
    {
        if ($announcementIds === []) {
            return;
        }

        $user->notified()->whereNull('read_at')
            ->whereIn('notification_id', Notification::forAnnouncements($announcementIds)
                ->orWhere(fn (Builder $query) => $query->where('type', Notification::SURVEY_PUBLISHED)
                    ->whereIn('metadata->announcement_id', $announcementIds))->select('id'))
            ->update(['read_at' => now(), 'read' => true]);
    }
}
