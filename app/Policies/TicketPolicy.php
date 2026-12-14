<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\User;
use App\Services\TicketHandlers;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Who may do what to a ticket. before() lets admins (Section Heads) through, except for complete, and
 * blocks the read-only Section Secretary from every ability in ENCODER_BLOCKED. Blank job orders
 * belong to the member who printed them.
 */
class TicketPolicy
{
    public const ENCODER_MESSAGE = 'Section Secretaries have read-only access.';

    /**
     * Every action that changes a ticket; Section Secretaries may only view and export.
     *
     * @var list<string>
     */
    private const ENCODER_BLOCKED = ['assign', 'take', 'markFalseAlarm', 'complete', 'reopen', 'closeOnBehalf', 'resendConfirmation', 'comment', 'fillBlank', 'voidBlank', 'hold', 'resume', 'replyMessage'];

    /**
     * The abilities a buddy has on a ticket even when they are a read-only Section Secretary: working the
     * ticket with the lead (hold, resume, complete) and talking about it (comment, reply to the requester).
     *
     * @var list<string>
     */
    private const BUDDY_ABILITIES = ['complete', 'hold', 'resume', 'comment', 'replyMessage'];

    /**
     * Administrators pass every ticket ability except completing: only the lead or a buddy of a ticket
     * completes it.
     */
    public function before(User $user, string $ability, mixed $ticket = null): Response|bool|null
    {
        $buddyOfThis = $ticket instanceof Ticket && in_array($ability, self::BUDDY_ABILITIES, true) && app(TicketHandlers::class)->isBuddy($user, $ticket);

        if ($user->isEncoder() && in_array($ability, self::ENCODER_BLOCKED, true) && ! $buddyOfThis) {
            return Response::deny(self::ENCODER_MESSAGE);
        }

        if ($ability === 'complete') {
            return null;
        }

        return Gate::forUser($user)->allows('admin') ? true : null;
    }

    public function view(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket) || $this->isRequester($user, $ticket),
            'You can only view tickets from your department or tickets you requested.'
        );
    }

    /**
     * Section Heads pass in before(); everyone else may only take (see take()).
     */
    public function assign(User $user, Ticket $ticket): Response
    {
        return Response::deny('Only Section Heads can assign tickets. You can only take an untaken ticket yourself.');
    }

    /**
     * A staff member taking an untaken ticket for themselves.
     */
    public function take(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket),
            'You can only take tickets from your own department.'
        );
    }

    public function markFalseAlarm(User $user, Ticket $ticket): Response
    {
        if ($ticket->ticketStatus?->label === 'Blank') {
            return $this->allowIf($this->isAssignee($user, $ticket), 'Only the member who printed this blank job order can mark it as a false alarm.');
        }

        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket) || $this->isAssignee($user, $ticket),
            'Only the assignee or members of the handling department can mark a ticket as a false alarm.'
        );
    }

    public function fillBlank(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isAssignee($user, $ticket),
            'Only the member who printed this blank job order can fill it in.'
        );
    }

    public function voidBlank(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isAssignee($user, $ticket),
            'Only the member who printed this blank job order can void it.'
        );
    }

    public function downloadJobOrder(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket),
            'Only members of the handling department can download a job order.'
        );
    }

    /**
     * Section Heads pass in before(); nobody else may close for the requester.
     */
    public function closeOnBehalf(User $user, Ticket $ticket): Response
    {
        return Response::deny("Only Section Heads can close a ticket on the requester's behalf.");
    }

    public function resendConfirmation(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket),
            'Only members of the handling department can resend the confirmation email.'
        );
    }

    /**
     * Section Heads pass in before(); nobody else may reopen.
     */
    public function reopen(User $user, Ticket $ticket): Response
    {
        return Response::deny('Only Section Heads can reopen a ticket.');
    }

    public function complete(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isHandler($user, $ticket),
            'Only the member who took this ticket can complete it.'
        );
    }

    /**
     * Section Heads pass in before(); otherwise the member who took the ticket or a buddy puts it on hold.
     */
    public function hold(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isHandler($user, $ticket),
            'Only the member who took this ticket or a Section Head can put it on hold.'
        );
    }

    /**
     * Section Heads pass in before(); otherwise the member who took the ticket or a buddy resumes it.
     */
    public function resume(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isHandler($user, $ticket),
            'Only the member who took this ticket or a Section Head can resume it.'
        );
    }

    /**
     * Section Heads pass in before(); otherwise handling-department staff reply in the requester chat.
     */
    public function replyMessage(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket),
            'Only members of the handling department can reply to the requester.'
        );
    }

    public function viewComments(User $user, Ticket $ticket): Response
    {
        return $this->allowIf(
            $this->isInHandlingDepartment($user, $ticket) || $this->isRequester($user, $ticket),
            'You can only view or comment on tickets from your department or tickets you requested.'
        );
    }

    public function comment(User $user, Ticket $ticket): Response
    {
        return $this->viewComments($user, $ticket);
    }

    private function allowIf(bool $allowed, string $message): Response
    {
        return $allowed ? Response::allow() : Response::deny($message);
    }

    private function isInHandlingDepartment(User $user, Ticket $ticket): bool
    {
        return $ticket->department !== null
            && (int) $ticket->department === (int) $user->department_id;
    }

    private function isAssignee(User $user, Ticket $ticket): bool
    {
        return $ticket->assigned_user !== null && (int) $ticket->assigned_user === (int) $user->id;
    }

    /**
     * The lead or a buddy: whoever works the ticket.
     */
    private function isHandler(User $user, Ticket $ticket): bool
    {
        return app(TicketHandlers::class)->isHandler($user, $ticket);
    }

    private function isRequester(User $user, Ticket $ticket): bool
    {
        return TicketDateActivity::where('ticket_id', $ticket->id)
            ->where('date_category_id', 1)
            ->where('user_id', $user->id)
            ->exists();
    }
}
