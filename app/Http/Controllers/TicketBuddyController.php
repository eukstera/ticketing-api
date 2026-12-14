<?php

namespace App\Http\Controllers;

use App\Http\Requests\AddBuddyRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\Ticket;
use App\Models\TicketHandler;
use App\Models\User;
use App\Services\HandlerException;
use App\Services\TicketHandlers;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Adds and removes the buddies of a ticket. A Section Head adds anyone from the handling department (at
 * most tickets.max_buddies); a Section Head or the buddy themself removes a buddy.
 */
class TicketBuddyController extends Controller
{
    use ApiResponseTrait;

    public function __construct(private readonly TicketHandlers $handlers) {}

    /**
     * POST /api/tickets/{ticket}/buddies
     */
    public function store(AddBuddyRequest $request, Ticket $ticket): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $ticket) {
                $locked = Ticket::query()->whereKey($ticket->id)->with('ticketStatus')->lockForUpdate()->firstOrFail();

                if (! in_array($locked->ticketStatus->label, TicketHandlers::HELPABLE, true)) {
                    throw new HandlerException('Helpers can only be added to a ticket that is being worked on.');
                }

                $this->handlers->addBuddy($locked, User::find($request->integer('user_id')), TicketHandler::VIA_ASSIGNED, $request->user());
            });
        } catch (HandlerException $e) {
            return $this->error($e->getMessage(), $e->status, $e->field !== null ? [$e->field => [$e->getMessage()]] : null);
        }

        return $this->success('Helper added', ['result' => ['ticket' => $this->payload($ticket)]], 201);
    }

    /**
     * DELETE /api/tickets/{ticket}/buddies/{user_id}
     */
    public function destroy(Request $request, Ticket $ticket, int $userId): JsonResponse
    {
        $actor = $request->user();

        if ((int) $actor->id !== $userId && ! Gate::forUser($actor)->allows('admin')) {
            return $this->error('Only a Section Head can remove a helper. You can only remove yourself.', 403);
        }

        $removed = DB::transaction(function () use ($ticket, $userId, $actor) {
            Ticket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $buddy = User::find($userId);

            return $buddy !== null && $this->handlers->removeBuddy($ticket, $buddy, $actor);
        });

        if (! $removed) {
            return $this->error('This person is not a helper on this ticket.', 404);
        }

        return $this->success('Helper removed', ['result' => ['ticket' => $this->payload($ticket)]]);
    }

    private function payload(Ticket $ticket): TicketDetailResource
    {
        return new TicketDetailResource($ticket->refresh()->load(TicketDetailResource::RELATIONS));
    }
}
