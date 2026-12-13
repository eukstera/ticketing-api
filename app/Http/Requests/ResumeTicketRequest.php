<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Authorizes and validates resuming a ticket that is on hold: the assignee or a Section Head, and an
 * optional note of up to 255 characters.
 */
class ResumeTicketRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('resume', $this->route('ticket'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
