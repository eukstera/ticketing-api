<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHelpRequestRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\DateCategory;
use App\Models\HelpEvent;
use App\Models\HelpRequest;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketHandler;
use App\Services\HandlerException;
use App\Services\TicketHandlers;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The help requests of the buddy system. The lead of a worked ticket asks for help (one open request at a
 * time); the lead or a Section Head cancels it; any other active staff member of the handling department
 * accepts it (the first one wins) and becomes a buddy; GET /help-requests/open lists what the caller can accept.
 */
class HelpRequestController extends Controller
{
    use ApiResponseTrait;

    public function __construct(private readonly TicketHandlers $handlers) {}

    /**
     * POST /api/tickets/{ticket}/help-requests
     */
    public function store(StoreHelpRequestRequest $request, Ticket $ticket): JsonResponse
    {
        $note = $request->filled('note') ? trim($request->validated('note')) : null;
        $note = $note === '' ? null : $note;

        $result = DB::transaction(function () use ($request, $ticket, $note) {
            $locked = Ticket::query()->whereKey($ticket->id)->with('ticketStatus')->lockForUpdate()->firstOrFail();

            if (! in_array($locked->ticketStatus->label, TicketHandlers::HELPABLE, true)) {
                return ['You can only ask for help on a ticket that is being worked on.', 409];
            }

            if (HelpRequest::query()->where('ticket_id', $locked->id)->where('status', HelpRequest::OPEN)->exists()) {
                return ['A help request is already open.', 409];
            }

            $help = HelpRequest::create(['ticket_id' => $locked->id, 'requested_by' => $request->user()->id, 'note' => $note, 'status' => HelpRequest::OPEN]);

            $this->handlers->event(HelpEvent::REQUESTED, $locked, actor: $request->user(), request: $help, note: $note);

            TicketDateActivity::create([
                'ticket_id' => $locked->id,
                'date_category_id' => DateCategory::where('category', 'Help Requested Date')->value('id'),
                'user_id' => $request->user()->id,
                'remarks' => $note,
                'status' => 1,
            ]);

            return $help;
        });

        if (is_array($result)) {
            return $this->error($result[0], $result[1]);
        }

        return $this->success('Help requested', [
            'result' => ['help_request' => $this->handlers->presentRequest($result), 'ticket' => $this->payload($ticket)],
        ], 201);
    }

    /**
     * DELETE /api/tickets/{ticket}/help-requests/{rid}: the lead or a Section Head calls off an open request.
     */
    public function destroy(Request $request, Ticket $ticket, int $rid): JsonResponse
    {
        if (! $this->handlers->isLead($request->user(), $ticket) && ! Gate::forUser($request->user())->allows('admin')) {
            return $this->error('Only the member who took this ticket or a Section Head can cancel a help request.', 403);
        }

        $cancelled = HelpRequest::query()->where('id', $rid)->where('ticket_id', $ticket->id)->where('status', HelpRequest::OPEN)
            ->update(['status' => HelpRequest::CANCELLED, 'updated_at' => now()]);

        if ($cancelled === 0) {
            return $this->error('Help request not found.', 404);
        }

        return $this->success('Help request cancelled', ['result' => ['ticket' => $this->payload($ticket)]]);
    }

    /**
     * POST /api/help-requests/{rid}/accept
     */
    public function accept(Request $request, int $rid): JsonResponse
    {
        $help = HelpRequest::query()->with('ticket')->find($rid);
        $ticket = $help?->ticket;

        if ($help === null || $ticket === null) {
            return $this->error('Help request not found.', 404);
        }

        $user = $request->user();

        if (! $user->status || (int) $user->department_id !== (int) $ticket->department
            || $this->handlers->isHandler($user, $ticket)) {
            return $this->error('You cannot accept this help request.', 403);
        }

        try {
            DB::transaction(function () use ($help, $user) {
                // The first accept wins: lock the request, then read it again.
                $lockedHelp = HelpRequest::query()->whereKey($help->id)->lockForUpdate()->firstOrFail();
                $locked = Ticket::query()->whereKey($lockedHelp->ticket_id)->with('ticketStatus')->lockForUpdate()->firstOrFail();

                if ($lockedHelp->status === HelpRequest::ACCEPTED) {
                    throw new HandlerException('Someone already accepted this request.');
                }

                if ($lockedHelp->status !== HelpRequest::OPEN || ! in_array($locked->ticketStatus->label, TicketHandlers::HELPABLE, true)) {
                    throw new HandlerException('This help request is no longer open.');
                }

                $this->handlers->addBuddy($locked, $user, TicketHandler::VIA_REQUEST, $user, $lockedHelp);

                $lockedHelp->update(['status' => HelpRequest::ACCEPTED, 'accepted_by' => $user->id, 'accepted_at' => now()]);
            });
        } catch (HandlerException $e) {
            return $this->error($e->getMessage(), $e->status === 422 ? 409 : $e->status);
        }

        return $this->success('You joined the ticket', ['result' => ['ticket' => $this->payload($ticket)]]);
    }

    /**
     * GET /api/help-requests/open: the open requests of the caller's department on tickets that are still
     * being worked on, except those the caller already works.
     */
    public function open(Request $request): JsonResponse
    {
        $user = $request->user();

        $rows = HelpRequest::query()
            ->where('status', HelpRequest::OPEN)
            ->whereHas('ticket', fn ($q) => $q->where('department', $user->department_id)
                ->whereHas('ticketStatus', fn ($s) => $s->whereIn('label', TicketHandlers::HELPABLE))
                ->where(fn ($w) => $w->whereNull('assigned_user')->orWhere('assigned_user', '!=', $user->id))
                ->whereDoesntHave('handlers', fn ($h) => $h->where('user_id', $user->id)))
            ->with(['ticket.priority', 'requester'])
            ->orderBy('id')
            ->get();

        return $this->success('Help requests retrieved', ['result' => ['help_requests' => $rows->map(fn (HelpRequest $help) => [
            'id' => $help->id,
            'ticket_id' => (int) $help->ticket_id,
            'ticket_number' => $help->ticket->ticket_number,
            'note' => $help->note,
            'requested_by' => ['id' => (int) $help->requested_by, 'name' => $this->handlers->name($help->requester)],
            'priority' => $help->ticket->priority?->level,
            'created_at' => $help->created_at?->toIso8601String(),
        ])->values()->all()]]);
    }

    private function payload(Ticket $ticket): TicketDetailResource
    {
        return new TicketDetailResource($ticket->refresh()->load(TicketDetailResource::RELATIONS));
    }
}
