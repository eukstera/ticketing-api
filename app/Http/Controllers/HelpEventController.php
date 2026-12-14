<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewTicketsRequest;
use App\Models\HelpEvent;
use App\Models\HelpRequest;
use App\Traits\ApiResponseTrait;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cheap read-only feed of the help alarm, built like FollowUpFeedController: events after an id cursor,
 * oldest first, 20 at a time; a first call without after_id only answers latest_id. The server decides who
 * gets what: a help request rings the active staff of the ticket's department except the lead, the buddies
 * and the requester, only while it is still open; "added as helper" rings the added person; "help accepted"
 * tells the lead quietly (alarm false). Events of deleted tickets never show.
 */
class HelpEventController extends Controller
{
    use ApiResponseTrait;

    private const LIMIT = 20;

    public function index(NewTicketsRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $request->has('after_id') || $request->input('after_id') === null) {
            try {
                return $this->respond([], (int) $this->visible($user)->max('help_events.id'), false);
            } catch (Throwable $e) {
                report($e);

                return $this->error('The help feed is unavailable.', 503);
            }
        }

        $afterId = $request->integer('after_id');

        try {
            $rows = $this->visible($user)
                ->where('help_events.id', '>', $afterId)
                ->leftJoin('users as actor', 'actor.id', 'help_events.actor_id')
                ->orderBy('help_events.id')
                ->select(
                    'help_events.id',
                    'help_events.type',
                    'help_events.ticket_id',
                    'tickets.ticket_number',
                    'actor.first_name as actor_first_name',
                    'actor.last_name as actor_last_name',
                    'help_events.note',
                    'help_events.help_request_id',
                    'help_events.created_at',
                )
                ->limit(self::LIMIT + 1)
                ->get();

            $hasMore = $rows->count() > self::LIMIT;
            $items = $rows->take(self::LIMIT)->map(fn ($row) => [
                'id' => (int) $row->id,
                'type' => $row->type,
                'alarm' => $row->type !== HelpEvent::ACCEPTED,
                'ticket_id' => (int) $row->ticket_id,
                'ticket_number' => $row->ticket_number,
                'actor_name' => $row->actor_first_name !== null ? trim($row->actor_first_name.' '.$row->actor_last_name) : null,
                'note' => $row->note,
                'help_request_id' => $row->help_request_id !== null ? (int) $row->help_request_id : null,
                'created_at' => $row->created_at !== null ? Carbon::parse($row->created_at)->toIso8601String() : null,
            ])->values()->all();
        } catch (Throwable $e) {
            // The alarm only polls: a failure is logged and the poll answers "nothing new" instead of an error page.
            report($e);

            return $this->respond([], $afterId, false);
        }

        return $this->respond($items, $items === [] ? $afterId : (int) end($items)['id'], $hasMore);
    }

    /**
     * The events this user is told about.
     */
    private function visible($user): Builder
    {
        return DB::table('help_events')
            ->join('tickets', 'tickets.id', 'help_events.ticket_id')
            ->whereNull('tickets.deleted_at')
            ->where(function (Builder $q) use ($user) {
                $q->where(function (Builder $w) use ($user) {
                    $w->where('help_events.type', HelpEvent::REQUESTED)
                        ->where('help_events.department_id', $user->department_id)
                        ->where('help_events.actor_id', '!=', $user->id)
                        ->whereExists(fn (Builder $r) => $r->selectRaw('1')->from('help_requests')
                            ->whereColumn('help_requests.id', 'help_events.help_request_id')->where('help_requests.status', HelpRequest::OPEN))
                        ->where(fn (Builder $l) => $l->whereNull('tickets.assigned_user')->orWhere('tickets.assigned_user', '!=', $user->id))
                        ->whereNotExists(fn (Builder $h) => $h->selectRaw('1')->from('ticket_handlers')
                            ->whereColumn('ticket_handlers.ticket_id', 'tickets.id')->where('ticket_handlers.user_id', $user->id));
                })->orWhere(fn (Builder $w) => $w->whereIn('help_events.type', [HelpEvent::ADDED, HelpEvent::ACCEPTED])
                    ->where('help_events.target_user_id', $user->id));
            });
    }

    /**
     * @param  list<array<string, mixed>>  $events
     */
    private function respond(array $events, int $latestId, bool $hasMore): JsonResponse
    {
        return $this->success('Help events retrieved', [
            'result' => ['events' => $events, 'latest_id' => $latestId, 'has_more' => $hasMore],
        ]);
    }
}
