<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignTicketRequest;
use App\Http\Requests\CompleteTicketRequest;
use App\Http\Requests\DashboardRequest;
use App\Http\Requests\ListPriorityRequest;
use App\Http\Requests\SaveRequestTicketITRequest;
use App\Http\Requests\TicketListRequest;
use App\Http\Resources\PriorityResource;
use App\Http\Resources\TicketDetailResource;
use App\Models\DateCategory;
use App\Models\Department;
use App\Models\Device;
use App\Models\NatureOfWork;
use App\Models\Priority;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketEngineering;
use App\Models\TicketHandler;
use App\Models\TicketIT;
use App\Models\TypeOfConcern;
use App\Models\User;
use App\Services\CompletionConfirmationService;
use App\Services\ConfirmationException;
use App\Services\HandlerException;
use App\Services\TicketChat;
use App\Services\TicketHandlers;
use App\Services\TicketListQuery;
use App\Services\TicketNumberGenerator;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * The main ticket controller: creating tickets (public IT and Engineering forms, and the staff
 * "request ticket" form), the department and personal lists, ticket detail, assigning or taking a
 * ticket, completing it, the dashboard numbers and the priority list. Ticket numbers come from
 * TicketNumberGenerator inside the same transaction as the insert. The other ticket actions (false
 * alarm, reopen, blank job orders, confirmation) have their own single-action controllers.
 */
class TicketingController extends Controller
{
    use ApiResponseTrait;

