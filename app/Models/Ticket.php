<?php

namespace App\Models;

use App\Services\TicketHandlers;
use App\Services\WorkingCalendar;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The central model: a job request. It owns the IT or Engineering detail row, the timeline
 * (ticket_date_activities), comments, devices and the completion confirmation. The SLA helpers (dueAt,
 * dueAtWithin, isPastDue, clockStartedAt) work on the working-day calendar. Use the timeline
 * activities, not updated_at, to learn when something happened. Soft deleted (deleted_at, deleted_by,
 * delete_reason) tickets drop out of every Eloquent query; raw joins must add whereNull('tickets.deleted_at').
 */
class Ticket extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'tickets';

    protected $fillable = [
        'status_id',
        'priority_id',
        'assigned_user',
        'ticket_number',
        'requester_email',
        'department',
        'status',
    ];

    protected static function booted(): void
    {
        // A ticket that stops being worked on (done, false alarm, reopened, deleted) calls off its open help requests.
        static::updated(function (Ticket $ticket) {
            if ($ticket->wasChanged('status_id') && ! in_array(Status::query()->whereKey($ticket->status_id)->value('label'), TicketHandlers::HELPABLE, true)) {
                app(TicketHandlers::class)->cancelOpenRequests($ticket);
            }
        });

        static::deleted(fn (Ticket $ticket) => app(TicketHandlers::class)->cancelOpenRequests($ticket));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status_id' => 'integer',
            'priority_id' => 'integer',
            'assigned_user' => 'integer',
            'priority_sla' => 'integer',
        ];
    }

    public function ticketStatus(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function priority(): BelongsTo
    {
        return $this->belongsTo(Priority::class, 'priority_id');
    }

    public function handlingDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user');
    }

    public function itDetails(): HasOne
    {
        return $this->hasOne(TicketIT::class, 'ticket_id');
    }

    public function engineeringDetails(): HasOne
    {
        return $this->hasOne(TicketEngineering::class, 'ticket_id');
    }

    public function dateActivities()
    {
        return $this->hasMany(TicketDateActivity::class);
    }

    public function assignedActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Assigned Date'))
            ->with('user');
    }

    public function completedActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Completed Date'))
            ->with('user');
    }

    /**
     * The latest rejection, and only while the ticket is still a false alarm.
     */
    public function confirmations(): HasMany
    {
        return $this->hasMany(TicketConfirmation::class);
    }

    /**
     * The latest completion and how the requester answered it.
     */
    public function confirmation(): HasOne
    {
        return $this->hasOne(TicketConfirmation::class)->latestOfMany();
    }

    public function falseAlarmActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'False Alarm Date'))
            ->whereHas('ticket.ticketStatus', fn ($q) => $q->where('label', 'False Alarm'))
            ->orderByDesc('id')
            ->with('user');
    }

    /**
     * The voiding of a blank job order, and only while the ticket is still void.
     */
    public function voidActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Void Date'))
            ->whereHas('ticket.ticketStatus', fn ($q) => $q->where('label', 'Void'))
            ->orderByDesc('id')
            ->with('user');
    }

    /**
     * The latest reopen, kept as history after the ticket moves on.
     */
    public function reopenedActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Reopened Date'))
            ->orderByDesc('id')
            ->with('user');
    }

    public function requestedActivity()
    {
        return $this->hasOne(TicketDateActivity::class)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Requested Date'))
            ->with('user');
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * The buddy rows (ticket_handlers); the lead is tickets.assigned_user and is not in them.
     */
    public function handlers(): HasMany
    {
        return $this->hasMany(TicketHandler::class);
    }

    public function buddies(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ticket_handlers', 'ticket_id', 'user_id')
            ->withPivot(['added_via', 'added_by', 'help_request_id'])
            ->withTimestamps();
    }

    public function helpRequests(): HasMany
    {
        return $this->hasMany(HelpRequest::class);
    }

    public function openHelpRequest(): HasOne
    {
        return $this->hasOne(HelpRequest::class)->where('status', HelpRequest::OPEN)->latestOfMany();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }

    public function devices()
    {
        return $this->hasMany(Device::class, 'ticket_id');
    }

    /**
     * The newest timeline entry of a category, or null.
     */
    public function latestActivity(string $category): ?TicketDateActivity
    {
        return $this->dateActivities
            ->filter(fn (TicketDateActivity $activity) => $activity->dateCategory?->category === $category)
            ->sortByDesc('id')
            ->first();
    }

    /**
     * The SLA clock starts at the request, or at the latest reopen if later.
     */
    public function clockStartedAt(): ?Carbon
    {
        $requestedAt = $this->dateActivities
            ->first(fn (TicketDateActivity $activity) => $activity->dateCategory?->category === 'Requested Date')
            ?->created_at;
        $reopenedAt = $this->latestActivity('Reopened Date')?->created_at;

        // A blank job order has no clock until it is filled in, and a reopen
        // from before the fill-in does not restart the paper's request time.
        if ($requestedAt === null) {
            return null;
        }

        $filledInAt = $this->latestActivity('Filled In Date')?->created_at;
        if ($reopenedAt !== null && $filledInAt !== null && $reopenedAt->lessThanOrEqualTo($filledInAt)) {
            $reopenedAt = null;
        }

        return $reopenedAt !== null && $reopenedAt->greaterThan($requestedAt) ? $reopenedAt : $requestedAt;
    }

    /**
     * When the ticket was taken: its first Assigned Date activity. A reopen clears the earlier ones, so a
     * ticket that was reopened and taken again counts from the new take. Null while nobody has taken it.
     */
    public function takenAt(): ?Carbon
    {
        return $this->dateActivities
            ->filter(fn (TicketDateActivity $activity) => $activity->dateCategory?->category === 'Assigned Date')
            ->sortBy('id')
            ->first()?->created_at;
    }

    /**
     * Where the resolve clock starts: the take. A ticket that has no Assigned Date entry but is no longer
     * Open (older data) falls back to its clock start; an Open ticket has no resolve clock yet.
     */
    public function resolveStartedAt(): ?Carbon
    {
        $taken = $this->takenAt();

        if ($taken !== null) {
            return $taken;
        }

        return $this->statusLabel() === 'Open' ? null : $this->clockStartedAt();
    }

    /**
     * The expected resolve date: the due date once taken, before that the SLA counted from the clock start
     * (what the printed job order shows for a ticket nobody has taken yet).
     */
    public function expectedDueAt(): ?Carbon
    {
        $slaDays = (int) $this->priority->sla_days;
        $start = $this->clockStartedAt();

        return $this->dueAtWithin($slaDays)
            ?? ($start !== null && $slaDays > 0 ? app(WorkingCalendar::class)->dueAt($start, $slaDays) : null);
    }

    /**
     * The periods the ticket spent on hold: each "On Hold Date" up to the next "Resumed Date" (null end
     * while it is still on hold).
     *
     * @return list<array{0: Carbon, 1: ?Carbon}>
     */
    public function holdPeriods(): array
    {
        $activities = $this->dateActivities->sortBy('id')->values();
        $periods = [];

        foreach ($activities as $hold) {
            if ($hold->dateCategory?->category !== 'On Hold Date') {
                continue;
            }

            $next = $activities->first(fn (TicketDateActivity $activity) => $activity->id > $hold->id
                && in_array($activity->dateCategory?->category, ['On Hold Date', 'Resumed Date'], true));

            if ($next === null) {
                $periods[] = [$hold->created_at, null];
            } elseif ($next->dateCategory?->category === 'Resumed Date') {
                $periods[] = [$hold->created_at, $next->created_at];
            }
        }

        return $periods;
    }

    /**
     * Working days (Monday to Friday), matching tickets:promote-overdue: a ticket is due at the start
     * of the day sla_days working days after it was taken, plus the working days spent on hold.
     */
    public function dueAt(): ?Carbon
    {
        return $this->dueAtWithin((int) $this->priority->sla_days);
    }

    /**
     * The due moment for a given number of SLA days, for callers that already have the priority's days.
     */
    public function dueAtWithin(int $slaDays): ?Carbon
    {
        $start = $this->resolveStartedAt();

        if ($start === null || $slaDays <= 0) {
            return null;
        }

        // Time on hold (Pending, waiting for parts) is given back in whole working days.
        return app(WorkingCalendar::class)->dueAt($start, $slaDays + $this->heldWorkingDays());
    }

    /**
     * The working days (Monday to Friday) the ticket has spent on hold since its clock started. Each
     * "On Hold Date" is paired with the next "Resumed Date", or with now while the ticket is still
     * Pending; the days counted are d with hold day <= d < resume day, so a hold and resume on the
     * same day count 0.
     */
    public function heldWorkingDays(): int
    {
        $start = $this->clockStartedAt();

        if ($start === null) {
            return 0;
        }

        $calendar = app(WorkingCalendar::class);
        $days = 0;

        foreach ($this->holdPeriods() as [$heldAt, $resumedAt]) {
            $end = $resumedAt ?? ($this->statusLabel() === 'Pending' ? now() : null);

            if ($heldAt->lt($start) || $end === null) {
                continue;
            }

            for ($day = $heldAt->copy()->startOfDay(); $day->lt($end->copy()->startOfDay()); $day->addDay()) {
                if ($calendar->isWorkingDay($day)) {
                    $days++;
                }
            }
        }

        return $days;
    }

    /**
     * The status label: from the loaded relation, or the "status" alias the list query selects.
     */
    public function statusLabel(): ?string
    {
        if ($this->relationLoaded('ticketStatus')) {
            return $this->ticketStatus?->label;
        }

        $alias = $this->attributes['status'] ?? null;

        return is_string($alias) && ! is_numeric($alias) ? $alias : $this->ticketStatus?->label;
    }

    /**
     * Whether a ticket in this status counts as overdue now (late to resolve): the Overdue status
     * itself, or an In-progress ticket whose resolve due moment has passed. Open (it only has the take
     * timer), finished, rejected, on-hold, blank and void tickets never are.
     */
    public static function isPastDue(string $statusLabel, ?Carbon $dueAt): bool
    {
        return match ($statusLabel) {
            'Overdue' => true,
            'In-progress' => $dueAt !== null && now()->greaterThanOrEqualTo($dueAt),
            default => false,
        };
    }
}
