<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One user's own alarm choice (user_id set) or a department default (department_id set). A null
 * column means "inherit from the next level".
 */
class RingtoneSetting extends Model
{
    protected $fillable = [
        'user_id',
        'department_id',
        'sound',
        'sound_urgent',
        'sound_followup',
        'volume',
        'repeat',
        'enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'department_id' => 'integer',
            'volume' => 'integer',
            'repeat' => 'boolean',
            'enabled' => 'boolean',
        ];
    }
}
