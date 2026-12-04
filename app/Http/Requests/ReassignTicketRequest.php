<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates changing the assigned personnel of a ticket (Section Heads only, enforced by the can:admin
 * route middleware): an active staff member of the handling department who is not the current assignee,
 * and an optional reason of up to 255 characters.
 */
class ReassignTicketRequest extends FormRequest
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
        $ticket = $this->route('ticket');

        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(
                    fn (Builder $query) => $query->where('department_id', $ticket->department)->where('status', true)
                ),
                function (string $attribute, mixed $value, Closure $fail) use ($ticket): void {
                    if ((int) $value === (int) $ticket->assigned_user) {
                        $fail('Already assigned to this person.');
                    }
                },
            ],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.exists' => 'The selected user is not an active member of the department handling this ticket.',
        ];
    }
}
