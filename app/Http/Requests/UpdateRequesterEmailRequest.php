<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates giving a ticket its requester email (or changing it): a required email of up to 255
 * characters, trimmed and lowercased, and an optional resend flag that defaults to false. Who may do
 * it is decided in the controller by the "resendConfirmation" ticket ability.
 */
class UpdateRequesterEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('requester_email');

        if (is_string($email)) {
            $this->merge(['requester_email' => mb_strtolower(trim($email))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'requester_email' => ['required', 'string', 'email', 'max:255'],
            'resend' => ['sometimes', 'boolean'],
        ];
    }
}
