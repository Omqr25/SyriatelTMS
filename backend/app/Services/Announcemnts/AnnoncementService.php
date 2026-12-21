<?php

namespace App\Services\Announcemnts;

use App\Enums\TrainingProgramOperation;
use App\Services\Training\CurrentProgramRecords;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\ProgramWorkspace;
use App\Exceptions\ProgramLifecycleConflict;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\AnnouncementAudience;
use App\Models\Notification;
use App\Models\TrainingProgram;
use App\Models\Notified;
use App\Models\User;
use App\Services\Notification\InboxPublisher;
use App\Services\Notification\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnnoncementService
{
    public function __construct(
        protected InboxPublisher $inbox,
        protected NotificationService $notifications,
    ) {}

    public function trainerSendAnnouncement(User $sender, array $data)
    {
        abort_unless($sender->trainer, 422, __('announcements.no_recipients'));

        return $this->createAndNotify($sender, $data, $sender->trainer->id);
    }

    public function hrSendAnnouncement(User $sender, array $data)
    {
        return $this->createAndNotify($sender, $data);
    }

    private function eligibleRecipients(int $programId, ?int $trainerId = null, ?int $departmentId = null): Collection
    {
        return User::where('status', UserStatus::ACTIVE)
            ->whereHas('trainee', function (Builder $query) use ($programId, $trainerId, $departmentId) {
                $query->where('status', TraineeStatus::ACTIVE)
                    ->when($trainerId !== null, fn (Builder $query) => $query->where('trainer_id', $trainerId))
                    ->when($departmentId !== null, fn (Builder $query) => $query->where('department_id', $departmentId))
                    ->whereHas('application.trainingProgram', fn (Builder $query) => $query
                        ->operational()->whereKey($programId));
            })
            ->pluck('id');
    }

    public function sendingContext(): array
    {
        $programs = TrainingProgram::operational()
            ->where('start_date', '<=', today(TrainingProgram::TIMEZONE)->toDateString())
            ->limit(2)
            ->get(['id', 'name']);

        return [
            'program' => $programs->count() === 1 ? $programs->first()->only(['id', 'name']) : null,
            'blocked_reason' => match ($programs->count()) {
                0 => 'no_active_program',
                1 => null,
                default => 'multiple_in_progress',
            },
        ];
    }

    private function currentSendingProgramId(): ?int
    {
        $context = $this->sendingContext();
        abort_if($context['blocked_reason'] === 'multiple_in_progress', 409, __('announcements.multiple_in_progress'));

        return $context['program']['id'] ?? null;
    }

    private function createAndNotify(User $sender, array $data, ?int $trainerId = null): Announcement
    {
        return DB::transaction(function () use ($sender, $data, $trainerId) {
            $departmentId = isset($data['department_id']) ? (int) $data['department_id'] : null;
            $currentId = $this->currentSendingProgramId();
            $targetId = ProgramWorkspace::requestedId() ?? $currentId;
            abort_if($targetId === null, 422, __('announcements.no_active_program'));

            $lifecycle = app(ProgramLifecycleGuard::class);
            $program = $lifecycle->lock($targetId);
            $lifecycle->ensureAllowed($program, TrainingProgramOperation::Train);
            if ($program->id !== $currentId) {
                throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
            }
            $recipientIds = $this->eligibleRecipients($program->id, $trainerId, $departmentId);
            abort_if($recipientIds->isEmpty(), 422, __('announcements.no_recipients'));

            $announcement = Announcement::create([
                'title' => $data['title'],
                'description' => $data['description'],
                'publisher_id' => $sender->id,
                'training_program_id' => $program->id,
                'department_id' => $departmentId,
            ]);
            $this->addAudience($announcement, $recipientIds);
            $this->publishAnnouncement($announcement, $sender, $recipientIds);

            return $announcement->load(['publisher', 'department'])->loadCount('audiences');
        }, 3);
    }

    public function update(User $sender, int $id, array $data): Announcement
    {
        return DB::transaction(function () use ($sender, $id, $data) {
            $announcement = $this->ownedAnnouncement($sender, $id);
            $previous = $announcement->audiences()->pluck('audience_id');
            $announcement->fill($data);
            if (! $announcement->isDirty()) {
                return $announcement->load(['publisher', 'department'])->loadCount('audiences');
            }
            if ($announcement->training_program_id !== $this->currentSendingProgramId()) {
                throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
            }

            $eligible = $this->eligibleRecipients($announcement->training_program_id, departmentId: $announcement->department_id);
            $recipients = $announcement->isDirty('department_id') ? $eligible : $previous;
            abort_if($recipients->isEmpty() && $announcement->isDirty('department_id'), 422, __('announcements.no_recipients'));

            $added = $recipients->diff($previous);
            $removed = $previous->diff($recipients);
            $announcement->save();

            $announcement->audiences()->whereIn('audience_id', $removed)->delete();
            $this->addAudience($announcement, $added);

            Notification::where('event_key', "announcement:$id")
                ->update(['description' => $this->notificationDescription($announcement)]);
            if ($removed->isNotEmpty()) {
                Notified::whereIn('notified_id', $removed)
                    ->whereIn('notification_id', Notification::forAnnouncements([$id])->select('id'))
                    ->delete();
            }

            $updatedRecipients = $recipients->intersect($eligible);
            if ($updatedRecipients->isNotEmpty()) {
                $this->inbox->publish(
                    $sender, $updatedRecipients, 'announcement', "$id:update:".Str::uuid(),
                    'Announcement Updated', 'An announcement was updated: '.$announcement->title,
                    ['announcement_id' => $id],
                );
            }
            $this->syncTrainees($sender, $removed);

            return $announcement->load(['publisher', 'department'])->loadCount('audiences');
        }, 3);
    }

    public function delete(User $sender, int $id): void
    {
        DB::transaction(function () use ($sender, $id) {
            $announcement = $this->ownedAnnouncement($sender, $id);
            $recipients = $announcement->audiences()->pluck('audience_id');
            Notification::forAnnouncements([$id])->delete();
            $announcement->delete();
            $this->syncTrainees($sender, $recipients);
        }, 3);
    }

    private function ownedAnnouncement(User $sender, int $id): Announcement
    {
        $target = Announcement::where('publisher_id', $sender->id)->findOrFail($id);
        if (! $target->training_program_id) {
            throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_UNRESOLVED');
        }
        $program = app(ProgramLifecycleGuard::class)->lock($target->training_program_id);
        $announcement = Announcement::where('publisher_id', $sender->id)->lockForUpdate()->findOrFail($id);
        app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Train, $announcement->training_program_id);
        abort_if($announcement->survey_id !== null, 409, __('survey_lifecycle.announcement_read_only'));

        return $announcement;
    }

    private function addAudience(Announcement $announcement, Collection $recipientIds): void
    {
        $announcement->audiences()->createMany(
            $recipientIds->map(fn (int $id) => ['audience_id' => $id])->all()
        );
    }

    private function publishAnnouncement(Announcement $announcement, User $sender, Collection $recipientIds): void
    {
        $this->inbox->publish(
            $sender, $recipientIds, 'announcement', (string) $announcement->id,
            'New Announcement', $this->notificationDescription($announcement),
            ['announcement_id' => $announcement->id],
        );
    }

    private function notificationDescription(Announcement $announcement): string
    {
        return 'A new announcement was published: '.$announcement->title;
    }

    private function syncTrainees(User $sender, Collection $recipients): void
    {
        if ($recipients->isNotEmpty()) {
            $this->inbox->publish(
                $sender, $recipients, Notification::ANNOUNCEMENT_SYNC, (string) Str::uuid(),
                'Announcement synchronization', '',
            );
        }
    }

    public function getForTrainee(User $trainee)
    {
        return DB::transaction(function () use ($trainee) {
            $announcements = Announcement::withWhereHas(
                'traineeAudience',
                fn ($query) => $query->where('audience_id', $trainee->id),
            )->where(fn ($query) => $query->whereNull('training_program_id')
                ->orWhereHas('trainingProgram', fn ($query) => $query->operational()))
                ->with(['publisher', 'survey'])->latest()->orderByDesc('id')->get();

            $unread = $announcements->pluck('traineeAudience')->where('read', false);
            if ($unread->isNotEmpty()) {
                AnnouncementAudience::where('audience_id', $trainee->id)
                    ->whereKey($unread->pluck('id')->all())->update(['read' => true]);
                $unread->each(fn (AnnouncementAudience $audience) => $audience->read = true);
            }

            $this->notifications->markViewedAnnouncements($trainee, $announcements->modelKeys());

            return $announcements;
        });
    }

    public function getSentByMe(User $user, bool $current = false)
    {
        return Announcement::where('publisher_id', $user->id)
            ->when($current, fn ($query) => $query->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id')))
            ->when($current ? null : ProgramWorkspace::selected(), fn ($query, $program) => $query->where('training_program_id', $program->id))
            ->with(['publisher', 'department', 'survey', 'trainingProgram'])->withCount('audiences')
            ->latest()->orderByDesc('id')->get();
    }
}
