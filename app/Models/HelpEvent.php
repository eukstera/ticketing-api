<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One notification of the help alarm feed (help_requested, added_as_helper, help_accepted). Who sees it
 * is decided by HelpEventController, not stored here.
 */
class HelpEvent extends Model
{
    public const REQUESTED = 'help_requested';

    public const ADDED = 'added_as_helper';

    public const ACCEPTED = 'help_accepted';

    public const UPDATED_AT = null;

    protected $fillable = ['type', 'ticket_id', 'help_request_id', 'actor_id', 'target_user_id', 'department_id', 'note'];
}
