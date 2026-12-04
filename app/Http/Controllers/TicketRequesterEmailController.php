<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateRequesterEmailRequest;
use App\Http\Resources\ConfirmationStaffResource;
use App\Models\Ticket;
use App\Services\CompletionConfirmationService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * PATCH /api/tickets/{ticket}/requester-email. Gives a ticket the requester's email (or changes it) so the
 * completion confirmation has somewhere to go, and can send the confirmation link at once when the ticket is
 * already waiting for the requester. Allowed for the people who may resend the confirmation: the handling
 * department's staff and Section Heads (Section Secretaries get 403). A void job order cannot be given an
 * email (409) and a deleted ticket is 404. Every other status is allowed; before completion the address is
 * simply stored and the email goes out when the ticket is completed.
 */
class TicketRequesterEmailController extends Controller
{
    use ApiResponseTrait;

    public function __construct(private CompletionConfirmationService $confirmations) {}

    public function __invoke(UpdateRequesterEmailRequest $request, Ticket $ticket): JsonResponse
    {
        Gate::authorize('resendConfirmation', $ticket);

        if ($ticket->ticketStatus?->label === 'Void') {
            return $this->error('A void job order cannot be given a requester email.', 409);
        }

        [$confirmation, $log, $token] = $this->confirmations->updateRequesterEmail(
            $ticket,
            $request->validated('requester_email'),
            $request->boolean('resend'),
        );

        $this->confirmations->dispatchMail($log, $token);

        $ticket = $ticket->fresh();
        $latest = $ticket->confirmation;

        return $this->success($log !== null ? 'Requester email updated and confirmation sent' : 'Requester email updated', [
            'result' => [
                'requester_email' => $ticket->requester_email,
                'confirmation' => $latest === null ? null : (new ConfirmationStaffResource($latest))->resolve(),
            ],
        ]);
    }
}
