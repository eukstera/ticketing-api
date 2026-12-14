<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBuddyIds;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Authorizes and validates assigning a ticket. Section Heads assign anyone; other staff may only take
 * an untaken ticket for themselves; only a Section Head may send buddy_ids. The check lives here, so the controller does not repeat it.
 */
class AssignTicketRequest extends FormRequest
{
    use ValidatesBuddyIds;

    /**
     * Section Heads assign anyone; other staff may only take an untaken ticket for themselves.
     */
    public function authorize(): Response
    {
        $ticket = $this->route('ticket');
        if ($denial = $this->buddyDenial()) {
            return $denial;
        }

        $isSelfTake = $ticket->assigned_user === null && (int) $this->input('user_id') === (int) $this->user()->id;

        return Gate::inspect($isSelfTake ? 'take' : 'assign', $ticket);
    }

    /**
     * The assignee must belong to the handling department of the ticket.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(
                    fn (Builder $query) => $query->where('department_id', $this->route('ticket')->department)
                ),
            ],
            ...$this->buddyRules((int) $this->route('ticket')->department),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->rejectLeadInBuddyIds($v, is_numeric($this->input('user_id')) ? (int) $this->input('user_id') : null));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.exists' => 'The selected user does not belong to the department handling this ticket.',
            ...$this->buddyMessages(),
        ];
    }
}
