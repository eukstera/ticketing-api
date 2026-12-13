<?php

namespace Tests\Feature\Ringtones;

use App\Models\Ringtone;
use App\Models\RingtoneSetting;
use App\Models\User;
use Database\Factories\RingtoneFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;

/**
 * The Section Head side of the new-ticket alarm (department defaults, uploads, deactivation) and the
 * file download. Uploads use real files, so the content check (finfo) really runs.
 */
class AdminRingtoneTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function sectionHead(?int $departmentId = null): User
    {
        return User::factory()->departmentHead()->inDepartment($departmentId ?? $this->itDepartment()->id)->create();
    }

    private function wavBytes(int $dataBytes = 2000): string
    {
        return 'RIFF'.pack('V', 36 + $dataBytes).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            .'data'.pack('V', $dataBytes).str_repeat("\x80", $dataBytes);
    }

    private function mp3Bytes(): string
    {
        return "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00".str_repeat("\x00", 413), 6);
    }

    private function oggBytes(): string
    {
        return "OggS\x00\x02".str_repeat("\x00", 20)."\x01\x1E\x01vorbis".str_repeat("\x00", 200);
    }

    private function upload(string $bytes, string $clientName = 'sound.wav'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'rt');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $clientName, null, null, true);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function postRingtone(array $fields): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->post('/api/admin/ringtones', $fields);
    }

    public function test_admin_routes_require_authentication(): void
    {
        $this->getJson('/api/admin/ringtone-default')->assertUnauthorized();
        $this->putJson('/api/admin/ringtone-default', [])->assertUnauthorized();
        $this->getJson('/api/admin/ringtones')->assertUnauthorized();
        $this->postJson('/api/admin/ringtones', [])->assertUnauthorized();
        $this->deleteJson('/api/admin/ringtones/1')->assertUnauthorized();
    }

    public function test_only_section_heads_reach_the_admin_routes(): void
    {
        $ringtone = RingtoneFactory::new()->create();

        foreach ([$this->itUser(), User::factory()->encoder()->inDepartment($this->itDepartment())->create()] as $user) {
            $this->actingAsUser($user);

            $this->getJson('/api/admin/ringtone-default')->assertForbidden();
            $this->putJson('/api/admin/ringtone-default', ['sound' => 'bell'])->assertForbidden();
            $this->getJson('/api/admin/ringtones')->assertForbidden();
            $this->postJson('/api/admin/ringtones', [])->assertForbidden();
            $this->deleteJson("/api/admin/ringtones/{$ringtone->id}")->assertForbidden();
        }

        $this->assertTrue($ringtone->refresh()->status);
    }

    public function test_the_default_is_empty_until_set_and_belongs_to_the_heads_own_department(): void
    {
        $this->actingAsAdmin($this->sectionHead());

        $this->getJson('/api/admin/ringtone-default')->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => 'Ringtone default retrieved',
                'result' => ['ringtone_default' => ['department_id' => $this->itDepartment()->id, 'sound' => null, 'sound_urgent' => null, 'sound_followup' => null]],
            ]);
    }

    public function test_the_head_sets_the_department_default_and_users_inherit_it(): void
    {
        $head = $this->sectionHead();
        $staff = $this->itUser();
        $this->actingAsAdmin($head);

        $this->putJson('/api/admin/ringtone-default', ['sound' => 'bell', 'sound_urgent' => 'beep'])->assertOk()
            ->assertJsonPath('result.ringtone_default', ['department_id' => $this->itDepartment()->id, 'sound' => 'bell', 'sound_urgent' => 'beep', 'sound_followup' => null]);

        $this->getJson('/api/admin/ringtone-default')->assertJsonPath('result.ringtone_default.sound', 'bell');

        $this->actingAsUser($staff);
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound', 'bell')
            ->assertJsonPath('result.ringtone.sound_urgent', 'beep');
    }

    public function test_the_default_update_is_partial_and_null_clears_a_sound(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $this->putJson('/api/admin/ringtone-default', ['sound' => 'bell', 'sound_urgent' => 'beep'])->assertOk();

        $this->putJson('/api/admin/ringtone-default', ['sound' => 'ding-dong'])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound', 'ding-dong')
            ->assertJsonPath('result.ringtone_default.sound_urgent', 'beep');

        $this->putJson('/api/admin/ringtone-default', ['sound_urgent' => null])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound', 'ding-dong')
            ->assertJsonPath('result.ringtone_default.sound_urgent', null);

        $this->assertDatabaseCount('ringtone_settings', 1);
    }

    public function test_the_followup_default_is_set_partially_cleared_and_inherited_by_users(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $upload = RingtoneFactory::new()->create();

        $this->putJson('/api/admin/ringtone-default', ['sound_followup' => 'beep'])->assertOk()
            ->assertJsonPath('result.ringtone_default', ['department_id' => $this->itDepartment()->id, 'sound' => null, 'sound_urgent' => null, 'sound_followup' => 'beep']);

        $this->putJson('/api/admin/ringtone-default', ['sound' => 'bell'])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound_followup', 'beep');

        $this->putJson('/api/admin/ringtone-default', [])->assertOk()
            ->assertJsonPath('result.ringtone_default', ['department_id' => $this->itDepartment()->id, 'sound' => 'bell', 'sound_urgent' => null, 'sound_followup' => 'beep']);

        $this->putJson('/api/admin/ringtone-default', ['sound_followup' => "upload:{$upload->id}"])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound_followup', "upload:{$upload->id}");

        $this->actingAsUser($this->itUser());
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound_followup', "upload:{$upload->id}");

        $this->actingAsAdmin($this->sectionHead());
        $this->deleteJson("/api/admin/ringtones/{$upload->id}")->assertOk();
        $this->getJson('/api/admin/ringtone-default')->assertJsonPath('result.ringtone_default.sound_followup', null);

        $this->actingAsUser($this->itUser());
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound_followup', 'ding-dong');

        $this->actingAsAdmin($this->sectionHead());
        $this->putJson('/api/admin/ringtone-default', ['sound_followup' => null])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound_followup', null)
            ->assertJsonPath('result.ringtone_default.sound', 'bell');
        $this->assertDatabaseCount('ringtone_settings', 1);
    }

    public function test_the_followup_default_rejects_bad_and_foreign_sounds(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $engineeringOnly = RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create();
        $inactive = RingtoneFactory::new()->inactive()->create();

        foreach (['nope', "upload:{$engineeringOnly->id}", "upload:{$inactive->id}", 'upload:abc'] as $value) {
            $this->putJson('/api/admin/ringtone-default', ['sound_followup' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('sound_followup');
        }

        $this->putJson('/api/admin/ringtone-default', ['department_id' => $this->engineeringDepartment()->id, 'sound_followup' => "upload:{$engineeringOnly->id}"])->assertOk();
        $this->assertDatabaseCount('ringtone_settings', 1);
    }

    public function test_the_head_can_read_and_set_another_departments_default(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $engineering = $this->engineeringDepartment()->id;

        $this->putJson('/api/admin/ringtone-default', ['department_id' => $engineering, 'sound' => 'beep'])->assertOk()
            ->assertJsonPath('result.ringtone_default', ['department_id' => $engineering, 'sound' => 'beep', 'sound_urgent' => null, 'sound_followup' => null]);

        $this->getJson("/api/admin/ringtone-default?department_id={$engineering}")->assertOk()
            ->assertJsonPath('result.ringtone_default.sound', 'beep');

        $this->getJson('/api/admin/ringtone-default')->assertJsonPath('result.ringtone_default.sound', null);
    }

    public function test_the_default_rejects_bad_sounds_and_departments(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $engineeringOnly = RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create();
        $inactive = RingtoneFactory::new()->inactive()->create();

        $this->putJson('/api/admin/ringtone-default', ['sound' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('sound');
        $this->putJson('/api/admin/ringtone-default', ['sound_urgent' => "upload:{$inactive->id}"])->assertUnprocessable()->assertJsonValidationErrors('sound_urgent');
        $this->putJson('/api/admin/ringtone-default', ['sound' => "upload:{$engineeringOnly->id}"])->assertUnprocessable()->assertJsonValidationErrors('sound');
        $this->putJson('/api/admin/ringtone-default', ['department_id' => 9999, 'sound' => 'bell'])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->getJson('/api/admin/ringtone-default?department_id=abc')->assertUnprocessable();

        $this->putJson('/api/admin/ringtone-default', ['department_id' => $this->engineeringDepartment()->id, 'sound' => "upload:{$engineeringOnly->id}"])->assertOk();

        $this->assertDatabaseCount('ringtone_settings', 1);
    }

    public function test_a_deactivated_department_default_reads_as_null_and_users_fall_back(): void
    {
        $upload = RingtoneFactory::new()->create();
        $this->actingAsAdmin($this->sectionHead());
        $this->putJson('/api/admin/ringtone-default', ['sound' => "upload:{$upload->id}"])->assertOk()
            ->assertJsonPath('result.ringtone_default.sound', "upload:{$upload->id}");

        $this->deleteJson("/api/admin/ringtones/{$upload->id}")->assertOk();

        $this->getJson('/api/admin/ringtone-default')->assertJsonPath('result.ringtone_default.sound', null);

        $this->actingAsUser($this->itUser());
        $this->getJson('/api/me/ringtone')->assertJsonPath('result.ringtone.sound', 'chime');
    }

    public function test_upload_then_list_then_download_returns_the_same_bytes_with_the_right_headers(): void
    {
        $bytes = $this->wavBytes();
        $head = $this->sectionHead();
        $this->actingAsAdmin($head);

        $created = $this->postRingtone(['name' => '  Front desk bell ', 'file' => $this->upload($bytes, 'My Sound!.wav')])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.ringtone.name', 'Front desk bell')
            ->assertJsonPath('result.ringtone.type', 'uploaded')
            ->assertJsonPath('result.ringtone.mime', 'audio/wav')
            ->assertJsonPath('result.ringtone.size', strlen($bytes))
            ->assertJsonPath('result.ringtone.department_id', $this->itDepartment()->id)
            ->assertJsonPath('result.ringtone.department', 'IT')
            ->assertJsonPath('result.ringtone.uploaded_by', $head->id)
            ->assertJsonPath('result.ringtone.uploaded_by_name', trim($head->first_name.' '.$head->last_name))
            ->assertJsonPath('result.ringtone.status', true);

        $id = $created->json('result.ringtone.id');
        $created->assertJsonPath('result.ringtone.key', "upload:{$id}");

        $ringtone = Ringtone::query()->findOrFail($id);
        $this->assertMatchesRegularExpression('#^ringtones/[0-9a-f-]{36}\.wav$#', $ringtone->path);
        $this->assertSame('My Sound!.wav', $ringtone->original_name);
        Storage::disk('local')->assertExists($ringtone->path);
        Storage::disk('public')->assertMissing($ringtone->path);

        $this->getJson('/api/admin/ringtones')->assertOk()
            ->assertJsonPath('result.ringtones.total', 1)
            ->assertJsonPath('result.ringtones.data.0.id', $id)
            ->assertJsonStructure(['result' => ['ringtones' => ['data' => [['id', 'key', 'name', 'type', 'department_id', 'department', 'size', 'uploaded_by', 'uploaded_by_name', 'status', 'created_at']], 'current_page', 'per_page', 'total']]]);

        $this->actingAsUser($this->itUser());
        $this->getJson('/api/ringtones')->assertJsonFragment(['key' => "upload:{$id}", 'name' => 'Front desk bell', 'type' => 'uploaded', 'id' => $id, 'active' => true]);

        $download = $this->get("/api/ringtones/{$id}/file", ['Accept' => 'application/json'])->assertOk();
        $download->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringContainsString('private', $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=86400', $download->headers->get('Cache-Control'));
        $download->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($bytes, $download->streamedContent());
    }

    public function test_mp3_and_ogg_files_are_accepted_and_stored_with_their_real_type(): void
    {
        $this->actingAsAdmin($this->sectionHead());

        $this->postRingtone(['name' => 'Mp3', 'file' => $this->upload($this->mp3Bytes(), 'a.mp3')])->assertCreated()
            ->assertJsonPath('result.ringtone.mime', 'audio/mpeg');
        $this->postRingtone(['name' => 'Ogg', 'file' => $this->upload($this->oggBytes(), 'a.ogg')])->assertCreated()
            ->assertJsonPath('result.ringtone.mime', 'audio/ogg');

        $this->assertSame(['mp3', 'ogg'], Ringtone::query()->orderBy('id')->get()->map(fn (Ringtone $r) => pathinfo($r->path, PATHINFO_EXTENSION))->all());
    }

    public function test_the_stored_extension_follows_the_content_not_the_client_name(): void
    {
        $this->actingAsAdmin($this->sectionHead());

        $this->postRingtone(['name' => 'Wav as mp3', 'file' => $this->upload($this->wavBytes(), 'x.mp3')])->assertCreated();

        $this->assertStringEndsWith('.wav', Ringtone::query()->firstOrFail()->path);
    }

    public function test_the_upload_rejects_bad_files(): void
    {
        $this->actingAsAdmin($this->sectionHead());

        $cases = [
            'no file' => [['name' => 'A'], 'file'],
            'no name' => [['file' => $this->upload($this->wavBytes())], 'name'],
            'long name' => [['name' => str_repeat('a', 81), 'file' => $this->upload($this->wavBytes())], 'name'],
            'text file' => [['name' => 'A', 'file' => $this->upload('just some text', 'a.txt')], 'file'],
            'php disguised as mp3' => [['name' => 'A', 'file' => $this->upload("<?php echo 'x';", 'evil.mp3')], 'file'],
            'png disguised as wav' => [['name' => 'A', 'file' => $this->upload("\x89PNG\r\n\x1a\n".str_repeat("\x00", 100), 'a.wav')], 'file'],
            'real wav with a php extension' => [['name' => 'A', 'file' => $this->upload($this->wavBytes(), 'a.php')], 'file'],
            'real wav with a txt extension' => [['name' => 'A', 'file' => $this->upload($this->wavBytes(), 'a.txt')], 'file'],
            'too large' => [['name' => 'A', 'file' => $this->upload($this->wavBytes(501 * 1024))], 'file'],
            'not a file' => [['name' => 'A', 'file' => 'sound.wav'], 'file'],
        ];

        foreach ($cases as $label => [$fields, $errorField]) {
            $this->postRingtone($fields)->assertUnprocessable()->assertJsonValidationErrors($errorField, responseKey: 'errors');
        }

        $this->assertDatabaseCount('ringtones', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_file_of_exactly_500_kb_is_accepted(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $bytes = $this->wavBytes(500 * 1024 - 44);

        $this->assertSame(500 * 1024, strlen($bytes));
        $this->postRingtone(['name' => 'Big', 'file' => $this->upload($bytes)])->assertCreated();
    }

    public function test_the_department_of_an_upload_defaults_to_the_heads_and_can_be_set_or_made_global(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $engineering = $this->engineeringDepartment()->id;

        $default = $this->postRingtone(['name' => 'Default', 'file' => $this->upload($this->wavBytes())])->assertCreated();
        $explicit = $this->postRingtone(['name' => 'Explicit', 'department_id' => $engineering, 'file' => $this->upload($this->wavBytes())])->assertCreated();
        $all = $this->postRingtone(['name' => 'All', 'department_id' => 'all', 'file' => $this->upload($this->wavBytes())])->assertCreated();
        $empty = $this->postRingtone(['name' => 'Empty', 'department_id' => '', 'file' => $this->upload($this->wavBytes())])->assertCreated();

        $this->assertSame($this->itDepartment()->id, $default->json('result.ringtone.department_id'));
        $this->assertSame($engineering, $explicit->json('result.ringtone.department_id'));
        $this->assertNull($all->json('result.ringtone.department_id'));
        $this->assertNull($all->json('result.ringtone.department'));
        $this->assertNull($empty->json('result.ringtone.department_id'));

        $this->postRingtone(['name' => 'Bad', 'department_id' => 9999, 'file' => $this->upload($this->wavBytes())])
            ->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->postRingtone(['name' => 'Bad', 'department_id' => 'everyone', 'file' => $this->upload($this->wavBytes())])
            ->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_the_admin_list_includes_inactive_sounds_and_filters(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        RingtoneFactory::new()->create(['name' => 'Alpha bell']);
        RingtoneFactory::new()->inactive()->create(['name' => 'Beta bell']);
        RingtoneFactory::new()->forDepartment($this->engineeringDepartment()->id)->create(['name' => 'Gamma 100%']);

        $names = fn (string $query) => array_column($this->getJson("/api/admin/ringtones{$query}")->assertOk()->json('result.ringtones.data'), 'name');

        $this->assertSame(['Gamma 100%', 'Beta bell', 'Alpha bell'], $names(''));
        $this->assertSame(['Beta bell'], $names('?status=inactive'));
        $this->assertSame(['Gamma 100%', 'Alpha bell'], $names('?status=active'));
        $this->assertSame(['Beta bell', 'Alpha bell'], $names('?search=bell'));
        $this->assertSame(['Gamma 100%'], $names('?search=100%25'));
        $this->assertSame(['Gamma 100%'], $names('?department_id='.$this->engineeringDepartment()->id));
        $this->getJson('/api/admin/ringtones?per_page=2')->assertJsonPath('result.ringtones.per_page', 2)
            ->assertJsonPath('result.ringtones.total', 3)->assertJsonCount(2, 'result.ringtones.data');
    }

    public function test_delete_deactivates_keeps_the_file_and_hides_the_sound_from_users(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $id = $this->postRingtone(['name' => 'Soon gone', 'file' => $this->upload($this->wavBytes())])->assertCreated()->json('result.ringtone.id');
        $path = Ringtone::query()->findOrFail($id)->path;

        $this->deleteJson("/api/admin/ringtones/{$id}")->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.ringtone.status', false);

        $this->assertDatabaseHas('ringtones', ['id' => $id, 'status' => false]);
        Storage::disk('local')->assertExists($path);
        $this->deleteJson("/api/admin/ringtones/{$id}")->assertOk();

        $this->getJson('/api/admin/ringtones')->assertJsonPath('result.ringtones.data.0.status', false);

        $this->actingAsUser($this->itUser());
        $this->assertNotContains("upload:{$id}", array_column($this->getJson('/api/ringtones')->json('result.ringtones'), 'key'));
        $this->getJson("/api/ringtones/{$id}/file")->assertNotFound();
        $this->putJson('/api/me/ringtone', ['sound' => "upload:{$id}"])->assertUnprocessable();
    }

    public function test_delete_of_an_unknown_ringtone_is_404_and_nothing_is_hard_deleted(): void
    {
        $this->actingAsAdmin($this->sectionHead());

        $this->deleteJson('/api/admin/ringtones/9999')->assertNotFound()->assertJsonPath('success', false);
        $this->deleteJson('/api/admin/ringtones/abc')->assertNotFound();
        $this->assertSame(0, Ringtone::query()->count());
    }

    public function test_a_user_who_chose_a_sound_that_is_deactivated_hears_the_fallback(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $id = $this->postRingtone(['name' => 'Mine', 'file' => $this->upload($this->wavBytes())])->assertCreated()->json('result.ringtone.id');
        $this->actingAsUser($staff = $this->itUser());
        $this->putJson('/api/me/ringtone', ['sound' => "upload:{$id}", 'volume' => 40])->assertOk()
            ->assertJsonPath('result.ringtone.sound', "upload:{$id}");

        $this->actingAsAdmin($this->sectionHead());
        $this->deleteJson("/api/admin/ringtones/{$id}")->assertOk();

        $this->actingAsUser($staff);
        $this->getJson('/api/me/ringtone')->assertOk()
            ->assertJsonPath('result.ringtone.sound', 'chime')
            ->assertJsonPath('result.ringtone.volume', 40);
        $this->assertSame("upload:{$id}", RingtoneSetting::query()->where('user_id', $staff->id)->value('sound'));
    }

    public function test_the_file_is_served_only_to_users_who_may_see_the_sound(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $forIt = $this->postRingtone(['name' => 'IT', 'file' => $this->upload($this->wavBytes())])->json('result.ringtone.id');
        $forAll = $this->postRingtone(['name' => 'All', 'department_id' => 'all', 'file' => $this->upload($this->wavBytes())])->json('result.ringtone.id');

        $this->actingAsUser($this->itUser());
        $this->get("/api/ringtones/{$forIt}/file")->assertOk();
        $this->get("/api/ringtones/{$forAll}/file")->assertOk();
        $this->getJson('/api/ringtones/9999/file')->assertNotFound()->assertJsonPath('success', false);
        $this->getJson('/api/ringtones/abc/file')->assertNotFound();

        $this->actingAsUser($this->engineeringUser());
        $this->getJson("/api/ringtones/{$forIt}/file")->assertNotFound();
        $this->get("/api/ringtones/{$forAll}/file")->assertOk();
    }

    public function test_the_file_is_404_when_it_is_missing_from_the_disk(): void
    {
        $ringtone = RingtoneFactory::new()->create();
        $this->actingAsUser($this->itUser());

        $this->getJson("/api/ringtones/{$ringtone->id}/file")->assertNotFound();
    }

    public function test_the_file_is_never_reachable_by_a_public_url(): void
    {
        $this->actingAsAdmin($this->sectionHead());
        $id = $this->postRingtone(['name' => 'Private', 'file' => $this->upload($this->wavBytes())])->json('result.ringtone.id');
        $path = Ringtone::query()->findOrFail($id)->path;

        $this->assertSame('local', config('ringtones.upload.disk'));
        $this->assertNull(config('filesystems.disks.local.url'));
        $this->assertFalse(Storage::disk('public')->exists($path));
    }
}
