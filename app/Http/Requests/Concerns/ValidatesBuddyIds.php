<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The optional "buddy_ids" field of the requests that create or assign a ticket: up to tickets.max_buddies
 * distinct active staff of the handling department, none of them the lead. Only a Section Head may send it.
 */
trait ValidatesBuddyIds
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function buddyRules(int $department): array
    {
        return [
            'buddy_ids' => ['nullable', 'array', 'max:'.(int) config('tickets.max_buddies')],
            'buddy_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where('status', true)->where('department_id', $department)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function buddyMessages(): array
    {
        return [
            'buddy_ids.max' => 'A ticket can have at most '.(int) config('tickets.max_buddies').' helpers.',
            'buddy_ids.*.distinct' => 'This person is listed more than once.',
            'buddy_ids.*.exists' => 'Each helper must be an active staff member of the department handling this ticket.',
        ];
    }

    protected function sendsBuddyIds(): bool
    {
        return is_array($this->input('buddy_ids')) && $this->input('buddy_ids') !== [];
    }

    /**
     * The 403 for anyone but a Section Head who sends buddy_ids, or null when it is allowed.
     */
    protected function buddyDenial(): ?Response
    {
        return $this->sendsBuddyIds() && ! Gate::forUser($this->user())->allows('admin')
            ? Response::deny('Only a Section Head can add helpers when assigning.')
            : null;
    }

    /**
     * Rejects a list that names the lead.
     */
    protected function rejectLeadInBuddyIds(Validator $validator, ?int $leadId): void
    {
        if ($leadId === null || ! is_array($this->input('buddy_ids'))) {
            return;
        }

        foreach ($this->input('buddy_ids') as $index => $id) {
            if (is_numeric($id) && (int) $id === $leadId) {
                $validator->errors()->add("buddy_ids.{$index}", 'The lead of the ticket cannot also be a helper.');
            }
        }
    }
}
