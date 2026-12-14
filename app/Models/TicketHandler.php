<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A buddy of a ticket: a staff member who works it beside the lead (tickets.assigned_user) with the lead's
 * rights. added_via is "request" (accepted a help request) or "assigned" (added by a Section Head, or the
 * lead that was replaced).
 */
class TicketHandler extends Model
{
    public const VIA_REQUEST = 'request';

    public const VIA_ASSIGNED = 'assigned';

    protected $fillable = ['ticket_id', 'user_id', 'added_via', 'added_by', 'help_request_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ticket_id' => 'integer', 'user_id' => 'integer', 'added_by' => 'integer', 'help_request_id' => 'integer'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