    /**
     * POST /api/saveTicketIT (public). Saves an IT job request from the requestor form: validates, then in
     * one transaction takes the next ticket number, creates the ticket (Open), its IT detail and devices,
     * and the Requested timeline entry. Returns 201 with the ticket.
     */
    public function saveTicketIT(Request $request, TicketNumberGenerator $ticketNumberGenerator)
    {
        $this->normalizeRequesterEmail($request);

        $validator = Validator::make($request->all(), [
            'service_department' => 'required|integer|exists:departments,id',
            'area_supervisor' => 'required',
            'type_of_concern' => 'required',
            'devices' => 'nullable|array|required_if:type_of_concern,Hardware',
            'devices.*.type' => 'required|string',
            'devices.*.quantity' => 'required|integer|min:1',
            'name_of_area' => 'required',
            'remarks' => 'required',
            'priority' => 'required|integer|exists:priority,id',
            'requestor' => 'required',
            'requestor_meta' => 'nullable|array',
            'requestor_meta.id' => 'nullable',
            'requestor_email' => 'nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors());
        }

        $ticket = DB::transaction(function () use ($request, $ticketNumberGenerator) {
            $ticket = $this->createItTicket($request, $ticketNumberGenerator, 1); // Open

            TicketDateActivity::create([
                'ticket_id' => $ticket->id,
                'date_category_id' => 1, // Requested Date
                'requestor' => $request->requestor,
                'requestorId' => $request->input('requestor_meta.id'),
            ]);

            return $ticket;
        });

        return $this->success('Ticket saved', ['result' => ['ticket' => $ticket]], 201);
    }

    // for saving of sir Leandro
    /**
     * POST /api/saveRequestTicketIT (signed in). Staff create an IT ticket that is already assigned:
     * status In-progress with Requested and Assigned timeline entries.
     */
    public function saveRequestTicketIT(SaveRequestTicketITRequest $request, TicketNumberGenerator $ticketNumberGenerator)
    {
        $ticket = DB::transaction(function () use ($request, $ticketNumberGenerator) {
            $ticket = $this->createItTicket($request, $ticketNumberGenerator, 2, $request->assigned_user); // In-progress

            TicketDateActivity::create([
                'ticket_id' => $ticket->id,
                'date_category_id' => 1, // Requested Date
                'user_id' => $request->user()->id, // Sir Drew for direct management of tech suport
                'requestor' => $request->requestor,
            ]);

            // Assigned to
            TicketDateActivity::create([
                'ticket_id' => $ticket->id,
                'date_category_id' => 2, // Assigned Date
                'user_id' => $request->assigned_user,
                'requestor' => null,
            ]);

            app(TicketHandlers::class)->addInitialBuddies($ticket, $request->input('buddy_ids') ?? [], $request->user());

            return $ticket;
        });

        return $this->success('Ticket saved', ['result' => ['ticket' => app(TicketHandlers::class)->decorate($ticket)]], 201);
    }

    /**
     * Creates the ticket, its IT detail row and devices. Must run inside the
     * caller's transaction so the ticket number lock covers the insert.
     */
    private function createItTicket(Request $request, TicketNumberGenerator $ticketNumberGenerator, int $statusId, ?int $assignedUser = null): Ticket
    {
        $ticket = Ticket::create([
            'status_id' => $statusId,
            'priority_id' => $request->priority,
            'assigned_user' => $assignedUser,
            'ticket_number' => $ticketNumberGenerator->generate($request->service_department),
            'requester_email' => $request->input('requestor_email'),
            'department' => $request->service_department,
        ]);

        $typeOfConcern = TypeOfConcern::firstOrCreate([
            'label' => $request->type_of_concern,
        ]);

        TicketIT::create([
            'ticket_id' => $ticket->id,
            'type_of_concern' => $typeOfConcern->id,
            'name_of_area' => $request->name_of_area,
            'remarks' => $request->remarks,
            'area_supervisor' => $request->area_supervisor,
        ]);

        $devices = array_map(fn ($device) => [
            'ticket_id' => $ticket->id,
            'device' => $device['type'],
            'qty' => $device['quantity'],
            'created_at' => now(),
            'updated_at' => now(),
        ], $request->input('devices') ?? []);

        if ($devices !== []) {
            Device::insert($devices);
        }

        return $ticket;
    }

    /**
     * POST /api/saveTicketEngineering (public). Saves an Engineering job request: nature of work (a free
     * "Others" text is required for Others), scope, area and priority. Same transaction and numbering as
     * the IT form.
     */
    public function saveTicketEngineering(Request $request, TicketNumberGenerator $ticketNumberGenerator)
    {
        $this->normalizeRequesterEmail($request);

        $validator = Validator::make($request->all(), [
            'service_department' => 'required|integer|exists:departments,id',
            'area_supervisor' => 'nullable',
            'nature_of_work' => 'required',
            'scope_of_work' => 'required', // Remarks
            'other_nature_of_work' => 'required_if:nature_of_work,Others',
            'name_of_area' => 'required',
            'priority' => 'required|integer|exists:priority,id',
            'requestor' => 'required',
            'requestor_meta' => 'nullable|array',
            'requestor_meta.id' => 'nullable',
            'requestor_email' => 'nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors());
        }

        $ticket = DB::transaction(function () use ($request, $ticketNumberGenerator) {
            $ticket = Ticket::create([
                'status_id' => 1, // Open
                'priority_id' => $request->priority,
                'ticket_number' => $ticketNumberGenerator->generate($request->service_department),
                'requester_email' => $request->input('requestor_email'),
                'department' => $request->service_department,
            ]);

            $natureOfWork = NatureOfWork::firstOrCreate([
                'label' => $request->nature_of_work,
            ]);

            TicketEngineering::create([
                'ticket_id' => $ticket->id,
                'nature_of_work' => $natureOfWork->id,
                'scope_of_work' => $request->scope_of_work, // remarks
                'other_nature_of_work' => $request->other_nature_of_work,
                'name_of_area' => $request->name_of_area,
                'area_supervisor' => $request->area_supervisor,
            ]);

            TicketDateActivity::create([
                'ticket_id' => $ticket->id,
                'date_category_id' => 1, // Requested Date
                'requestor' => $request->requestor,
                'requestorId' => $request->input('requestor_meta.id'),
            ]);

            return $ticket;
        });

        return $this->success('Ticket saved', ['result' => ['ticket' => $ticket]], 201);
    }

    /**
     * Trims and lowercases the optional requester email; an empty value becomes null.
     */
    private function normalizeRequesterEmail(Request $request): void
    {
        $email = $request->input('requestor_email');

        if (is_string($email)) {
            $email = mb_strtolower(trim($email));
            $request->merge(['requestor_email' => $email === '' ? null : $email]);
        }
    }

    /**
     * GET /api/overdueTickets. Counts the Overdue tickets of the caller's department. The Overdue status
     * itself is set by tickets:promote-overdue.
     */
    public function overdueTickets(Request $request)
    {
        $overdue = Ticket::where('department', $request->user()->department_id)
            ->whereHas('ticketStatus', fn ($query) => $query->where('label', 'Overdue'))
            ->count();

        return response()->json([
            'ticket' => $overdue,
        ]);
    }

    /**
     * GET /api/getDepartmentTickets. All tickets of the caller's department, filtered, sorted and paged by
     * TicketListQuery.
     */
    public function getDepartmentTickets(TicketListRequest $request, TicketListQuery $ticketList)
    {
        $result = $ticketList->run($request, $request->user()->department_id);

        return $this->success('Department tickets retreived', ['result' => $result]);
    }

    /**
     * GET /api/getMyTickets. The same list, limited to the tickets assigned to the caller.
     */
    public function getMyTickets(TicketListRequest $request, TicketListQuery $ticketList)
    {
        $result = $ticketList->run($request, $request->user()->department_id, $request->user()->id);

        return $this->success('My tickets retreived', ['result' => $result]);
    }

    /**
     * GET /api/getTicketRequests (public). The tickets a requestor filed, found by requestorId; the id is
     * required so anonymous tickets (null id) never match.
     */
    public function getTicketRequests(Request $request)
    {
        // Required: a missing id must never match the NULL requestorId of anonymous tickets.
        $validator = Validator::make($request->all(), [
            'requestorId' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors());
        }

        $baseQuery = Ticket::select(
            'tickets.id as id',
            'ticket_number',
            'name_of_area',
            'area_supervisor',
            'status.label as status',
            'priority.level as priority',
            'priority.SLA as priority_sla',
            'departments.department'
        )
            ->join('priority', function ($join) {
                $join->on('priority.id', 'tickets.priority_id');
            })
            ->join('status', function ($join) {
                $join->on('status.id', 'tickets.status_id');
            })
            ->join('departments', function ($join) {
                $join->on('departments.id', 'tickets.department');
            })
            ->leftJoin('users', function ($join) {
                $join->on('users.id', 'tickets.assigned_user');
            })
            ->leftJoin('ticket_date_activities', function ($join) {
                $join->on('ticket_date_activities.ticket_id', 'tickets.id');
            })
            ->where('requestorId', $request->requestorId)
            ->when($request->filled('status'), function ($q) use ($request) {
                $q->where('status.label', $request->status);
            })
            ->when($request->filled('priority'), function ($q) use ($request) {
                $q->where('priority.level', $request->priority);
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;
                $q->where(function ($sub) use ($search) {
                    $sub->where('ticket_number', 'like', "%{$search}%")
                        ->orWhere('name_of_area', 'like', "%{$search}%");
                });
            })
            ->with(['dateActivities.dateCategory', 'dateActivities.user', 'requestedActivity', 'assignedActivity', 'completedActivity', 'devices'])
            ->withCount('comments')
            ->orderBy('tickets.created_at', 'desc');

        $ticketsIT =
        (clone $baseQuery)->join('tickets_it', function ($join) {
            $join->on('tickets.id', 'tickets_it.ticket_id');
        })
            ->join('type_of_concern', function ($join) {
                $join->on('type_of_concern.id', 'tickets_it.type_of_concern');
            })
            ->where('tickets.department', 1)
            ->addSelect(
                'type_of_concern.label as type_of_concern',
                'type_of_tech_support',
                'tickets_it.remarks'
            )
            ->groupBy('tickets_it.id')
            ->get();

        $ticketsEngineering =
        (clone $baseQuery)->join('tickets_engineering', function ($join) {
            $join->on('tickets.id', 'tickets_engineering.ticket_id');
        })
            ->join('nature_of_work', function ($join) {
                $join->on('nature_of_work.id', 'tickets_engineering.nature_of_work');
            })
            ->where('tickets.department', 2)
            ->addSelect(
                'scope_of_work',
                DB::raw("CASE WHEN nature_of_work.label = 'Others' THEN other_nature_of_work ELSE nature_of_work.label END as nature_of_work")
            )
            ->groupBy('tickets_engineering.id')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Ticket requests retreived successfully',
            'result' => [
                'ticketsIT' => $ticketsIT,
                'ticketsEngineering' => $ticketsEngineering,
            ],
        ], 200);
    }

