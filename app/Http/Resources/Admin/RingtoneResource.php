<?php

namespace App\Http\Resources\Admin;

use App\Models\Ringtone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Ringtone
 */
class RingtoneResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $uploader = $this->uploader;

        return [
            'id' => $this->id,
            'key' => $this->key(),
            'name' => $this->name,
            'original_name' => $this->original_name,
            'type' => 'uploaded',
            'mime' => $this->mime,
            'size' => $this->size,
            'department_id' => $this->department_id,
            'department' => $this->department?->department,
            'uploaded_by' => $this->uploaded_by,
            'uploaded_by_name' => $uploader === null ? null : trim($uploader->first_name.' '.$uploader->last_name),
            'status' => (bool) $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
