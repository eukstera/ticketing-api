<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Counts SLA days as working days: Monday to Friday, and the take target in working minutes inside the
 * opening hours (08:00 to 17:00 by default, config tickets.working_day_start and working_day_end). A holiday list can be added
 * later by overriding (or filling in) isHoliday(); nothing else needs to change.
 *
 * A ticket is due at the start of the day that lies N working days after the day
 * its clock started, so it has to be finished before that day begins. A clock
 * that starts on a Saturday or Sunday starts counting from the next working day.
 */
class WorkingCalendar
{
    /**
     * @param  string  $dayStart  opening time of a working day, "HH:MM"
     * @param  string  $dayEnd  closing time of a working day, "HH:MM"
     */
    public function __construct(private string $dayStart = '08:00', private string $dayEnd = '17:00') {}

    public function isWorkingDay(CarbonInterface $day): bool
    {
        return $day->dayOfWeekIso <= 5 && ! $this->isHoliday($day);
    }

    /**
     * Placeholder for a future holiday list.
     */
    protected function isHoliday(CarbonInterface $day): bool
    {
        return false;
    }

    /**
     * The day counting starts on: the clock's own day, or the next working day when it falls on a day off.
     */
    public function countingStartsOn(CarbonInterface $clockStart): Carbon
    {
        $day = Carbon::instance($clockStart)->startOfDay();

        while (! $this->isWorkingDay($day)) {
            $day->addDay();
        }

        return $day;
    }

    /**
     * The first moment inside working hours at or after $moment: the same moment when it falls in an
     * open window, today's opening time when it is early, otherwise the next working day's opening.
     */
    public function nextOpening(CarbonInterface $moment): Carbon
    {
        $moment = Carbon::instance($moment);

        if ($this->isWorkingDay($moment)) {
            if ($moment->lt($this->opening($moment))) {
                return $this->opening($moment);
            }

            if ($moment->lt($this->closing($moment))) {
                return $moment;
            }
        }

        $day = $moment->copy()->startOfDay()->addDay();

        while (! $this->isWorkingDay($day)) {
            $day->addDay();
        }

        return $this->opening($day);
    }

    /**
     * $minutes of working time after $from. A start outside working hours begins at the next opening, so
     * the result is always inside working hours (it can be the closing time itself).
     */
    public function addWorkingMinutes(CarbonInterface $from, int $minutes): Carbon
    {
        $cursor = $this->nextOpening($from);
        $remaining = max($minutes, 0);

        while (true) {
            $left = (int) $cursor->diffInMinutes($this->closing($cursor));

            if ($remaining <= $left) {
                return $cursor->addMinutes($remaining);
            }

            $remaining -= $left;
            $cursor = $this->nextOpening($this->closing($cursor));
        }
    }

    /**
     * The working minutes between two moments, signed: negative when $to is before $from.
     */
    public function workingMinutesBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        if ($to->lt($from)) {
            return -$this->workingMinutesBetween($to, $from);
        }

        $total = 0;
        $day = Carbon::instance($from)->startOfDay();
        $last = Carbon::instance($to)->startOfDay();

        while ($day->lte($last)) {
            if ($this->isWorkingDay($day)) {
                $open = $this->opening($day)->max($from);
                $close = $this->closing($day)->min($to);

                if ($close->gt($open)) {
                    $total += (int) $open->diffInMinutes($close);
                }
            }

            $day->addDay();
        }

        return $total;
    }

    private function opening(CarbonInterface $day): Carbon
    {
        return Carbon::instance($day)->setTimeFromTimeString($this->dayStart)->setSecond(0)->setMicrosecond(0);
    }

    private function closing(CarbonInterface $day): Carbon
    {
        return Carbon::instance($day)->setTimeFromTimeString($this->dayEnd)->setSecond(0)->setMicrosecond(0);
    }

    /**
     * The moment a ticket whose clock started at $clockStart is due, for an SLA of $workingDays.
     */
    public function dueAt(CarbonInterface $clockStart, int $workingDays): Carbon
    {
        $day = $this->countingStartsOn($clockStart);
        $remaining = max($workingDays, 0);

        while ($remaining > 0) {
            $day->addDay();

            if ($this->isWorkingDay($day)) {
                $remaining--;
            }
        }

        return $day;
    }
}
