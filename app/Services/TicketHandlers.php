<?php

namespace App\Services;

use App\Models\DateCategory;
use App\Models\HelpEvent;
use App\Models\HelpRequest;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketHandler;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The buddy system rules: the lead (tickets.assigned_user) and the buddies (ticket_handlers) who work a
 * ticket with the lead's rights. It checks who may join, adds and removes buddies with their timeline
 * entry and alarm event, demotes a replaced lead to a buddy, calls off the open help requests of a ticket
 * that is no longer worked on, and builds the "handlers" and "open_help_request" payload fields. Every
 * writing method expects the caller's transaction and, where it matters, a locked ticket row.
 */
class TicketHandlers
{
    /**
     * The statuses in which a ticket is being worked on: help may be asked for and buddies added.
     *
     * @var list<string>
     */
    public const HELPABLE = ['In-progress', 'Overdue', 'Pending'];

    public function max(): int
    {
        return (int) config('tickets.max_buddies');
    }

    public function isLead(User $user, Ticket $ticket): bool
    {
        return $ticket->assigned_user !== null && (int) $ticket->assigned_user === (int) $user->id;
    }

    /**
     * Whether the user is a buddy of the ticket. The list query preloads this for the signed-in user
     * (is_buddy attribute, buddy_for = that user); a loaded handlers relation is used before asking the database.
     */
    public function isBuddy(User $user, Ticket $ticket): bool
    {
        if ($ticket->getAttribute('buddy_for') !== null && (int) $ticket->getAttribute('buddy_for') === (int) $user->id) {
            return (bool) $ticket->getAttribute('is_buddy');
        }

        if ($ticket->relationLoaded('handlers')) {
            return $ticket->handlers->contains(fn (TicketHandler $handler) => (int) $handler->user_id === (int) $user->id);
        }

        return TicketHandler::query()->where('ticket_id', $ticket->id)->where('user_id', $user->id)->exists();
    }

    /**
     * Whether the user may complete the ticket now: it is being worked on and they are its lead or a buddy.
     */
    public function canComplete(?User $user, Ticket $ticket, string $statusLabel): bool
    {
        return $user !== null
            && in_array($statusLabel, ['In-progress', 'Overdue'], true)
            && Gate::forUser($user)->allows('complete', $ticket);
    }

    /**
     * Whether the user may reply to the requester now: the chat is open and the policy allows it.
     */
    public function canReply(?User $user, Ticket $ticket, string $statusLabel): bool
    {
        return $user !== null
            && app(TicketChat::class)->isOpen($statusLabel)
            && Gate::forUser($user)->allows('replyMessage', $ticket);
    }

    public function isHandler(User $user, Ticket $ticket): bool
    {
        return $this->isLead($user, $ticket) || $this->isBuddy($user, $ticket);
    }

    /**
     * Why the person cannot join the ticket as a buddy, or null when they can. $field is the request field
     * the message belongs to (a 422 error key) or null for a plain 409.
     *
     * @return array{0: string, 1: int, 2: ?string}|null message, status, field
     */
    public function joinProblem(Ticket $ticket, ?User $person, bool $applyCap = true): ?array
    {
        if ($person === null || ! $person->status || (int) $person->department_id !== (int) $ticket->department) {
            return ['The person must be an active staff member of the department handling this ticket.', 422, 'user_id'];
        }

        if ($this->isLead($person, $ticket)) {
            return ['The lead of this ticket cannot also be a helper.', 422, 'user_id'];
        }

        if (TicketHandler::query()->where('ticket_id', $ticket->id)->where('user_id', $person->id)->exists()) {
            return ['This person already helps with this ticket.', 422, 'user_id'];
        }

        if ($applyCap && TicketHandler::query()->where('ticket_id', $ticket->id)->count() >= $this->max()) {
            return ['This ticket already has the maximum of '.$this->max().' helpers.', 409, null];
        }

        return null;
    }

