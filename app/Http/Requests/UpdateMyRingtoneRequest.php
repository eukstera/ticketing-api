<?php

namespace App\Http\Requests;

use App\Services\RingtoneResolver;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates PUT /api/me/ringtone. Every field is optional; sending null clears the user's own value
 * so it inherits from the department default or the built-in default.
 */
class UpdateMyRingtoneRequest extends FormRequest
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
        $soundRule = $this->soundRule();

        return [
            'sound' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
            'sound_urgent' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
            'sound_followup' => ['sometimes', 'nullable', 'string', 'max:40', $soundRule],
            'volume' => ['sometimes', 'nullable', 'integer', 'between:0,100'],
            'repeat' => ['sometimes', 'nullable', 'boolean'],
            'enabled' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    private function soundRule(): Closure
    {
        $departmentId = $this->user()?->department_id;

        return function (string $attribute, mixed $value, Closure $fail) use ($departmentId): void {
            if (is_string($value) && ! app(RingtoneResolver::class)->isSelectable($value, $departmentId)) {
                $fail('The selected sound is not available.');
            }
        };
    }
}
