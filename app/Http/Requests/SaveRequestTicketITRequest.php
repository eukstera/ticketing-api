<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBuddyIds;
use App\Models\TypeOfConcern;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the staff "request ticket" form for IT: the same fields as the public form plus the
 * technician it is assigned to and, optionally, up to five helpers (buddy_ids).
 */
class SaveRequestTicketITRequest extends FormRequest
{
    use ValidatesBuddyIds;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The optional requester email is trimmed and lowercased; a blank value becomes null.
     */
    protected function prepareForValidation(): void
    {
        $email = $this->input('requestor_email');

        if (is_string($email)) {
            $email = mb_strtolower(trim($email));
            $this->merge(['requestor_email' => $email === '' ? null : $email]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'service_department' => ['required', 'integer', Rule::exists('departments', 'id')->where('status', true)],
            'area_supervisor' => ['required', 'string'],
            'type_of_concern' => ['required', 'string', Rule::notIn(TypeOfConcern::where('status', false)->pluck('label')->all())],
            'devices' => ['nullable', 'array', 'required_if:type_of_concern,Hardware'],
            'devices.*.type' => ['required', 'string'],
            'devices.*.quantity' => ['required', 'integer', 'min:1'],
            'name_of_area' => ['required', 'string'],
            'remarks' => ['required', 'string'],
            'assigned_user' => ['required', 'integer', Rule::exists('users', 'id')->where('status', true)],
            'priority' => ['required', 'integer', Rule::exists('priority', 'id')->where('status', true)],
            'requestor' => ['required', 'string'],
            'requestor_email' => ['nullable', 'email', 'max:255'],
            ...$this->buddyRules((int) $this->input('service_department')),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->rejectLeadInBuddyIds($v, is_numeric($this->input('assigned_user')) ? (int) $this->input('assigned_user') : null));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->buddyMessages();
    }
}
