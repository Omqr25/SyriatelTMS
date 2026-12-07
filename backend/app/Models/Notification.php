<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    public const ANNOUNCEMENT_SYNC = 'announcement_sync';

    public const SURVEY_PUBLISHED = 'survey_published';

    public const SURVEY_REMINDER = 'survey_reminder';

    public const SURVEY_CLOSING_SOON = 'survey_closing_soon';

    public const SURVEY_TYPES = [self::SURVEY_PUBLISHED, self::SURVEY_REMINDER, self::SURVEY_CLOSING_SOON];

    protected $fillable = [
        'title',
        'description',
        'notifier_id',
        'event_key',
        'type',
        'metadata',
    ];

    protected $casts = ['metadata' => 'array'];

    public function scopeVisibleInInbox(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('notifications.type')
            ->orWhere('notifications.type', '<>', self::ANNOUNCEMENT_SYNC))
            ->whereNotExists(fn ($archive) => $archive->selectRaw('1')->from('announcements')
                ->join('training_programs', 'training_programs.id', '=', 'announcements.training_program_id')
                ->whereColumn('announcements.id', 'notifications.metadata->announcement_id')
                ->where(fn ($program) => $program->whereNotNull('training_programs.archived_at')
                    ->orWhereNotNull('training_programs.completed_on')
                    ->orWhere('training_programs.end_date', '<', today(TrainingProgram::TIMEZONE)->toDateString())));
    }

    public function scopeForAnnouncements(Builder $query, array $announcementIds): Builder
    {
        $originalEvents = array_map(fn ($id) => "announcement:$id", $announcementIds);

        return $query->where('type', 'announcement')->where(fn (Builder $query) => $query
            ->whereIn('event_key', $originalEvents)
            ->orWhereIn('metadata->announcement_id', $announcementIds));
    }

    public function notifier()
    {
        return $this->belongsTo(User::class, 'notifier_id');
    }

    public function notified()
    {
        return $this->hasMany(Notified::class);
    }


}
