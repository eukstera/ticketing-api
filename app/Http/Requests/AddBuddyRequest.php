<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Authorizes and validates adding a buddy to a ticket: Section Heads only. Whether the person may join
 * (department, active, not the lead, not already a buddy) is checked by TicketHandlers under the ticket lock.
 */
class AddBuddyRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::allows('admin') ? Response::allow() : Response::deny('Only a Section Head can add helpers to a ticket.');
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['user_id' => ['required', 'integer']];
    }
}
