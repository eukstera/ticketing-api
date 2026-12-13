<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates reading the chat of a ticket without an account: the ticket number identifies the ticket. The
 * requester name is optional and ignored for identification.
 */
class PublicChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'ticket_number' => ['required', 'string', 'max:50'],
            'requestor' => ['nullable', 'string', 'max:150'],
        ];
    }
}
