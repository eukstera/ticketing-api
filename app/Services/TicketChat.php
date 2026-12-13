<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The rules of the requester chat. The chat is open until the ticket is Completed (and never opens for
 * Void, Blank or False Alarm). A follow-up ("please follow up") may be asked while the ticket is being
 * worked on, at most once per cooldown while the earlier one is unanswered. Staff names are shown to the
 * requester as "First (ICTS)", or "First (Department)" outside the IT department.
 */
class TicketChat
{
    public const CLOSED_STATUSES = ['Completed', 'Void', 'Blank', 'False Alarm'];

    public const FOLLOW_UP_STATUSES = ['Open', 'In-progress', 'Overdue', 'Pending'];

    public const DEFAULT_FOLLOW_UP_BODY = 'I would like a follow-up on this ticket.';

    private const IT_DEPARTMENT_ID = 1;

    public function isOpen(string $statusLabel): bool
    {
        return ! in_array($statusLabel, self::CLOSED_STATUSES, true);
    }

    public function statusAllowsFollowUp(string $statusLabel): bool
    {
        return in_array($statusLabel, self::FOLLOW_UP_STATUSES, true);
    }

    /**
     * When the follow-up cooldown ends, only while an unanswered follow-up younger than the cooldown exists.
     */
    public function cooldownEndsAt(Ticket $ticket): ?Carbon
    {
        $latest = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('is_follow_up', true)
            ->whereNull('answered_at')
            ->orderByDesc('id')
            ->first();

        $ends = $latest?->created_at?->copy()->addMinutes((int) config('tickets.follow_up_cooldown_minutes'));

        return $ends !== null && $ends->gt(now()) ? $ends : null;
    }

    public function canFollowUp(Ticket $ticket, string $statusLabel): bool
    {
        return $this->isOpen($statusLabel) && $this->statusAllowsFollowUp($statusLabel) && $this->cooldownEndsAt($ticket) === null;
    }

    /**
     * How a staff member is named to the requester.
     */
    public function staffName(User $user): string
    {
        $user->loadMissing('department');
        $department = (int) $user->department_id === self::IT_DEPARTMENT_ID ? 'ICTS' : $user->department?->department;

        return mb_substr(trim($user->first_name.($department !== null && $department !== '' ? " ({$department})" : '')), 0, 80);
    }

    /**
     * Every unanswered follow-up of the ticket is answered by this staff member.
     */
    public function answerFollowUps(Ticket $ticket, User $by): void
    {
        TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('is_follow_up', true)
            ->whereNull('answered_at')
            ->update(['answered_at' => now(), 'answered_by' => $by->id]);
    }

    /**
     * Whether an unanswered follow-up waits on a ticket whose chat is still open. Stored follow-ups of a
     * closed chat are kept but no longer count.
     */
    public function followUpPending(Ticket $ticket): bool
    {
        return $this->isOpen((string) $ticket->statusLabel()) && TicketMessage::query()->where('ticket_id', $ticket->id)->where('is_follow_up', true)->whereNull('answered_at')->exists();
    }

    /**
     * One message as the requester sees it.
     *
     * @return array<string, mixed>
     */
    public function presentPublic(TicketMessage $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->sender,
            'name' => $message->sender_name,
            'body' => $message->body,
            'is_follow_up' => $message->is_follow_up,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * One message as staff see it (adds when a follow-up was answered).
     *
     * @return array<string, mixed>
     */
    public function presentStaff(TicketMessage $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->sender,
            'name' => $message->sender_name,
            'body' => $message->body,
            'is_follow_up' => $message->is_follow_up,
            'answered_at' => $message->answered_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }
}
