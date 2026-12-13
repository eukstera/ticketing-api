<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicChatRequest;
use App\Http\Requests\SendPublicMessageRequest;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketMessage;
use App\Services\RequesterIdentity;
use App\Services\TicketChat;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * The requester's side of the ticket chat, reached with the ticket number alone (no account, no name check,
 * by the user's decision; the rate limits and the follow-up cooldown are the safeguards). index() lists the conversation and what the requester may do; send() adds a message or a
 * follow-up request. The rules (closed chat, allowed statuses, cooldown) live in TicketChat.
 */
class PublicChatController extends Controller
{
    use ApiResponseTrait;

    public function __construct(private RequesterIdentity $identity, private TicketChat $chat) {}

    /**
     * POST /api/track/messages.
     */
    public function index(PublicChatRequest $request): JsonResponse
    {
        $ticket = $this->identity->findByNumber($request->validated('ticket_number'));

        if ($ticket === null) {
            return $this->error('Ticket not found.', 404);
        }

        $messages = TicketMessage::query()->where('ticket_id', $ticket->id)->orderBy('id')->get();

        return $this->success('Messages retrieved', ['result' => ['messages' => $messages->map(fn (TicketMessage $m) => $this->chat->presentPublic($m))->all()] + $this->state($ticket)]);
    }

    /**
     * POST /api/track/messages/send. 201 with the new message; 409 when the chat is closed, the status does not
     * allow a follow-up, or the follow-up cooldown is running (a plain message is never blocked by it).
     */
    public function send(SendPublicMessageRequest $request): JsonResponse
    {
        $ticket = $this->identity->findByNumber($request->validated('ticket_number'));

        if ($ticket === null) {
            return $this->error('Ticket not found.', 404);
        }

        $label = $ticket->ticketStatus->label;
        $followUp = $request->boolean('follow_up');

        if (! $this->chat->isOpen($label)) {
            return $this->error('This conversation is closed.', 409);
        }

        if ($followUp && ! $this->chat->statusAllowsFollowUp($label)) {
            return $this->error('A follow-up can only be requested on a ticket that is still being worked on.', 409);
        }

        $message = DB::transaction(function () use ($request, $ticket, $followUp) {
            // Lock the ticket so two follow-ups at once cannot both slip past the cooldown.
            Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();

            if ($followUp && $this->chat->cooldownEndsAt($ticket) !== null) {
                return null;
            }

            return TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender' => TicketMessage::REQUESTER,
                'user_id' => null,
                'sender_name' => $this->requesterName($ticket),
                'body' => $request->validated('body') ?? TicketChat::DEFAULT_FOLLOW_UP_BODY,
                'is_follow_up' => $followUp,
            ]);
        });

        if ($message === null) {
            return $this->error('Please wait before asking again.', 409, null, ['result' => $this->state($ticket)]);
        }

        return $this->success('Message sent', ['result' => ['message' => $this->chat->presentPublic($message)] + array_diff_key($this->state($ticket), ['can_message' => 1])], 201);
    }

    /**
     * The name shown on the requester's messages: the requester named on the ticket (as the staff see it in the
     * ticket details), never a name typed into the chat, so the thread reads the same for everyone. "Requester"
     * when the ticket has none.
     */
    private function requesterName(Ticket $ticket): string
    {
        $name = trim((string) TicketDateActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('date_category_id', 1)
            ->orderBy('id')
            ->value('requestor'));

        return mb_substr($name !== '' ? $name : 'Requester', 0, 80);
    }

    /**
     * What the requester may do now.
     *
     * @return array{can_message: bool, can_follow_up: bool, follow_up_available_at: ?string}
     */
    private function state(Ticket $ticket): array
    {
        $label = $ticket->ticketStatus->label;

        return [
            'can_message' => $this->chat->isOpen($label),
            'can_follow_up' => $this->chat->canFollowUp($ticket, $label),
            'follow_up_available_at' => $this->chat->cooldownEndsAt($ticket)?->toIso8601String(),
        ];
    }
}
