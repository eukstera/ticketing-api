<?php

namespace App\Services;

use App\Models\Ticket;

/**
 * The two service measures of a ticket, for the list rows and the detail.
 *
 * TAKE: from the clock start (request, or the latest reopen) to the first Assigned Date entry. The target
 * is config tickets.take_target_working_hours of working time (Mon-Fri, opening hours, see WorkingCalendar);
 * a request outside working hours starts counting at the next opening. Reassigning does not restart it.
 * Blank, Void and False Alarm tickets have no take measure (all fields null).
 *
 * RESOLVE: from the take to the technician's completion. resolve_due_at is the take plus the priority's SLA
 * in working days plus the working days spent on hold; it is also the "due_at" and decides is_overdue
 * (In-progress or Overdue only). Open tickets have no resolve clock. A ticket reopened after a false alarm
 * has its earlier Assigned Date entries cleared, so it counts from the new take. resolve_minutes is the
 * wall-clock time from the take to the latest completion minus the time spent on hold.
 */
class TicketMeasures
{
    private const NO_TAKE = ['Blank', 'Void', 'False Alarm'];

    public function __construct(private WorkingCalendar $calendar) {}

    /**
     * @param  Ticket  $ticket  with dateActivities.dateCategory loaded
     * @return array<string, mixed>
     */
    public function for(Ticket $ticket, string $statusLabel, int $slaDays): array
    {
        $dueAt = $ticket->dueAtWithin($slaDays);

        return $this->take($ticket, $statusLabel) + [
            'resolve_due_at' => $dueAt?->toIso8601String(),
            'due_at' => $dueAt?->toIso8601String(),
            'is_overdue' => Ticket::isPastDue($statusLabel, $dueAt),
            'resolve_minutes' => $this->resolveMinutes($ticket, $statusLabel),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function take(Ticket $ticket, string $statusLabel): array
    {
        $none = [
            'take_due_at' => null,
            'take_target_minutes' => null,
            'take_minutes' => null,
            'take_remaining_minutes' => null,
            'is_take_late' => null,
            'was_take_late' => null,
        ];
        $start = $ticket->clockStartedAt();

        if (in_array($statusLabel, self::NO_TAKE, true) || $start === null) {
            return $none;
        }

        $target = (int) config('tickets.take_target_working_hours') * 60;
        $due = $this->calendar->addWorkingMinutes($start, $target);
        $taken = $ticket->takenAt();

        $fields = ['take_due_at' => $due->toIso8601String(), 'take_target_minutes' => $target] + $none;

        if ($taken !== null) {
            $fields['take_minutes'] = max(0, intdiv($taken->getTimestamp() - $start->getTimestamp(), 60));
            $fields['is_take_late'] = false;
            $fields['was_take_late'] = $this->calendar->workingMinutesBetween($start, $taken) > $target;
        } elseif ($statusLabel === 'Open') {
            $fields['take_remaining_minutes'] = $this->calendar->workingMinutesBetween(now(), $due);
            $fields['is_take_late'] = now()->gt($due);
        } else {
            $fields['is_take_late'] = false;
        }

        return $fields;
    }

    /**
     * Wall-clock minutes from the take to the latest completion, minus the time on hold; null until completed.
     */
    public function resolveMinutes(Ticket $ticket, string $statusLabel): ?int
    {
        if (! in_array($statusLabel, ['Completed', 'Pending Confirmation'], true)) {
            return null;
        }

        $start = $ticket->resolveStartedAt();
        $completed = $ticket->latestActivity('Completed Date')?->created_at;

        if ($start === null || $completed === null) {
            return null;
        }

        $seconds = max(0, $completed->getTimestamp() - $start->getTimestamp());

        foreach ($ticket->holdPeriods() as [$heldAt, $resumedAt]) {
            $from = max($heldAt->getTimestamp(), $start->getTimestamp());
            $to = min(($resumedAt ?? $completed)->getTimestamp(), $completed->getTimestamp());
            $seconds -= max(0, $to - $from);
        }

        return intdiv(max(0, $seconds), 60);
    }
}
