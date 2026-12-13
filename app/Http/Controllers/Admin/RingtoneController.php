<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListAdminResourceRequest;
use App\Http\Requests\Admin\StoreRingtoneRequest;
use App\Http\Resources\Admin\RingtoneResource;
use App\Models\Ringtone;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Section Heads manage the uploaded alarm sounds: list (inactive ones included), upload and deactivate.
 * DELETE is a soft deactivate; the file stays on the private disk. The file gets a random server-side
 * name, and its type comes from its real content. The admin gate is enforced by the can:admin route
 * middleware.
 */
class RingtoneController extends Controller
{
    use ApiResponseTrait;

    public function index(ListAdminResourceRequest $request): JsonResponse
    {
        $query = Ringtone::query()->with(['department', 'uploader']);

        if ($request->filled('search')) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->validated('search')).'%';

            $query->whereRaw("name like ? escape '!'", [$like]);
        }

        match ($request->validated('status', 'all')) {
            'active' => $query->where('status', true),
            'inactive' => $query->where('status', false),
            default => null,
        };

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->integer('department_id'));
        }

        $paginator = $query->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->through(fn (Ringtone $ringtone) => (new RingtoneResource($ringtone))->resolve());

        return $this->success('Ringtone list retrieved', [
            'result' => ['ringtones' => $paginator->toArray()],
        ]);
    }

    public function store(StoreRingtoneRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $type = config('ringtones.upload.types')[$file->getMimeType()];

        $departmentId = $request->has('department_id')
            ? $request->validated('department_id')
            : $request->user()->department_id;

        $path = Storage::disk(config('ringtones.upload.disk'))->putFileAs(
            config('ringtones.upload.directory'),
            $file,
            Str::uuid().'.'.$type['extension'],
        );

        if ($path === false) {
            return $this->error('The sound file could not be saved.', 500);
        }

        $ringtone = Ringtone::query()->create([
            'name' => trim($request->validated('name')),
            'original_name' => Str::limit(basename((string) $file->getClientOriginalName()), 250, ''),
            'path' => $path,
            'mime' => $type['mime'],
            'size' => $file->getSize(),
            'department_id' => $departmentId,
            'uploaded_by' => $request->user()->id,
            'status' => true,
        ]);

        return $this->success('Ringtone uploaded', [
            'result' => ['ringtone' => (new RingtoneResource($ringtone->load(['department', 'uploader'])))->resolve()],
        ], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $ringtone = ctype_digit($id) ? Ringtone::query()->find($id) : null;

        if ($ringtone === null) {
            return $this->error('Ringtone not found.', 404);
        }

        $ringtone->update(['status' => false]);

        return $this->success('Ringtone deactivated', [
            'result' => ['ringtone' => (new RingtoneResource($ringtone->load(['department', 'uploader'])))->resolve()],
        ]);
    }
}
