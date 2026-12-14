<?php

namespace App\Http\Requests;

use App\Models\Ticket;
use App\Services\TicketHandlers;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Authorizes and validates a call for help on a ticket: only its lead may ask, with an optional note of up to 255 characters.
 */
class StoreHelpRequestRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var Ticket $ticket */
        $ticket = $this->route('ticket');

        return app(TicketHandlers::class)->isLead($this->user(), $ticket)
            ? Response::allow()
            : Response::deny('Only the member who took this ticket can ask for help.');
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['note' => ['nullable', 'string', 'max:255']];
    }
}
