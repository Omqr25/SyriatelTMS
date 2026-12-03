<?php

namespace App\Services\Training;

use App\Enums\ApplicationStatus;
use App\Models\Interview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class InterviewSchedule
{
    public const DURATIONS = [15, 30, 45, 60];

    public const DEFAULT_DURATION = 30;

    private const SLOT_MINUTES = 15;

    private const MAX_DURATION = 60;

    private const SUGGESTION_DAYS = 14;

    private const TIMEZONE = 'Asia/Damascus';

    public static function localTime(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, self::TIMEZONE)->setTimezone(self::TIMEZONE);
    }

    public static function today(): string
    {
        return CarbonImmutable::today(self::TIMEZONE)->toDateString();
    }

    public function validationError(CarbonImmutable $start, int $duration): ?string
    {
        if ($start->isFriday() || $start->isSaturday()) {
            return 'interview.non_working_day';
        }
        if ($start->minute % self::SLOT_MINUTES !== 0 || $start->second !== 0 || $start->microsecond !== 0) {
            return 'interview.scheduling_interval';
        }
        if ($start->lt($this->opens($start)) || $start->addMinutes($duration)->gt($this->closes($start))) {
            return 'interview.scheduling_hours';
        }

        return null;
    }

    public function hasConflict(int $trainerId, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $this->appointments($trainerId, $start, $end)->lockForUpdate()->get()
            ->contains(fn (Interview $interview) => $interview->scheduledEnd()->gt($start));
    }

    public function availability(int $trainerId, CarbonImmutable $day, int $duration): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $lastDay = $day->addDays(self::SUGGESTION_DAYS);
        $busy = $this->appointments($trainerId, $this->opens($day), $this->closes($lastDay))->get()
            ->groupBy(fn (Interview $interview) => $interview->time->toDateString());
        $daySlots = $this->slots($day, $duration, $now, $busy);
        $alternatives = [];

        if (! collect($daySlots)->contains('available', true)) {
            for ($next = $day->addDay(); $next->lte($lastDay) && ! $alternatives; $next = $next->addDay()) {
                $available = array_filter($this->slots($next, $duration, $now, $busy), fn (array $slot) => $slot['available']);
                $alternatives = array_slice(array_values($available), 0, 3);
            }
        }

        return ['slots' => $daySlots, 'alternatives' => $alternatives];
    }

    private function appointments(int $trainerId, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Interview::query()->where('trainer_id', $trainerId)->whereNull('evaluation')
            ->where('time', '>', $start->subMinutes(self::MAX_DURATION))
            ->where('time', '<', $end)
            ->whereRelation('application', 'status', '!=', ApplicationStatus::REJECTED);
    }

    private function slots(CarbonImmutable $date, int $duration, CarbonImmutable $now, Collection $busy): array
    {
        if ($date->isFriday() || $date->isSaturday()) {
            return [];
        }

        $appointments = $busy->get($date->toDateString(), collect());
        $slots = [];
        $lastStart = $this->closes($date)->subMinutes($duration);
        for ($start = $this->opens($date); $start->lte($lastStart); $start = $start->addMinutes(self::SLOT_MINUTES)) {
            if ($start->lte($now)) {
                continue;
            }

            $end = $start->addMinutes($duration);
            $slots[] = [
                'date' => $date->toDateString(),
                'time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'),
                'available' => ! $appointments->contains(fn (Interview $interview) => $interview->time->lt($end)
                    && $interview->scheduledEnd()->gt($start)),
            ];
        }

        return $slots;
    }

    private function opens(CarbonImmutable $date): CarbonImmutable
    {
        return $date->setTime(8, 30);
    }

    private function closes(CarbonImmutable $date): CarbonImmutable
    {
        return $date->setTime(15, 0);
    }
}
