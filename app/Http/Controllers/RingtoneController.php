<?php

namespace App\Http\Controllers;

use App\Models\Ringtone;
use App\Services\RingtoneResolver;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sounds a signed-in user can pick (built-in plus the active uploads visible to their department)
 * and the streaming of an uploaded file. Uploaded files are never public; this is the only way to
 * reach them.
 */
class RingtoneController extends Controller
{
    use ApiResponseTrait;

    public function index(Request $request, RingtoneResolver $resolver)
    {
        $rows = [];

        foreach ($resolver->builtinSounds() as $key => $name) {
            $rows[] = ['key' => $key, 'name' => $name, 'type' => 'builtin', 'id' => null, 'active' => true];
        }

        $uploads = Ringtone::query()->visibleTo($request->user()->department_id)->orderBy('name')->orderBy('id')->get();

        foreach ($uploads as $ringtone) {
            $rows[] = ['key' => $ringtone->key(), 'name' => $ringtone->name, 'type' => 'uploaded', 'id' => $ringtone->id, 'active' => true];
        }

        return $this->success('Ringtones retrieved', ['result' => ['ringtones' => $rows]]);
    }

    public function file(Request $request, string $id): Response
    {
        $ringtone = ctype_digit($id)
            ? Ringtone::query()->visibleTo($request->user()->department_id)->find($id)
            : null;

        $disk = Storage::disk(config('ringtones.upload.disk'));

        if ($ringtone === null || ! $disk->exists($ringtone->path)) {
            return $this->error('Ringtone not found.', 404);
        }

        return $disk->response($ringtone->path, null, [
            'Content-Type' => $ringtone->mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
