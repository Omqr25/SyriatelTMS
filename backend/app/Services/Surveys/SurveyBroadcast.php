<?php

namespace App\Services\Surveys;

use App\Enums\SurveyParticipationStatus;
use App\Models\Notification;
use App\Models\Survey;
use App\Models\Trainee;
use App\Services\Notification\InboxPublisher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SurveyBroadcast
{
    public function __construct(private InboxPublisher $inbox) {}

    /** Enroll recipients under the parent survey's transaction and row lock. */
    public function enroll(Survey $survey, Collection $trainees, CarbonInterface $now): void
    {
        if ($trainees->isEmpty()) {
            return;
        }

        $announcement = $survey->announcement()->firstOrCreate([], [
            'training_program_id' => $survey->training_program_id,
            'publisher_id' => $survey->created_by,
            'title' => Str::limit('New survey: '.$survey->title, 252),
            'description' => filled($survey->description) ? $survey->description : 'A new survey is available for your training program.',
        ]);

        foreach ($trainees->chunk(300) as $batch) {
            $departments = $survey->is_anonymous ? collect() : Trainee::whereKey($batch->pluck('id')->all())
                ->with('department:id,name')->get(['id', 'department_id'])->keyBy('id');
            $survey->recipients()->insert($batch->map(fn ($trainee) => [
                'survey_id' => $survey->id,
                'trainee_id' => $trainee->id,
                'user_id' => $trainee->user_id,
                'department_snapshot_id' => $departments->get($trainee->id)?->department_id,
                'department_snapshot_name' => $departments->get($trainee->id)?->department?->name,
                'participation_status' => SurveyParticipationStatus::PENDING->value,
                'enrolled_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
            $announcement->audiences()->insert($batch->map(fn ($trainee) => [
                'announcement_id' => $announcement->id,
                'audience_id' => $trainee->user_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }

        $this->publish(
            $survey, $trainees->pluck('user_id'), Notification::SURVEY_PUBLISHED, (string) $survey->id,
            'New survey', $survey->title, ['announcement_id' => $announcement->id],
        );
    }

    public function publish(
        Survey $survey,
        iterable $userIds,
        string $type,
        string $eventId,
        string $title,
        string $description,
        array $metadata = [],
    ): Notification {
        return $this->inbox->publish($survey->creator, $userIds, $type, $eventId, $title, $description, $metadata + [
            'survey_id' => $survey->id,
            'survey_title' => $survey->title,
            'inbox_path' => '/trainee/surveys/'.$survey->id,
        ]);
    }
}
