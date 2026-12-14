<?php

namespace App\Http\Controllers;

use App\Http\Requests\NewTicketsRequest;
use App\Models\Status;
use App\Services\TicketChat;
use App\Traits\ApiResponseTrait;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cheap read-only feed for the follow-up alarm, built like NewTicketController: requester messages after an
 * id cursor. A staff member is told about the messages of tickets assigned to them, or, while nobody is
 * assigned, of tickets of their own department. Deleted tickets and closed chats never show; a Section
 * Secretary, who cannot reply, gets an empty feed. is_follow_up tells the alarm rows from quiet notices.
 */
class FollowUpFeedController extends Controller
{
    use ApiResponseTrait;

    private const LIMIT = 20;

    public function index(NewTicketsRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isEncoder()) {
            return $this->respond([], (int) $request->integer('after_id'), false);
        }

        if (! $request->has('after_id') || $request->input('after_id') === null) {
            try {
                return $this->respond([], (int) $this->visible($user)->max('ticket_messages.id'), false);
            } catch (Throwable $e) {
                report($e);

                return $this->error('The follow-up feed is unavailable.', 503);
            }
        }

        $afterId = $request->integer('after_id');

        try {
            $rows = $this->visible($user)
                ->where('ticket_messages.id', '>', $afterId)
                ->join('priority', 'priority.id', 'tickets.priority_id')
                ->leftJoin('users as assignee', 'assignee.id', 'tickets.assigned_user')
                ->orderBy('ticket_messages.id')
                ->select(
                    'ticket_messages.id',
                    'ticket_messages.ticket_id',
                    'tickets.ticket_number',
                    'tickets.department as department_id',
                    'tickets.priority_id',
                    'priority.level as priority',
                    'ticket_messages.sender_name as requester',
                    'ticket_messages.body',
                    'ticket_messages.is_follow_up',
                    'tickets.assigned_user',
                    'assignee.first_name as assignee_first_name',
                    'assignee.last_name as assignee_last_name',
                    'ticket_messages.created_at',
                )
                ->limit(self::LIMIT + 1)
                ->get();

            $hasMore = $rows->count() > self::LIMIT;
            $items = $rows->take(self::LIMIT)->map(fn ($row) => $this->present($row))->values()->all();
        } catch (Throwable $e) {
            // The alarm only polls: a failure is logged and the poll answers "nothing new" instead of an error page.
            report($e);

            return $this->respond([], $afterId, false);
        }

        return $this->respond($items, $items === [] ? $afterId : (int) end($items)['id'], $hasMore);
    }

    /**
     * Requester messages the user is told about: their tickets, or unassigned tickets of their department.
     */
    private function visible($user): Builder
    {
        $closed = Status::whereIn('label', TicketChat::CLOSED_STATUSES)->pluck('id')->all();

        return DB::table('ticket_messages')
            ->join('tickets', 'tickets.id', 'ticket_messages.ticket_id')
            ->whereNull('tickets.deleted_at')
            ->where('ticket_messages.sender', 'requester')
            ->whereNotIn('tickets.status_id', $closed)
            ->where(function (Builder $q) use ($user) {
                $q->where('tickets.assigned_user', $user->id)
                    ->orWhereExists(fn (Builder $h) => $h->selectRaw('1')->from('ticket_handlers')
                        ->whereColumn('ticket_handlers.ticket_id', 'tickets.id')->where('ticket_handlers.user_id', $user->id))
                    ->when($user->department_id !== null, fn (Builder $w) => $w->orWhere(fn (Builder $u) => $u
                        ->whereNull('tickets.assigned_user')
                        ->where('tickets.department', $user->department_id)));
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'ticket_id' => (int) $row->ticket_id,
            'ticket_number' => $row->ticket_number,
            'department_id' => (int) $row->department_id,
            'priority_id' => (int) $row->priority_id,
            'priority' => $row->priority,
            'requester' => $row->requester,
            'body' => $row->body,
            'is_follow_up' => (bool) $row->is_follow_up,
            'assigned_user' => $row->assigned_user !== null ? (int) $row->assigned_user : null,
            'assigned_name' => $row->assigned_user !== null ? trim($row->assignee_first_name.' '.$row->assignee_last_name) : null,
            'created_at' => $row->created_at !== null ? Carbon::parse($row->created_at)->toIso8601String() : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $followUps
     */
    private function respond(array $followUps, int $latestId, bool $hasMore): JsonResponse
    {
        return $this->success('Follow-ups retrieved', [
            'result' => ['follow_ups' => $followUps, 'latest_id' => $latestId, 'has_more' => $hasMore],
        ]);
    }
}
