<?php

namespace App\Http\Requests\Admin;

use App\Services\RingtoneResolver;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the department ringtone default: the department (the caller's own when omitted) and the
 * two sounds. Sending null for a sound clears it, so that department falls back to the built-in default.
 */
class RingtoneDefaultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The department being read or changed: the given one, else the caller's own.
     */
    public function departmentId(): ?int
    {
        return $this->filled('department_id') ? $this->integer('department_id') : $this->user()?->department_id;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $soundRule = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! app(RingtoneResolver::class)->isSelectable($value, $this->departmentId())) {
                $fail('The selected sound is not available.');
            }
        };

        return [
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'sound' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
            'sound_urgent' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
            'sound_followup' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
        ];
    }

    /**
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                if ($this->departmentId() === null) {
                    $validator->errors()->add('department_id', 'Choose a department.');
                }
            },
        ];
    }
}
