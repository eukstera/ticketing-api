<?php

namespace App\Models;

use Database\Factories\RingtoneFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An uploaded alarm sound. department_id null means every department; status false is a soft
 * deactivate (the file is kept). The file is only served through GET /api/ringtones/{id}/file.
 */
class Ringtone extends Model
{
    /** @use HasFactory<RingtoneFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'original_name',
        'path',
        'mime',
        'size',
        'department_id',
        'uploaded_by',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'department_id' => 'integer',
            'uploaded_by' => 'integer',
            'status' => 'boolean',
        ];
    }

    /** The key the front end and the settings use: "upload:<id>". */
    public function key(): string
    {
        return 'upload:'.$this->id;
    }

    /**
     * Active sounds a user of the given department may pick or hear.
     *
     * @param  Builder<Ringtone>  $query
     * @return Builder<Ringtone>
     */
    public function scopeVisibleTo(Builder $query, ?int $departmentId): Builder
    {
        return $query->where('status', true)->where(function (Builder $visible) use ($departmentId) {
            $visible->whereNull('department_id');

            if ($departmentId !== null) {
                $visible->orWhere('department_id', $departmentId);
            }
        });
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
