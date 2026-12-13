<?php

namespace Tests\Feature\Ringtones;

use App\Models\RingtoneSetting;
use Database\Factories\RingtoneFactory;
use Tests\ApiTestCase;

/**
 * The user side of the new-ticket alarm: the sound list, the effective value (user, then department,
 * then config) and the partial PUT.
 */
class RingtoneSettingsTest extends ApiTestCase
{
    private function departmentDefault(int $departmentId, array $values): void
    {
        RingtoneSetting::query()->create(['department_id' => $departmentId] + $values);
    }

    public function test_routes_require_authentication(): void
    {
        $this->getJson('/api/ringtones')->assertUnauthorized();
        $this->getJson('/api/ringtones/1/file')->assertUnauthorized();
        $this->getJson('/api/me/ringtone')->assertUnauthorized();
        $this->putJson('/api/me/ringtone', [])->assertUnauthorized();
    }

    public function test_the_effective_value_is_the_config_default_when_nothing_is_set(): void
    {
        $this->actingAsUser($this->itUser());

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('success', true)
            ->assertExactJson([
                'success' => true,
                'message' => 'Ringtone settings retrieved',
                'result' => ['ringtone' => [
                    'sound' => 'chime',
                    'sound_urgent' => 'alert',
                    'sound_followup' => 'ding-dong',
                    'volume' => 60,
                    'repeat' => false,
                    'enabled' => true,
                ]],
            ]);
    }

    public function test_the_department_default_replaces_the_config_default_and_the_user_replaces_both(): void
    {
        $this->departmentDefault($this->itDepartment()->id, ['sound' => 'bell', 'sound_urgent' => 'beep', 'volume' => 30, 'repeat' => true]);
        $user = $this->itUser();
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertOk()->assertJsonPath('result.ringtone', [
            'sound' => 'bell', 'sound_urgent' => 'beep', 'sound_followup' => 'ding-dong', 'volume' => 30, 'repeat' => true, 'enabled' => true,
        ]);

        RingtoneSetting::query()->create(['user_id' => $user->id, 'sound' => 'ding-dong', 'enabled' => false]);

        $this->getJson('/api/me/ringtone')->assertOk()->assertJsonPath('result.ringtone', [
            'sound' => 'ding-dong', 'sound_urgent' => 'beep', 'sound_followup' => 'ding-dong', 'volume' => 30, 'repeat' => true, 'enabled' => false,
        ]);
    }

    public function test_another_departments_default_does_not_apply(): void
    {
        $this->departmentDefault($this->engineeringDepartment()->id, ['sound' => 'bell', 'volume' => 10]);
        $this->actingAsUser($this->itUser());

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.volume', 60);
    }

    public function test_put_is_partial_returns_the_effective_value_and_keeps_the_other_fields(): void
    {
        $this->actingAsUser($this->itUser());

        $this->putJson('/api/me/ringtone', ['volume' => 80])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.ringtone', ['sound' => 'chime', 'sound_urgent' => 'alert', 'sound_followup' => 'ding-dong', 'volume' => 80, 'repeat' => false, 'enabled' => true]);

        $this->putJson('/api/me/ringtone', ['sound' => 'bell', 'repeat' => true, 'enabled' => false])->assertOk()
            ->assertJsonPath('result.ringtone', ['sound' => 'bell', 'sound_urgent' => 'alert', 'sound_followup' => 'ding-dong', 'volume' => 80, 'repeat' => true, 'enabled' => false]);

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone', ['sound' => 'bell', 'sound_urgent' => 'alert', 'sound_followup' => 'ding-dong', 'volume' => 80, 'repeat' => true, 'enabled' => false]);
    }

    public function test_a_put_of_only_enabled_creates_no_other_overrides_so_the_department_default_keeps_applying(): void
    {
        $this->departmentDefault($this->itDepartment()->id, ['sound' => 'bell', 'sound_urgent' => 'beep', 'volume' => 30, 'repeat' => true]);
        $user = $this->itUser();
        $this->actingAsUser($user);

        $this->putJson('/api/me/ringtone', ['enabled' => false])->assertOk()
            ->assertJsonPath('result.ringtone', ['sound' => 'bell', 'sound_urgent' => 'beep', 'sound_followup' => 'ding-dong', 'volume' => 30, 'repeat' => true, 'enabled' => false]);

        $own = RingtoneSetting::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertFalse($own->enabled);
        $this->assertNull($own->sound);
        $this->assertNull($own->sound_urgent);
        $this->assertNull($own->volume);
        $this->assertNull($own->repeat);

        $this->departmentDefault($this->engineeringDepartment()->id, ['sound' => 'alert']);
        RingtoneSetting::query()->where('department_id', $this->itDepartment()->id)->update(['sound' => 'ding-dong']);

        $this->getJson('/api/me/ringtone')->assertOk()->assertJsonPath('result.ringtone.sound', 'ding-dong');
    }

