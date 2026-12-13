<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Authorizes and validates a staff reply in the requester chat: handling-department staff and Section
 * Heads (never a Section Secretary), a plain-text body of 1 to 1000 characters.
 */
class SendStaffMessageRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('replyMessage', $this->route('ticket'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:1000'],
        ];
    }
}
