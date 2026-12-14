<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Completion confirmation
    |--------------------------------------------------------------------------
    |
    | A completed ticket waits for the requester to confirm it. Tickets nobody
    | answers are closed automatically after this many calendar days.
    |
    */

    'autoclose_days' => (int) env('TICKET_AUTOCLOSE_DAYS', 30),

    /*
    | Base URL of the requestor portal. The emailed link is
    | {requestor_portal_url}/confirm/{token}; it comes from here, never from
    | the request, so a forged Host header cannot change where it points.
    */

    'requestor_portal_url' => env('REQUESTOR_PORTAL_URL', 'https://set-requestor-portal-url.invalid'),

    /*
    | Confirmation emails: failed sends are retried by the scheduler, waiting
    | these many minutes after each failed attempt, up to the maximum.
    */

    /*
    | How the confirmation emails are sent:
    |   after_response  right after the HTTP response, in the same PHP process (no worker needed). On a
    |                   Windows PHP server without FastCGI the page waits for the mail server, so the
    |                   Complete button can hang while the mail server is slow.
    |   queue           pushed to the queue and sent by a worker (php artisan queue:work, see
    |                   deploy/windows/install-queue-worker-service.ps1). The page answers at once.
    | Use queue only when the worker service is running and QUEUE_CONNECTION is database.
    */

    'mail_delivery' => env('TICKET_MAIL_DELIVERY', 'after_response'),

    /*
    | Take target: a new ticket should be taken within this many working hours of its request. Working
    | hours run Monday to Friday between the opening and closing times below ("HH:MM", server time).
    */

    'take_target_working_hours' => (int) env('TICKET_TAKE_HOURS', 4),

    'working_day_start' => env('TICKET_DAY_START', '08:00'),

    'working_day_end' => env('TICKET_DAY_END', '17:00'),

    /*
    | Requester chat: a follow-up request may be repeated only after this many minutes while the earlier
    | one is unanswered; a chat message is at most chat_message_max characters.
    */

    'follow_up_cooldown_minutes' => (int) env('TICKET_FOLLOWUP_MINUTES', 5),

    'chat_message_max' => 1000,

    /*
    | Buddy system: the most buddies (helpers beside the lead) a ticket may have. Demoting a replaced lead
    | to a buddy is not counted against it.
    */

    'max_buddies' => 5,

    'mail_max_attempts' => 5,

    'mail_retry_minutes' => [5, 15, 30, 60],

];
