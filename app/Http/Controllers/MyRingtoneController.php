<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateMyRingtoneRequest;
use App\Models\RingtoneSetting;
use App\Services\RingtoneResolver;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;

/**
 * The caller's alarm settings. GET and PUT both return the effective value (own value, else the
 * department default, else the built-in default). PUT is partial; null clears the caller's own value.
 */
class MyRingtoneController extends Controller
{
    use ApiResponseTrait;

    public function show(Request $request, RingtoneResolver $resolver)
    {
        return $this->success('Ringtone settings retrieved', [
            'result' => ['ringtone' => $resolver->effectiveFor($request->user())],
        ]);
    }

    public function update(UpdateMyRingtoneRequest $request, RingtoneResolver $resolver)
    {
        $user = $request->user();

        $values = array_intersect_key($request->validated(), array_flip(RingtoneResolver::FIELDS));

        foreach (['repeat', 'enabled'] as $flag) {
            if (isset($values[$flag])) {
                $values[$flag] = filter_var($values[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        if ($values !== []) {
            RingtoneSetting::query()->updateOrCreate(['user_id' => $user->id], $values);
        }

        return $this->success('Ringtone settings updated', [
            'result' => ['ringtone' => $resolver->effectiveFor($user)],
        ]);
    }
}