    /**
     * GET /api/tickets/{ticket}. The full ticket detail (details, devices, timeline, comments,
     * confirmation, survey and mail log) after the "view" policy check.
     */
    public function show(Ticket $ticket)
    {
        Gate::authorize('view', $ticket);

        $ticket->load(TicketDetailResource::RELATIONS);

        return $this->success('Ticket retrieved', ['result' => ['ticket' => new TicketDetailResource($ticket)]]);
    }

    /**
     * POST /api/tickets/{ticket}/assign. Assign or take a ticket. Who may do it is checked in
     * AssignTicketRequest. Locks the row so that when two people take the same ticket the first wins; only
     * an admin may reassign a taken ticket. Completed, False Alarm, Blank, Void, Pending (on hold) and Pending Confirmation
     * tickets answer 409.
     */
    public function assignTicket(AssignTicketRequest $request, Ticket $ticket)
    {
        // Authorization (heads assign, others only take) lives in AssignTicketRequest.
        if ($ticket->ticketStatus->label === 'Completed') {
            return $this->error('A completed ticket cannot be assigned.', 409);
        }

        if ($ticket->ticketStatus->label === 'False Alarm') {
            return $this->error('A false-alarm ticket cannot be assigned.', 409);
        }

        if (in_array($ticket->ticketStatus->label, ['Blank', 'Void'], true)) {
            return $this->error('A blank or void job order cannot be assigned. Fill it in first.', 409);
        }

        if ($ticket->ticketStatus->label === 'Pending Confirmation') {
            return $this->error("A ticket waiting for the requester's confirmation cannot be reassigned.", 409);
        }

        if ($ticket->ticketStatus->label === 'Pending') {
            return $this->error('A ticket on hold cannot be assigned. Resume it first, or change the assigned personnel.', 409);
        }

        $handlers = app(TicketHandlers::class);

        try {
            $taken = DB::transaction(function () use ($request, $ticket, $handlers) {
                $userId = $request->validated('user_id');

                // Two people taking the same ticket at once: the first one wins.
                $locked = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

                if ($locked->assigned_user !== null && ! Gate::allows('admin')) {
                    return false;
                }

                // One Assigned activity per ticket: reassigning updates it.
                TicketDateActivity::updateOrCreate(
                    [
                        'ticket_id' => $ticket->id,
                        'date_category_id' => DateCategory::where('category', 'Assigned Date')->value('id'),
                    ],
                    ['user_id' => $userId, 'status' => 1]
                );

                $ticket->update([
                    'status_id' => Status::where('label', 'In-progress')->value('id'),
                    'assigned_user' => $userId,
                ]);

                // The new lead stops being a buddy; the helpers picked now join; the replaced lead stays as a buddy.
                $handlers->demoteLead($ticket, null, (int) $userId);

                $handlers->addInitialBuddies($ticket, $request->validated('buddy_ids') ?? [], $request->user());

                $handlers->demoteLead($ticket, $locked->assigned_user !== null ? (int) $locked->assigned_user : null, (int) $userId, $request->user());

                return true;
            });
        } catch (HandlerException $e) {
            return $this->error($e->getMessage(), $e->status, $e->field !== null ? [$e->field => [$e->getMessage()]] : null);
        }

        if (! $taken) {
            return $this->error('This ticket has already been taken.', 409);
        }

        return $this->success('Ticket assigned successfully', ['result' => ['ticket' => $handlers->decorate($ticket->fresh())]]);
    }

