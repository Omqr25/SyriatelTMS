<?php

namespace App\Services\Surveys;

use App\Enums\SurveyStatus;
use App\Models\Survey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SurveyLifecycle
{
    public function __construct(
        private SurveyBuilder $builder,
        private SurveyRoster $roster,
        private SurveyBroadcast $broadcast,
    ) {}

    public function publish(int $id, array $data): Survey
    {
        return $this->mutate($id, function (Survey $survey, CarbonInterface $now) use ($data) {
            $this->builder->assertRevision($survey, (int) $data['expected_revision']);
            $scheduled = in_array($data['start_mode'], ['schedule', 'scheduled'], true);
            abort_unless($survey->status === SurveyStatus::DRAFT
                || ($survey->status === SurveyStatus::SCHEDULED && ! $scheduled), 409, __('survey_lifecycle.invalid_state'));
            $this->builder->assertPublishable($survey);

            $opensAt = $scheduled ? $this->parseDate($data['opens_at'] ?? null, 'opens_at') : $now;
            if ($scheduled && $opensAt <= $now) {
                throw ValidationException::withMessages(['opens_at' => __('survey_lifecycle.future_open')]);
            }
            $closesAt = isset($data['closes_at'])
                ? $this->parseDate($data['closes_at'], 'closes_at')
                : $this->deadlineFromDuration($survey, $opensAt);
            if (! $survey->include_completed_trainees && $closesAt > $survey->trainingProgram->completionAt()) {
                throw ValidationException::withMessages(['closes_at' => __('survey_lifecycle.program_cutoff')]);
            }
            if ($closesAt <= $opensAt) {
                throw ValidationException::withMessages(['closes_at' => __('survey_lifecycle.close_after_open')]);
            }

            $trainees = $this->roster->forSurvey($survey)->orderBy('id')->get(['id', 'user_id']);
            if ($trainees->isEmpty()) {
                throw ValidationException::withMessages(['training_program_id' => __('survey_lifecycle.no_recipients')]);
            }

            $survey->fill(['opens_at' => $opensAt, 'closes_at' => $closesAt]);
            if ($scheduled) {
                $survey->status = SurveyStatus::SCHEDULED;
                $this->saveTransition($survey);
            } else {
                $this->open($survey, $trainees, $now);
            }
        });
    }

    public function extendDeadline(int $id, string $closesAt): Survey
    {
        return $this->mutate($id, function (Survey $survey, CarbonInterface $now) use ($closesAt) {
            $this->assertOpen($survey, $now);
            $deadline = $this->parseDate($closesAt, 'closes_at');
            if (! $survey->include_completed_trainees && $deadline > $survey->trainingProgram->completionAt()) {
                throw ValidationException::withMessages(['closes_at' => __('survey_lifecycle.program_cutoff')]);
            }
            if ($deadline <= $survey->closes_at) {
                throw ValidationException::withMessages(['closes_at' => __('survey_lifecycle.extend_only')]);
            }

            $survey->fill(['closes_at' => $deadline, 'closing_reminder_sent_at' => null]);
            $this->saveTransition($survey);
        });
    }

    public function close(int $id): Survey
    {
        return $this->mutate($id, function (Survey $survey, CarbonInterface $now) {
            $this->assertOpen($survey, $now);
            $survey->fill(['status' => SurveyStatus::CLOSED, 'closes_at' => $now, 'closed_early_at' => $now]);
            $this->saveTransition($survey);
        });
    }

    public function archive(int $id, ?int $expectedRevision = null): Survey
    {
        return $this->mutate($id, function (Survey $survey) use ($expectedRevision) {
            if ($expectedRevision !== null) {
                $this->builder->assertRevision($survey, $expectedRevision);
            }
            abort_unless(in_array($survey->status, [SurveyStatus::CLOSED, SurveyStatus::SCHEDULED], true),
                409, __('survey_lifecycle.invalid_state'));

            $survey->status = SurveyStatus::ARCHIVED;
            $this->saveTransition($survey);
        });
    }

    public function unpublish(int $id, int $expectedRevision): Survey
    {
        return $this->mutate($id, function (Survey $survey) use ($expectedRevision) {
            $this->builder->assertRevision($survey, $expectedRevision);
            abort_unless($survey->status === SurveyStatus::SCHEDULED, 409, __('survey_lifecycle.invalid_state'));

            $survey->fill(['status' => SurveyStatus::DRAFT, 'opens_at' => null, 'closes_at' => null]);
            $this->saveTransition($survey);
        });
    }

    public function tick(): void
    {
        $now = now();
        Survey::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('status', SurveyStatus::SCHEDULED)->where('opens_at', '<=', $now))
                ->orWhere(fn ($query) => $query->where('status', SurveyStatus::OPEN)
                    ->where(fn ($query) => $query->where('closes_at', '<=', $now)->orWhere('include_late_joiners', true))))
            ->select('id')->chunkById(100, function ($surveys) {
                foreach ($surveys as $candidate) {
                    $this->advance($candidate->id);
                }
            });
    }

    private function advance(int $id): void
    {
        DB::transaction(function () use ($id) {
            if (! Survey::whereKey($id)->exists()) {
                return;
            }
            $survey = Survey::lockForLifecycle($id);
            if ($this->roster->denial($survey->trainingProgram, $survey->include_completed_trainees)) {
                return;
            }
            $now = now();
            if (! $survey || ! in_array($survey->status, [SurveyStatus::SCHEDULED, SurveyStatus::OPEN], true)) {
                return;
            }

            if ($survey->closes_at <= $now) {
                $survey->status = SurveyStatus::CLOSED;
                $this->saveTransition($survey);

                return;
            }

            if ($survey->status === SurveyStatus::SCHEDULED && $survey->opens_at <= $now) {
                $trainees = $this->roster->forSurvey($survey)->orderBy('id')->get(['id', 'user_id']);
                if ($trainees->isNotEmpty()) {
                    $this->open($survey, $trainees, $now);
                }
            } elseif ($survey->status === SurveyStatus::OPEN && $survey->include_late_joiners) {
                $newTrainees = $this->roster->forSurvey($survey)
                    ->whereNotIn('id', $survey->recipients()->select('trainee_id'))
                    ->whereNotIn('user_id', $survey->recipients()->select('user_id'))
                    ->orderBy('id')->get(['id', 'user_id']);
                $this->broadcast->enroll($survey, $newTrainees, $now);
            }
        }, 3);
    }

    private function mutate(int $id, callable $operation): Survey
    {
        return DB::transaction(function () use ($id, $operation) {
            $survey = Survey::lockForLifecycle($id);
            $this->roster->ensureOperational($survey->trainingProgram, $survey->include_completed_trainees);
            $operation($survey, now()->toImmutable());

            return $survey;
        }, 3);
    }

    private function open(Survey $survey, Collection $trainees, CarbonInterface $now): void
    {
        $survey->fill(['status' => SurveyStatus::OPEN, 'published_at' => $now]);
        $this->saveTransition($survey);
        $this->broadcast->enroll($survey, $trainees, $now);
    }

    private function saveTransition(Survey $survey): void
    {
        $survey->revision++;
        $survey->save();
    }

    private function assertOpen(Survey $survey, CarbonInterface $now): void
    {
        abort_unless($survey->status === SurveyStatus::OPEN && $survey->closes_at > $now,
            409, __('survey_lifecycle.invalid_state'));
    }

    private function deadlineFromDuration(Survey $survey, CarbonInterface $opensAt): CarbonInterface
    {
        if ($survey->duration_value < 1 || ! in_array($survey->duration_unit, ['h', 'd'], true)) {
            throw ValidationException::withMessages(['duration_value' => __('survey_lifecycle.duration_required')]);
        }

        $max = CarbonImmutable::create(9999, 12, 31, 23, 59, 59, $opensAt->getTimezone());
        $maxDuration = $survey->duration_unit === 'd' ? $opensAt->diffInDays($max) : $opensAt->diffInHours($max);
        if ($survey->duration_value > $maxDuration) {
            throw ValidationException::withMessages(['duration_value' => __('survey_lifecycle.duration_too_long')]);
        }

        return $survey->duration_unit === 'd'
            ? $opensAt->addDays($survey->duration_value)
            : $opensAt->addHours($survey->duration_value);
    }

    private function parseDate(?string $value, string $field): CarbonImmutable
    {
        if ($value !== null && $value !== '') {
            try {
                $timezone = config('app.timezone');

                $parsed = CarbonImmutable::parse($value, $timezone)->setTimezone($timezone);
                if ($parsed->year >= 1000 && $parsed->year <= 9999) {
                    return $parsed;
                }
            } catch (InvalidFormatException) {
                // Use the same localized validation error for missing and malformed dates.
            }
        }

        throw ValidationException::withMessages([$field => __('survey_lifecycle.invalid_date')]);
    }
}
