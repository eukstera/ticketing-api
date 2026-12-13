<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One chat message of a ticket, plain text. sender is "requester" (the person who asked, identified by
 * ticket number and name, no account) or "staff" (user_id is the replying account). A follow-up message
 * is answered_at / answered_by once any staff member replies.
 */
class TicketMessage extends Model
{
    public const REQUESTER = 'requester';

    public const STAFF = 'staff';

    protected $fillable = [
        'ticket_id',
        'sender',
        'user_id',
        'sender_name',
        'body',
        'is_follow_up',
        'answered_at',
        'answered_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ticket_id' => 'integer',
            'user_id' => 'integer',
            'is_follow_up' => 'boolean',
            'answered_at' => 'datetime',
            'answered_by' => 'integer',
        ];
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
