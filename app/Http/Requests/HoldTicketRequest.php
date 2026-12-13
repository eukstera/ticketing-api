<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Authorizes and validates putting a ticket on hold: the assignee or a Section Head (never a Section
 * Secretary), a reason of 5 to 255 characters and an optional expected date that is not in the past.
 */
class HoldTicketRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('hold', $this->route('ticket'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }
}
