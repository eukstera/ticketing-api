<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a requester's chat message: the ticket number (the optional requestor name is only used as the display name), a plain-text body of 1 to 1000 characters
 * (optional when it is a follow-up request, which then gets a default text) and the follow_up flag.
 */
class SendPublicMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'ticket_number' => ['required', 'string', 'max:50'],
            'requestor' => ['nullable', 'string', 'max:150'],
            'body' => [Rule::requiredIf(fn () => ! $this->boolean('follow_up')), 'nullable', 'string', 'min:1', 'max:1000'],
            'follow_up' => ['nullable', 'boolean'],
        ];
    }
}
