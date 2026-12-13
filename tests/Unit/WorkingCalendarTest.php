<?php

namespace Tests\Unit;

use App\Services\WorkingCalendar;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class WorkingCalendarTest extends TestCase
{
    private function due(string $start, int $days, ?WorkingCalendar $calendar = null): string
    {
        return ($calendar ?? new WorkingCalendar)->dueAt(Carbon::parse($start), $days)->format('Y-m-d H:i');
    }

    public function test_a_weekday_request_is_due_at_the_start_of_the_day_n_working_days_later(): void
    {
        // Monday 18 May 2026
        $this->assertSame('2026-05-19 00:00', $this->due('2026-05-18 15:30', 1));
        $this->assertSame('2026-05-21 00:00', $this->due('2026-05-18 09:00', 3));
        $this->assertSame('2026-05-25 00:00', $this->due('2026-05-18 09:00', 5));
    }

    public function test_weekends_are_skipped(): void
    {
        // Friday 15 May + 1 working day is Monday 18 May
        $this->assertSame('2026-05-18 00:00', $this->due('2026-05-15 16:00', 1));
        $this->assertSame('2026-05-19 00:00', $this->due('2026-05-15 16:00', 2));
        $this->assertSame('2026-06-05 00:00', $this->due('2026-05-15 16:00', 15));
    }

    public function test_a_weekend_request_starts_counting_from_the_next_monday(): void
    {
        // Saturday 16 and Sunday 17 May both count from Monday 18 May
        $this->assertSame('2026-05-19 00:00', $this->due('2026-05-16 10:00', 1));
        $this->assertSame('2026-05-19 00:00', $this->due('2026-05-17 23:59', 1));
        $this->assertSame('2026-05-21 00:00', $this->due('2026-05-16 10:00', 3));
    }

    public function test_zero_or_negative_days_leave_the_start_day(): void
    {
        $this->assertSame('2026-05-18 00:00', $this->due('2026-05-18 15:30', 0));
        $this->assertSame('2026-05-18 00:00', $this->due('2026-05-16 15:30', -2));
    }

    public function test_a_holiday_list_can_be_added_by_overriding_one_method(): void
    {
        $calendar = new class extends WorkingCalendar
        {
            protected function isHoliday(CarbonInterface $day): bool
            {
                return $day->toDateString() === '2026-05-19';
            }
        };

        // Tuesday 19 May is a holiday: Monday + 1 working day is Wednesday
        $this->assertSame('2026-05-20 00:00', $this->due('2026-05-18 09:00', 1, $calendar));
        $this->assertSame('2026-05-19 00:00', $this->due('2026-05-18 09:00', 1));
    }

    private function at(string $moment, int $minutes, ?WorkingCalendar $calendar = null): string
    {
        return ($calendar ?? new WorkingCalendar)->addWorkingMinutes(Carbon::parse($moment), $minutes)->format('Y-m-d H:i');
    }

    private function between(string $from, string $to, ?WorkingCalendar $calendar = null): int
    {
        return ($calendar ?? new WorkingCalendar)->workingMinutesBetween(Carbon::parse($from), Carbon::parse($to));
    }

    public function test_the_next_opening_is_the_moment_itself_inside_working_hours_and_the_next_opening_otherwise(): void
    {
        $calendar = new WorkingCalendar;

        // Monday 18 May 2026, 08:00 to 17:00
        $this->assertSame('2026-05-18 08:00', $calendar->nextOpening(Carbon::parse('2026-05-18 07:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-05-18 12:30', $calendar->nextOpening(Carbon::parse('2026-05-18 12:30'))->format('Y-m-d H:i'));
        $this->assertSame('2026-05-19 08:00', $calendar->nextOpening(Carbon::parse('2026-05-18 17:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-05-18 08:00', $calendar->nextOpening(Carbon::parse('2026-05-15 18:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-05-18 08:00', $calendar->nextOpening(Carbon::parse('2026-05-16 10:00'))->format('Y-m-d H:i'));
    }

    public function test_working_minutes_are_added_inside_working_hours(): void
    {
        $this->assertSame('2026-05-18 13:00', $this->at('2026-05-18 09:00', 240));
        $this->assertSame('2026-05-18 17:00', $this->at('2026-05-18 13:00', 240));
        // 3 hours are left on Monday afternoon, the last hour is Tuesday morning.
        $this->assertSame('2026-05-19 09:00', $this->at('2026-05-18 14:00', 240));
        // Friday 15 May 15:00: 2 hours on Friday, 2 hours on Monday.
        $this->assertSame('2026-05-18 10:00', $this->at('2026-05-15 15:00', 240));
        $this->assertSame('2026-05-18 12:00', $this->at('2026-05-16 10:00', 240));
        $this->assertSame('2026-05-18 12:00', $this->at('2026-05-18 06:00', 240));
        $this->assertSame('2026-05-19 08:00', $this->at('2026-05-18 18:00', 0));
        $this->assertSame('2026-05-22 17:00', $this->at('2026-05-18 08:00', 5 * 9 * 60));
    }

    public function test_working_minutes_between_two_moments_skip_nights_and_weekends(): void
    {
        $this->assertSame(240, $this->between('2026-05-18 09:00', '2026-05-18 13:00'));
        $this->assertSame(540, $this->between('2026-05-18 07:00', '2026-05-18 18:00'));
        $this->assertSame(120, $this->between('2026-05-18 16:00', '2026-05-19 09:00'));
        $this->assertSame(120, $this->between('2026-05-15 16:00', '2026-05-18 09:00'));
        $this->assertSame(0, $this->between('2026-05-16 09:00', '2026-05-17 20:00'));
        $this->assertSame(0, $this->between('2026-05-18 12:00', '2026-05-18 12:00'));
    }

    public function test_working_minutes_between_are_negative_when_the_end_comes_first(): void
    {
        $this->assertSame(-120, $this->between('2026-05-18 15:00', '2026-05-18 13:00'));
        $this->assertSame(-120, $this->between('2026-05-19 09:00', '2026-05-18 16:00'));
    }

    public function test_the_opening_hours_can_be_changed(): void
    {
        $calendar = new WorkingCalendar('09:00', '12:00');

        $this->assertSame('2026-05-19 10:00', $this->at('2026-05-18 11:00', 120, $calendar));
        $this->assertSame(180, $this->between('2026-05-18 06:00', '2026-05-18 23:00', $calendar));
    }
}
