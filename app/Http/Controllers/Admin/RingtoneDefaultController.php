<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RingtoneDefaultRequest;
use App\Models\RingtoneSetting;
use App\Services\RingtoneResolver;
use App\Traits\ApiResponseTrait;

/**
 * Section Heads read and set a department's default alarm sounds (the department of the caller unless
 * department_id is given). A null sound means the built-in default. The admin gate is enforced by the
 * can:admin route middleware.
 */
class RingtoneDefaultController extends Controller
{
    use ApiResponseTrait;

    public function show(RingtoneDefaultRequest $request, RingtoneResolver $resolver)
    {
        return $this->respond($request->departmentId(), $resolver, 'Ringtone default retrieved');
    }

    public function update(RingtoneDefaultRequest $request, RingtoneResolver $resolver)
    {
        $departmentId = $request->departmentId();

        $values = array_intersect_key($request->validated(), array_flip(RingtoneResolver::SOUND_FIELDS));

        if ($values !== []) {
            RingtoneSetting::query()->updateOrCreate(['department_id' => $departmentId, 'user_id' => null], $values);
        }

        return $this->respond($departmentId, $resolver, 'Ringtone default updated');
    }

    /**
     * A stored sound that was deactivated since is reported as null, because that is what the
     * department really gets.
     */
    private function respond(int $departmentId, RingtoneResolver $resolver, string $message)
    {
        $setting = $resolver->departmentSetting($departmentId);
        $usable = $setting === null ? [] : $resolver->usableUploadKeys([$setting], $departmentId);

        $present = fn (?string $key): ?string => $key !== null && (array_key_exists($key, $resolver->builtinSounds()) || isset($usable[$key]))
            ? $key
            : null;

        return $this->success($message, [
            'result' => [
                'ringtone_default' => [
                    'department_id' => $departmentId,
                    'sound' => $present($setting?->sound),
                    'sound_urgent' => $present($setting?->sound_urgent),
                    'sound_followup' => $present($setting?->sound_followup),
                ],
            ],
        ]);
    }
}
