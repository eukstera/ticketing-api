<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewTicketsRequest;
use App\Http\Requests\SendStaffMessageRequest;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\TicketChat;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The staff side of the ticket chat. index() lists the messages to whoever may view the ticket's comments
 * (Section Secretaries read only); store() is a reply by handling-department staff or a Section Head, which
 * answers every unanswered follow-up of the ticket.
 */
class TicketMessageController extends Controller
{
    use ApiResponseTrait;

    public function __construct(private TicketChat $chat) {}

    /**
     * GET /api/tickets/{ticket}/messages?after_id=
     */
    public function index(NewTicketsRequest $request, Ticket $ticket): JsonResponse
    {
        Gate::authorize('viewComments', $ticket);

        $messages = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->when($request->filled('after_id'), fn ($q) => $q->where('id', '>', $request->integer('after_id')))
            ->orderBy('id')
            ->get();

        $open = $this->chat->isOpen($ticket->ticketStatus->label);

        return $this->success('Messages retrieved', ['result' => [
            'messages' => $messages->map(fn (TicketMessage $m) => $this->chat->presentStaff($m))->all(),
            'chat_open' => $open,
            'can_reply' => $open && Gate::forUser($request->user())->allows('replyMessage', $ticket),
        ]]);
    }

    /**
     * POST /api/tickets/{ticket}/messages. 409 when the conversation is closed.
     */
    public function store(SendStaffMessageRequest $request, Ticket $ticket): JsonResponse
    {
        if (! $this->chat->isOpen($ticket->ticketStatus->label)) {
            return $this->error('This conversation is closed.', 409);
        }

        $user = $request->user();

        $message = DB::transaction(function () use ($request, $ticket, $user) {
            $message = TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender' => TicketMessage::STAFF,
                'user_id' => $user->id,
                'sender_name' => $this->chat->staffName($user),
                'body' => $request->validated('body'),
                'is_follow_up' => false,
            ]);

            $this->chat->answerFollowUps($ticket, $user);

            return $message;
        });

        return $this->success('Message sent', ['result' => [
            'message' => $this->chat->presentStaff($message->fresh()),
            'follow_up_pending' => $this->chat->followUpPending($ticket),
        ]], 201);
    }
}