    /**
     * POST /api/tickets/{ticket}/complete. The assignee completes the ticket with notes. The ticket
     * becomes Pending Confirmation and the requester gets an email link, sent after the response by
     * SendTicketMail. Not Completed yet: the requester confirms, reports it as not fixed, or it
     * auto-closes.
     */
    public function markAsComplete(CompleteTicketRequest $request, Ticket $ticket, CompletionConfirmationService $confirmations)
    {
        Gate::authorize('complete', $ticket);

        try {
            [$confirmation, $mailLog, $token] = $confirmations->complete($ticket, $request->user(), $request->validated('notes'));
        } catch (ConfirmationException $e) {
            return $this->error($e->getMessage(), $e->status);
        }

        $confirmations->dispatchMail($mailLog, $token);

        return $this->success("Ticket completed and sent for the requester's confirmation", [
            'result' => [
                'ticket' => $ticket->fresh(),
                'confirmation' => [
                    'state' => $confirmation->state,
                    'completed_at' => $confirmation->completed_at->toIso8601String(),
                    'auto_close_at' => $confirmation->expires_at->toIso8601String(),
                    'requester_email' => $confirmation->requester_email,
                    'mail' => ['status' => $mailLog === null ? 'none' : 'pending'],
                ],
            ],
        ]);
    }

