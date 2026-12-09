<?php

namespace App\Services\Surveys;

use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyReminderType;
use App\Enums\SurveyStatus;
use App\Models\Notification;
use App\Models\Survey;
use App\Models\SurveyRecipient;
use App\Models\SurveyReminderLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SurveyReminderService
{
    public function __construct(
        private SurveyRoster $roster,
        private SurveyBroadcast $broadcast,
    ) {}

    public function run(): void
    {
        Survey::where('status', SurveyStatus::OPEN)->where('closes_at', '>', now())
            ->select('id')->chunkById(100, function ($surveys) {
                foreach ($surveys as $candidate) {
                    $this->process($candidate->id);
                }
            });
    }

    private function process(int $id): void
    {
        DB::transaction(function () use ($id) {
            if (! Survey::whereKey($id)->exists()) {
                return;
            }
            $survey = Survey::lockForLifecycle($id);
            if ($this->roster->denial($survey->trainingProgram, $survey->include_completed_trainees)) {
                return;
            }
            $now = now()->toImmutable();
            if (! $survey || $survey->status !== SurveyStatus::OPEN || $now >= $survey->closes_at) {
                return;
            }

            $recipients = $survey->recipients()->whereIn('participation_status', [
                SurveyParticipationStatus::PENDING, SurveyParticipationStatus::DRAFT,
            ])->whereNull('excluded_at')->get();
            if ($recipients->isEmpty()) {
                return;
            }

            $eligible = $this->roster->forSurvey($survey)->whereIn('id', $recipients->pluck('trainee_id'))
                ->pluck('user_id', 'id');
            [$remaining, $excluded] = $recipients->partition(fn (SurveyRecipient $recipient) => (int) $eligible->get($recipient->trainee_id) === (int) $recipient->user_id);
            if ($excluded->isNotEmpty()) {
                $survey->recipients()->whereIn('id', $excluded->pluck('id'))->update([
                    'participation_status' => SurveyParticipationStatus::EXCLUDED,
                    'excluded_at' => $now,
                ]);
                $survey->announcement?->audiences()->whereIn('audience_id', $excluded->pluck('user_id'))->delete();
            }

            $this->sendDaily($survey, $remaining, $now);
            $this->sendClosingSoon($survey, $remaining, $now);
        }, 3);
    }

    private function sendDaily(Survey $survey, Collection $recipients, CarbonInterface $now): void
    {
        $day = (int) floor($survey->opens_at->diffInHours($now) / 24);
        if ($day < 1 || $recipients->isEmpty()) {
            return;
        }

        $periodKey = 'day_'.$day;
        $due = $recipients->filter(fn (SurveyRecipient $recipient) => $recipient->enrolled_at <= $now->subHours(24)
            && (! $recipient->last_reminded_at || $recipient->last_reminded_at <= $now->subHours(24)));
        $due = $this->withoutLog($survey, $due, SurveyReminderType::DAILY, $periodKey);
        foreach ($due->groupBy(fn (SurveyRecipient $recipient) => $recipient->participation_status->value) as $group => $batch) {
            $inProgress = $group === SurveyParticipationStatus::DRAFT->value;
            $notification = $this->broadcast->publish(
                $survey, $batch->pluck('user_id'), Notification::SURVEY_REMINDER, "$survey->id:d$day:$group",
                $inProgress ? 'Finish your survey draft' : 'Survey reminder', $survey->title,
                ['participation_status' => $group],
            );
            $this->log($survey, $batch, SurveyReminderType::DAILY, $periodKey, $notification, $now);
        }
    }

    private function sendClosingSoon(Survey $survey, Collection $recipients, CarbonInterface $now): void
    {
        if ($survey->closing_reminder_sent_at || $survey->closes_at > $now->addHours(2) || $recipients->isEmpty()) {
            return;
        }

        $deadline = $survey->closes_at->getTimestamp();
        $periodKey = 'closing_'.$deadline;
        $outstanding = $this->withoutLog($survey, $recipients, SurveyReminderType::CLOSING_SOON, $periodKey);
        $due = $outstanding->filter(fn (SurveyRecipient $recipient) => ! $recipient->last_reminded_at
            || $recipient->last_reminded_at <= $now->subHours(2));
        if ($due->isNotEmpty()) {
            $notification = $this->broadcast->publish(
                $survey, $due->pluck('user_id'), Notification::SURVEY_CLOSING_SOON, "$survey->id:$deadline",
                'Survey closing soon', $survey->title, ['deadline' => $deadline],
            );
            $this->log($survey, $due, SurveyReminderType::CLOSING_SOON, $periodKey, $notification, $now);
        }

        if ($due->count() === $outstanding->count()) {
            $survey->closing_reminder_sent_at = $now;
            $survey->save();
        }
    }

    private function withoutLog(Survey $survey, Collection $recipients, SurveyReminderType $type, string $period): Collection
    {
        $reminded = SurveyReminderLog::where('survey_id', $survey->id)->where('reminder_type', $type)
            ->where('period_key', $period)->pluck('survey_recipient_id')->flip();

        return $recipients->reject(fn (SurveyRecipient $recipient) => $reminded->has($recipient->id));
    }

    private function log(
        Survey $survey,
        Collection $recipients,
        SurveyReminderType $type,
        string $period,
        Notification $notification,
        CarbonInterface $now,
    ): void {
        foreach ($recipients->chunk(300) as $batch) {
            SurveyReminderLog::insert($batch->map(fn (SurveyRecipient $recipient) => [
                'survey_id' => $survey->id,
                'survey_recipient_id' => $recipient->id,
                'notification_id' => $notification->id,
                'reminder_type' => $type->value,
                'period_key' => $period,
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
            $survey->recipients()->whereIn('id', $batch->pluck('id'))->increment('reminder_count', 1, ['last_reminded_at' => $now]);
        }
        $recipients->each(fn (SurveyRecipient $recipient) => $recipient->last_reminded_at = $now);
    }
}