    public function test_an_empty_body_is_200_changes_nothing_and_returns_the_full_effective_value(): void
    {
        $this->departmentDefault($this->itDepartment()->id, ['sound' => 'bell', 'volume' => 30]);
        $user = $this->itUser();
        $this->actingAsUser($user);

        $this->putJson('/api/me/ringtone', [])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.ringtone', ['sound' => 'bell', 'sound_urgent' => 'alert', 'sound_followup' => 'ding-dong', 'volume' => 30, 'repeat' => false, 'enabled' => true]);

        $this->assertDatabaseMissing('ringtone_settings', ['user_id' => $user->id]);

        $this->putJson('/api/me/ringtone', ['volume' => 90])->assertOk();
        $this->putJson('/api/me/ringtone', [])->assertOk()->assertJsonPath('result.ringtone.volume', 90);
    }

    public function test_the_followup_sound_resolves_user_then_department_then_the_built_in_default(): void
    {
        $user = $this->itUser();
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound_followup', 'ding-dong');

        $this->departmentDefault($this->itDepartment()->id, ['sound_followup' => 'bell']);
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound_followup', 'bell');

        $this->putJson('/api/me/ringtone', ['sound_followup' => 'beep'])->assertOk()
            ->assertJsonPath('result.ringtone.sound_followup', 'beep')
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.sound_urgent', 'alert');

        $this->putJson('/api/me/ringtone', ['sound_followup' => null])->assertOk()
            ->assertJsonPath('result.ringtone.sound_followup', 'bell');

        $this->putJson('/api/me/ringtone', ['volume' => 70])->assertOk()
            ->assertJsonPath('result.ringtone.sound_followup', 'bell');
        $this->assertNull(RingtoneSetting::query()->where('user_id', $user->id)->value('sound_followup'));
    }

    public function test_a_followup_upload_is_accepted_and_falls_back_when_it_is_deactivated_or_foreign(): void
    {
        $own = RingtoneFactory::new()->forDepartment($this->itDepartment()->id)->create();
        $foreign = RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create();
        $this->departmentDefault($this->itDepartment()->id, ['sound_followup' => 'beep']);
        $this->actingAsUser($this->itUser());

        $this->putJson('/api/me/ringtone', ['sound_followup' => "upload:{$own->id}"])->assertOk()
            ->assertJsonPath('result.ringtone.sound_followup', "upload:{$own->id}");

        $own->update(['status' => false]);
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound_followup', 'beep');

        $this->putJson('/api/me/ringtone', ['sound_followup' => "upload:{$foreign->id}"])
            ->assertUnprocessable()->assertJsonValidationErrors('sound_followup');
    }