    /**
     * GET /api/dashboard. For the caller's department and one month (default: this month): the overview
     * status counts, the count per priority, today's total and completed share, and the top performers.
     */
    public function getDashboardStats(DashboardRequest $request)
    {
        $department = $request->user()->department_id;

        $month = $request->validated('date'); // 'YYYY-MM'

        $anchor = $month ? Carbon::createFromFormat('!Y-m', $month) : Carbon::now();
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();

        $base = Ticket::join('status', 'status.id', 'tickets.status_id')
            ->join('priority', 'priority.id', 'tickets.priority_id')
            ->where('tickets.department', $department)
            ->whereBetween('tickets.created_at', [$start, $end]);

        $statusCounts = (clone $base)
            ->when($request->validated('priority'), function ($q, $priority) {
                // Accepts a priority id or a level name.
                $q->where(function ($sub) use ($priority) {
                    $sub->where('priority.level', $priority)
                        ->orWhere('priority.id', ctype_digit($priority) ? (int) $priority : 0);
                });
            })
            ->selectRaw('status.label as label, COUNT(*) as total')
            ->groupBy('status.label')
            ->pluck('total', 'label');

        $overview = [
            'open' => (int) ($statusCounts['Open'] ?? 0),
            'in_progress' => (int) ($statusCounts['In-progress'] ?? 0),
            'completed' => (int) ($statusCounts['Completed'] ?? 0),
            'overdue' => (int) ($statusCounts['Overdue'] ?? 0),
            'false_alarm' => (int) ($statusCounts['False Alarm'] ?? 0),
            'pending_confirmation' => (int) ($statusCounts['Pending Confirmation'] ?? 0),
            'pending' => (int) ($statusCounts['Pending'] ?? 0),
            'follow_ups' => (int) DB::table('ticket_messages')
                ->join('tickets', 'tickets.id', 'ticket_messages.ticket_id')
                ->whereNull('tickets.deleted_at')
                ->where('tickets.department', $department)
                ->whereNotIn('tickets.status_id', Status::whereIn('label', TicketChat::CLOSED_STATUSES)->pluck('id')->all())
                ->where('ticket_messages.is_follow_up', true)
                ->whereNull('ticket_messages.answered_at')
                ->count(),
            'blank' => (int) ($statusCounts['Blank'] ?? 0),
            'void' => (int) ($statusCounts['Void'] ?? 0),
        ];

        // The breakdown ignores the priority filter, so it always shows all
        // priorities for the department.
        $priorityCounts = (clone $base)
            ->selectRaw('priority.id as priority_id, COUNT(*) as total')
            ->groupBy('priority.id')
            ->pluck('total', 'priority_id');

        $priorityStats = Priority::where('department_id', $department)
            ->where('status', true)
            ->get()
            ->map(fn ($priority) => [
                'priority_id' => $priority->id,
                'level' => $priority->level,
                'count' => (int) ($priorityCounts[$priority->id] ?? 0),
            ])
            ->values();

        $today = Carbon::today();

        $todayBase = Ticket::join('status', 'status.id', 'tickets.status_id')
            ->where('tickets.department', $department)
            ->whereDate('tickets.created_at', $today)
            ->whereNotIn('status.label', ['False Alarm', 'Blank', 'Void']);

        $todayTotal = (clone $todayBase)->count();
        $todayCompleted = (clone $todayBase)->where('status.label', 'Completed')->count();
        $todayPercent = $todayTotal > 0 ? (int) round(($todayCompleted / $todayTotal) * 100) : 0;

        // A ticket credits the person who completed it and every current buddy of it, once per person.
        $completedPairs = TicketDateActivity::join('date_categories', 'date_categories.id', 'ticket_date_activities.date_category_id')
            ->join('tickets', 'tickets.id', 'ticket_date_activities.ticket_id')
            ->where('tickets.department', $department)
            ->whereNull('tickets.deleted_at')
            ->where('date_categories.category', 'Completed Date')
            ->whereBetween('ticket_date_activities.created_at', [$start, $end])
            ->select('ticket_date_activities.ticket_id', 'ticket_date_activities.user_id')
            ->distinct()
            ->get()
            ->map(fn ($row) => [(int) $row->ticket_id, (int) $row->user_id]);

        $completedCredit = $completedPairs
            ->merge(TicketHandler::query()
                ->whereIn('ticket_id', $completedPairs->pluck(0)->unique()->values())
                ->get(['ticket_id', 'user_id'])
                ->map(fn ($row) => [(int) $row->ticket_id, (int) $row->user_id]))
            ->unique(fn (array $pair) => $pair[0].':'.$pair[1])
            ->countBy(fn (array $pair) => $pair[1])
            ->sortKeys()
            ->sortDesc()
            ->take(5);

        $names = User::query()->whereIn('id', $completedCredit->keys())->get(['id', 'first_name', 'last_name'])->keyBy('id');

        $inProgressStatusId = Status::where('label', 'In-progress')->value('id');
        $inProgressCounts = Ticket::query()
            ->where('department', $department)
            ->where('status_id', $inProgressStatusId)
            ->whereNotNull('assigned_user')
            ->get(['id', 'assigned_user'])
            ->map(fn (Ticket $ticket) => [(int) $ticket->id, (int) $ticket->assigned_user])
            ->merge(TicketHandler::query()
                ->whereIn('ticket_id', Ticket::query()->where('department', $department)->where('status_id', $inProgressStatusId)->select('id'))
                ->get(['ticket_id', 'user_id'])
                ->map(fn ($row) => [(int) $row->ticket_id, (int) $row->user_id]))
            ->unique(fn (array $pair) => $pair[0].':'.$pair[1])
            ->countBy(fn (array $pair) => $pair[1]);

        $topPerformers = $completedCredit->keys()
            ->filter(fn ($userId) => $names->has($userId))
            ->values()
            ->map(fn ($userId, $index) => [
                'rank' => $index + 1,
                'user_id' => (int) $userId,
                'name' => trim($names[$userId]->first_name.' '.$names[$userId]->last_name),
                'in_progress' => (int) ($inProgressCounts[$userId] ?? 0),
                'completed' => (int) $completedCredit[$userId],
            ]);

        return $this->success('Dashboard stats retrieved', [
            'result' => [
                'overview' => $overview,
                'priority_stats' => $priorityStats,
                'todays_ticket' => [
                    'total' => $todayTotal,
                    'completed' => $todayCompleted,
                    'percent_completed' => $todayPercent,
                ],
                'top_performers' => $topPerformers,
            ],
        ]);
    }

    /**
     * GET /api/priority. The priorities of a department, for the ticket forms.
     */
    public function getPriority(ListPriorityRequest $request)
    {
        $priorities = Priority::where('department_id', $request->validated('department_id') ?? $request->user()->department_id)
            ->where('status', true)
            ->orderBy('id')
            ->get();

        return $this->success('Priorities retrieved successfully', [
            'result' => ['priorities' => PriorityResource::collection($priorities)->resolve()],
        ]);
    }
}
