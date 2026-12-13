<?php

namespace App\Services;

use App\Models\Ringtone;
use App\Models\RingtoneSetting;
use App\Models\User;

/**
 * Works out which alarm sound a user hears. Every field is resolved on its own: the user's own value,
 * else the user's department default, else config('ringtones.defaults'). A sound that is unknown,
 * deactivated or not visible to the department falls back to the next level and is never returned.
 */
class RingtoneResolver
{
    public const SOUND_FIELDS = ['sound', 'sound_urgent', 'sound_followup'];

    public const FIELDS = ['sound', 'sound_urgent', 'sound_followup', 'volume', 'repeat', 'enabled'];

    /**
     * @return array<string, string> built-in key => readable name
     */
    public function builtinSounds(): array
    {
        return config('ringtones.builtin');
    }

    /**
     * The id behind an "upload:<id>" key, or null when the key has another shape.
     */
    public function uploadId(string $key): ?int
    {
        return preg_match('/^upload:([1-9][0-9]{0,17})$/', $key, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * Whether a sound key can be used by a department: a built-in key, or an active upload that is
     * for every department or for this one.
     */
    public function isSelectable(string $key, ?int $departmentId): bool
    {
        if (array_key_exists($key, $this->builtinSounds())) {
            return true;
        }

        $id = $this->uploadId($key);

        return $id !== null && Ringtone::query()->visibleTo($departmentId)->whereKey($id)->exists();
    }

    /**
     * The effective alarm settings of a user.
     *
     * @return array{sound: string, sound_urgent: string, sound_followup: string, volume: int, repeat: bool, enabled: bool}
     */
    public function effectiveFor(User $user): array
    {
        $departmentId = $user->department_id;

        $layers = array_values(array_filter([
            RingtoneSetting::query()->where('user_id', $user->id)->first(),
            $departmentId === null ? null : $this->departmentSetting($departmentId),
        ]));

        $usableUploads = $this->usableUploadKeys($layers, $departmentId);
        $defaults = config('ringtones.defaults');
        $effective = [];

        foreach (self::SOUND_FIELDS as $field) {
            $effective[$field] = $defaults[$field];

            foreach ($layers as $layer) {
                $value = $layer->{$field};

                if ($value !== null && (array_key_exists($value, $this->builtinSounds()) || isset($usableUploads[$value]))) {
                    $effective[$field] = $value;

                    break;
                }
            }
        }

        foreach (['volume', 'repeat', 'enabled'] as $field) {
            $effective[$field] = $defaults[$field];

            foreach ($layers as $layer) {
                if ($layer->{$field} !== null) {
                    $effective[$field] = $layer->{$field};

                    break;
                }
            }
        }

        return [
            'sound' => $effective['sound'],
            'sound_urgent' => $effective['sound_urgent'],
            'sound_followup' => $effective['sound_followup'],
            'volume' => (int) $effective['volume'],
            'repeat' => (bool) $effective['repeat'],
            'enabled' => (bool) $effective['enabled'],
        ];
    }

    public function departmentSetting(int $departmentId): ?RingtoneSetting
    {
        return RingtoneSetting::query()->where('department_id', $departmentId)->whereNull('user_id')->first();
    }

    /**
     * The upload keys named by the given settings that are still active and visible to the department.
     *
     * @param  array<int, RingtoneSetting>  $settings
     * @return array<string, true>
     */
    public function usableUploadKeys(array $settings, ?int $departmentId): array
    {
        $ids = [];

        foreach ($settings as $setting) {
            foreach (self::SOUND_FIELDS as $field) {
                $id = $setting->{$field} === null ? null : $this->uploadId($setting->{$field});

                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $usable = [];

        foreach (Ringtone::query()->visibleTo($departmentId)->whereKey($ids)->pluck('id') as $id) {
            $usable['upload:'.$id] = true;
        }

        return $usable;
    }
}
