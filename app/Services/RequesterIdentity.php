<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketDateActivity;

/**
 * Identifies a requester who is not signed in: the ticket number plus the name given on the request must
 * match. Names are compared trimmed, single-spaced and lowercased. Deleted tickets never match.
 */
class RequesterIdentity
{
    /**
     * "  juan   DELA cruz " becomes "juan dela cruz".
     */
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    public function matches(?string $requestedBy, string $given): bool
    {
        return self::normalize((string) $requestedBy) === self::normalize($given);
    }

    /**
     * The ticket a number identifies, or null (deleted tickets never match). The requester chat uses this alone,
     * by the user's decision: no name is needed, so it relies on the rate limits and the follow-up cooldown.
     */
    public function findByNumber(string $ticketNumber): ?Ticket
    {
        return Ticket::query()->with('ticketStatus')->where('ticket_number', trim($ticketNumber))->first();
    }

    /**
     * The ticket the number and name identify, or null.
     */
    public function find(string $ticketNumber, string $requestor): ?Ticket
    {
        $ticket = Ticket::query()->with('ticketStatus')->where('ticket_number', trim($ticketNumber))->first();

        if ($ticket === null || self::normalize($requestor) === '') {
            return null;
        }

        $requested = TicketDateActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('date_category_id', 1)
            ->orderBy('id')
            ->first();

        return $this->matches($requested?->requestor, $requestor) ? $ticket : null;
    }
}