    public function test_the_followup_sound_rejects_bad_keys(): void
    {
        $this->actingAsUser($this->itUser());

        foreach (['nope', 'upload:abc', 'upload:99999', str_repeat('a', 41), ['bell']] as $value) {
            $this->putJson('/api/me/ringtone', ['sound_followup' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('sound_followup');
        }

        $this->assertDatabaseCount('ringtone_settings', 0);
    }

    public function test_an_empty_body_still_changes_nothing_with_the_followup_sound_in_the_result(): void
    {
        $user = $this->itUser();
        $this->actingAsUser($user);

        $this->putJson('/api/me/ringtone', [])->assertOk()
            ->assertJsonPath('result.ringtone.sound_followup', 'ding-dong');
        $this->assertDatabaseMissing('ringtone_settings', ['user_id' => $user->id]);
    }

    public function test_volume_zero_and_false_flags_are_real_values_not_inherited(): void
    {
        $this->departmentDefault($this->itDepartment()->id, ['volume' => 70, 'repeat' => true, 'enabled' => true]);
        $this->actingAsUser($this->itUser());

        $this->putJson('/api/me/ringtone', ['volume' => 0, 'repeat' => false, 'enabled' => false])->assertOk()
            ->assertJsonPath('result.ringtone.volume', 0)
            ->assertJsonPath('result.ringtone.repeat', false)
            ->assertJsonPath('result.ringtone.enabled', false);
    }

    public function test_null_clears_the_users_override_so_it_inherits_again(): void
    {
        $this->departmentDefault($this->itDepartment()->id, ['sound' => 'bell', 'volume' => 30]);
        $this->actingAsUser($this->itUser());

        $this->putJson('/api/me/ringtone', ['sound' => 'beep', 'volume' => 90])->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'beep')
            ->assertJsonPath('result.ringtone.volume', 90);

        $this->putJson('/api/me/ringtone', ['sound' => null])->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'bell')
            ->assertJsonPath('result.ringtone.volume', 90);

        $this->putJson('/api/me/ringtone', ['volume' => null])->assertOk()
            ->assertJsonPath('result.ringtone.volume', 30);

        $this->putJson('/api/me/ringtone', ['sound' => null, 'sound_urgent' => null, 'volume' => null, 'repeat' => null, 'enabled' => null])->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'bell');
    }

    public function test_a_user_can_pick_an_active_upload_for_everyone_or_for_their_department(): void
    {
        $everyone = RingtoneFactory::new()->create();
        $own = RingtoneFactory::new()->forDepartment($this->itDepartment()->id)->create();
        $this->actingAsUser($this->itUser());

        $this->putJson('/api/me/ringtone', ['sound' => "upload:{$everyone->id}", 'sound_urgent' => "upload:{$own->id}"])->assertOk()
            ->assertJsonPath('result.ringtone.sound', "upload:{$everyone->id}")
            ->assertJsonPath('result.ringtone.sound_urgent', "upload:{$own->id}");
    }

    public function test_a_deactivated_upload_falls_back_to_the_department_then_the_config_default(): void
    {
        $upload = RingtoneFactory::new()->create();
        $this->departmentDefault($this->itDepartment()->id, ['sound' => "upload:{$upload->id}", 'sound_urgent' => 'beep']);
        $user = $this->itUser();
        RingtoneSetting::query()->create(['user_id' => $user->id, 'sound' => "upload:{$upload->id}"]);
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertOk()->assertJsonPath('result.ringtone.sound', "upload:{$upload->id}");

        $upload->update(['status' => false]);

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.sound_urgent', 'beep');
    }

    public function test_a_users_dead_choice_falls_back_to_the_department_default_not_the_config(): void
    {
        $upload = RingtoneFactory::new()->create();
        $this->departmentDefault($this->itDepartment()->id, ['sound' => 'bell']);
        $user = $this->itUser();
        RingtoneSetting::query()->create(['user_id' => $user->id, 'sound' => "upload:{$upload->id}"]);
        $upload->update(['status' => false]);
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertOk()->assertJsonPath('result.ringtone.sound', 'bell');
    }

    public function test_an_upload_of_another_department_or_a_missing_one_is_never_returned(): void
    {
        $foreign = RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create();
        $user = $this->itUser();
        RingtoneSetting::query()->create([
            'user_id' => $user->id,
            'sound' => "upload:{$foreign->id}",
            'sound_urgent' => 'upload:99999',
        ]);
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.sound_urgent', 'alert');
    }

    public function test_an_unknown_stored_key_falls_back_instead_of_being_returned(): void
    {
        $user = $this->itUser();
        RingtoneSetting::query()->create(['user_id' => $user->id, 'sound' => 'gone-key', 'volume' => 20]);
        $this->actingAsUser($user);

        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.volume', 20);
    }

    public function test_put_rejects_bad_values_with_422(): void
    {
        $inactive = RingtoneFactory::new()->inactive()->create();
        $foreign = RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create();
        $this->actingAsUser($this->itUser());

        foreach ([
            ['sound', 'nope'],
            ['sound', 'upload:abc'],
            ['sound', 'upload:0'],
            ['sound', 'upload:99999'],
            ['sound', "upload:{$inactive->id}"],
            ['sound', "upload:{$foreign->id}"],
            ['sound', ['chime']],
            ['sound_urgent', 'Chime'],
            ['sound_urgent', str_repeat('a', 41)],
            ['volume', 101],
            ['volume', -1],
            ['volume', 'loud'],
            ['volume', 55.5],
            ['repeat', 'maybe'],
            ['enabled', 'sometimes'],
        ] as [$field, $value]) {
            $this->putJson('/api/me/ringtone', [$field => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('ringtone_settings', 0);
    }

    public function test_a_failed_put_changes_nothing(): void
    {
        $user = $this->itUser();
        $this->actingAsUser($user);
        $this->putJson('/api/me/ringtone', ['volume' => 40])->assertOk();

        $this->putJson('/api/me/ringtone', ['volume' => 50, 'sound' => 'nope'])->assertUnprocessable();

        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.volume', 40);
    }

    public function test_the_sound_list_has_the_built_in_sounds_first_then_the_visible_active_uploads(): void
    {
        $everyone = RingtoneFactory::new()->create(['name' => 'Zebra']);
        $own = RingtoneFactory::new()->forDepartment($this->itDepartment()->id)->create(['name' => 'Alpha']);
        RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create(['name' => 'Foreign']);
        RingtoneFactory::new()->inactive()->create(['name' => 'Retired']);
        $this->actingAsUser($this->itUser());

        $response = $this->getJson('/api/ringtones')->assertOk()->assertJsonPath('success', true);

        $this->assertSame([
            ['key' => 'chime', 'name' => 'Chime', 'type' => 'builtin', 'id' => null, 'active' => true],
            ['key' => 'bell', 'name' => 'Bell', 'type' => 'builtin', 'id' => null, 'active' => true],
            ['key' => 'beep', 'name' => 'Beep', 'type' => 'builtin', 'id' => null, 'active' => true],
            ['key' => 'ding-dong', 'name' => 'Ding-dong', 'type' => 'builtin', 'id' => null, 'active' => true],
            ['key' => 'alert', 'name' => 'Alert', 'type' => 'builtin', 'id' => null, 'active' => true],
            ['key' => "upload:{$own->id}", 'name' => 'Alpha', 'type' => 'uploaded', 'id' => $own->id, 'active' => true],
            ['key' => "upload:{$everyone->id}", 'name' => 'Zebra', 'type' => 'uploaded', 'id' => $everyone->id, 'active' => true],
        ], $response->json('result.ringtones'));
    }
}
