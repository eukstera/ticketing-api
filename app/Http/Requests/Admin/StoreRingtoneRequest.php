<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a ringtone upload: a name, an audio file (mp3, ogg or wav, 500 KB at most, judged by its
 * real content and not only its extension) and an optional department. department_id "all" or an
 * explicit null means every department; leaving it out means the uploader's own department.
 */
class StoreRingtoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('department_id')) && strtolower(trim($this->input('department_id'))) === 'all') {
            $this->merge(['department_id' => null]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'file' => [
                'required',
                'file',
                'max:'.config('ringtones.upload.max_kilobytes'),
                'extensions:mp3,ogg,wav',
                'mimetypes:'.implode(',', array_keys(config('ringtones.upload.types'))),
            ],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.max' => 'The sound file may not be larger than '.config('ringtones.upload.max_kilobytes').' KB.',
            'file.extensions' => 'The sound file must be an mp3, ogg or wav file.',
            'file.mimetypes' => 'The sound file must be a real mp3, ogg or wav audio file.',
        ];
    }
}
