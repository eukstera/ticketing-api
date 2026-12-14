<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The lead's call for help on a ticket. One request is open at a time; the first staff member who accepts
 * it becomes a buddy. It is cancelled by the lead or a Section Head, or when the ticket stops being worked on.
 */
class HelpRequest extends Model
{
    public const OPEN = 'open';

    public const ACCEPTED = 'accepted';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['ticket_id', 'requested_by', 'note', 'status', 'accepted_by', 'accepted_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ticket_id' => 'integer', 'requested_by' => 'integer', 'accepted_by' => 'integer', 'accepted_at' => 'datetime'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