    /**
     * Adds a buddy, with the "Helper Joined Date" timeline entry. A Section Head's addition also rings the
     * person (added_as_helper); an accepted help request tells the lead quietly (help_accepted).
     *
     * @throws HandlerException when the person cannot join
     */
    public function addBuddy(Ticket $ticket, ?User $person, string $via, ?User $by = null, ?HelpRequest $request = null): TicketHandler
    {
        if ($problem = $this->joinProblem($ticket, $person)) {
            throw new HandlerException($problem[0], $problem[1], $problem[2]);
        }

        $handler = TicketHandler::create([
            'ticket_id' => $ticket->id,
            'user_id' => $person->id,
            'added_via' => $via,
            'added_by' => $by?->id,
            'help_request_id' => $request?->id,
        ]);

        TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => $this->categoryId('Helper Joined Date'),
            'user_id' => $person->id,
            'remarks' => $via === TicketHandler::VIA_REQUEST ? 'Joined after a help request' : 'Added by '.$this->name($by),
            'status' => 1,
        ]);

        if ($via === TicketHandler::VIA_REQUEST) {
            $this->event(HelpEvent::ACCEPTED, $ticket, actor: $person, target: $ticket->assigned_user, request: $request);
        } else {
            $this->event(HelpEvent::ADDED, $ticket, actor: $by, target: $person->id);
        }

        return $handler;
    }

    /**
     * Adds the helpers picked when a ticket is created or assigned (the caller validated them first).
     *
     * @param  list<int>  $ids
     */
    public function addInitialBuddies(Ticket $ticket, array $ids, User $by): void
    {
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $this->addBuddy($ticket, User::findOrFail($id), TicketHandler::VIA_ASSIGNED, $by);
        }
    }

    /**
     * Removes a buddy and writes the "Helper Removed Date" entry for the actor. Returns false when the
     * user is not a buddy of the ticket.
     */
    public function removeBuddy(Ticket $ticket, User $buddy, User $actor): bool
    {
        if (TicketHandler::query()->where('ticket_id', $ticket->id)->where('user_id', $buddy->id)->delete() === 0) {
            return false;
        }

        TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => $this->categoryId('Helper Removed Date'),
            'user_id' => $actor->id,
            'remarks' => (int) $actor->id === (int) $buddy->id ? $this->name($buddy).' left' : $this->name($buddy).' was removed by '.$this->name($actor),
            'status' => 1,
        ]);

        return true;
    }

    /**
     * The lead of the ticket changes: the old lead stays as a buddy (the cap does not apply to this) and the
     * new lead stops being a buddy. Run it with the locked ticket, before or after assigned_user changes.
     */
    public function demoteLead(Ticket $ticket, ?int $oldLeadId, int $newLeadId, ?User $by = null): void
    {
        TicketHandler::query()->where('ticket_id', $ticket->id)->where('user_id', $newLeadId)->delete();

        if ($oldLeadId === null || $oldLeadId === $newLeadId) {
            return;
        }

        TicketHandler::query()->firstOrCreate(
            ['ticket_id' => $ticket->id, 'user_id' => $oldLeadId],
            ['added_via' => TicketHandler::VIA_ASSIGNED, 'added_by' => $by?->id],
        );
    }

    /**
     * Calls off every open help request of the ticket (it is done, rejected, reopened or deleted).
     */
    public function cancelOpenRequests(Ticket $ticket): void
    {
        HelpRequest::query()->where('ticket_id', $ticket->id)->where('status', HelpRequest::OPEN)->update(['status' => HelpRequest::CANCELLED, 'updated_at' => now()]);
    }

    /**
     * Writes an event of the help alarm feed.
     */
    public function event(string $type, Ticket $ticket, ?User $actor = null, ?int $target = null, ?HelpRequest $request = null, ?string $note = null): HelpEvent
    {
        return HelpEvent::create([
            'type' => $type,
            'ticket_id' => $ticket->id,
            'help_request_id' => $request?->id,
            'actor_id' => $actor?->id,
            'target_user_id' => $target,
            'department_id' => $ticket->department,
            'note' => $note,
        ]);
    }

    /**
     * The "handlers" payload: the lead first, then the buddies in the order they joined. Empty for an untaken ticket.
     *
     * @return list<array{id: int, name: string, role: string, added_via: string, added_at: ?string}>
     */
    public function present(Ticket $ticket): array
    {
        $ticket->loadMissing(['handlers.user', 'assignedUser', 'dateActivities.dateCategory']);

        if ($ticket->assigned_user === null || $ticket->assignedUser === null) {
            return [];
        }

        $rows = [[
            'id' => (int) $ticket->assignedUser->id,
            'name' => $this->name($ticket->assignedUser),
            'role' => 'lead',
            'added_via' => 'assigned',
            'added_at' => $ticket->takenAt()?->toIso8601String(),
        ]];

        foreach ($ticket->handlers->sortBy('id') as $handler) {
            if ($handler->user === null) {
                continue;
            }

            $rows[] = [
                'id' => (int) $handler->user->id,
                'name' => $this->name($handler->user),
                'role' => 'buddy',
                'added_via' => $handler->added_via,
                'added_at' => $handler->created_at?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /**
     * The open help request of the ticket as the payload shows it, or null.
     *
     * @return array{id: int, note: ?string, requested_by: array{id: int, name: string}, created_at: ?string}|null
     */
    public function presentOpenRequest(Ticket $ticket): ?array
    {
        $ticket->loadMissing('openHelpRequest.requester');

        return $ticket->openHelpRequest ? $this->presentRequest($ticket->openHelpRequest) : null;
    }

    /**
     * @return array{id: int, note: ?string, requested_by: array{id: int, name: string}, created_at: ?string}
     */
    public function presentRequest(HelpRequest $request): array
    {
        $request->loadMissing('requester');

        return [
            'id' => $request->id,
            'note' => $request->note,
            'requested_by' => ['id' => (int) $request->requested_by, 'name' => $this->name($request->requester)],
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    /**
     * Puts the handler fields on a ticket model that is returned as it is (the create and assign responses).
     */
    public function decorate(Ticket $ticket): Ticket
    {
        // Read from a separate copy: loading relations onto the returned model would change its JSON.
        $copy = Ticket::query()->findOrFail($ticket->id);
        $ticket->setAttribute('handlers', $this->present($copy));
        $ticket->setAttribute('open_help_request', $this->presentOpenRequest($copy));

        return $ticket;
    }

    public function name(?User $user): string
    {
        return $user === null ? '' : trim($user->first_name.' '.$user->last_name);
    }

    private function categoryId(string $category): ?int
    {
        return DateCategory::where('category', $category)->value('id');
    }
}
