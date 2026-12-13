<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Who may put a ticket on hold or resume it right now (the can_hold and can_resume flags of the ticket
 * list and detail), and the "hold" block they show. Holding needs an In-progress or Overdue ticket, resuming a Pending one; the
 * person is decided by the TicketPolicy (the assignee or a Section Head, never a Section Secretary).
 */
class TicketHold
{
    public const HOLDABLE = ['In-progress', 'Overdue'];

    public function canHold(?User $user, Ticket $ticket, string $statusLabel): bool
    {
        return $user !== null
            && in_array($statusLabel, self::HOLDABLE, true)
            && Gate::forUser($user)->allows('hold', $ticket);
    }

    /**
     * The "hold" block of a Pending ticket, from its latest On Hold Date entry (null when there is none).
     *
     * @return array{reason: string, expected_date: ?string, held_at: ?string, held_by: ?array{id: int, name: string}}|null
     */
    public function block(?TicketDateActivity $activity): ?array
    {
        if ($activity === null) {
            return null;
        }

        $remarks = (string) $activity->remarks;
        $expected = preg_match('/; Expected: (\d{4}-\d{2}-\d{2})$/', $remarks, $match) === 1 ? $match[1] : null;
        $reason = preg_replace('/^Reason: /', '', $expected !== null ? substr($remarks, 0, -strlen("; Expected: {$expected}")) : $remarks);

        return [
            'reason' => $reason,
            'expected_date' => $expected,
            'held_at' => $activity->created_at?->toIso8601String(),
            'held_by' => $activity->user ? ['id' => $activity->user->id, 'name' => trim($activity->user->first_name.' '.$activity->user->last_name)] : null,
        ];
    }

    public function canResume(?User $user, Ticket $ticket, string $statusLabel): bool
    {
        return $user !== null
            && $statusLabel === 'Pending'
            && Gate::forUser($user)->allows('resume', $ticket);
    }
}
