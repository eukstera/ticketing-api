<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeleteTicketRequest;
use App\Http\Requests\ListDeletedTicketsRequest;
use App\Models\Ticket;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Soft delete of tickets, for Section Heads only (the can:admin route middleware): destroy() hides a
 * ticket in any status and records who and why, restore() brings it back, index() lists the deleted
 * ones. The row stays, so the foreign keys that point at it stay valid and its number stays reserved.
 */
class DeletedTicketController extends Controller
{
    use ApiResponseTrait;

    /**
     * DELETE /api/tickets/{ticket}. An already deleted ticket no longer resolves, so it answers 404.
     */
    public function destroy(DeleteTicketRequest $request, Ticket $ticket): JsonResponse
    {
        $reason = $request->filled('reason') ? trim($request->validated('reason')) : null;

        DB::transaction(function () use ($request, $ticket, $reason) {
            $ticket->forceFill([
                'deleted_by' => $request->user()->id,
                'delete_reason' => $reason === '' ? null : $reason,
            ])->save();
            $ticket->delete();
        });

        return $this->success('Ticket deleted', ['result' => (object) []]);
    }

    /**
     * POST /api/tickets/{id}/restore. 404 when the ticket does not exist or is not deleted.
     */
    public function restore(int $id): JsonResponse
    {
        $ticket = Ticket::onlyTrashed()->findOrFail($id);

        $ticket->restore();
        $ticket->forceFill(['deleted_by' => null, 'delete_reason' => null])->save();

        return $this->success('Ticket restored', ['result' => (object) []]);
    }

    /**
     * GET /api/admin/deleted-tickets. Newest deletion first; search matches the ticket number.
     */
    public function index(ListDeletedTicketsRequest $request): JsonResponse
    {
        $query = Ticket::onlyTrashed()->with(['ticketStatus', 'handlingDepartment', 'requestedActivity', 'deletedBy']);

        if ($request->filled('search')) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->validated('search'))).'%';
            $query->whereRaw("ticket_number like ? escape '!'", [$like]);
        }

        $paginator = $query->orderByDesc('deleted_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->through(fn (Ticket $ticket) => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'status' => $ticket->ticketStatus?->label,
                'department' => $ticket->handlingDepartment?->department,
                'requested_at' => $ticket->requestedActivity?->created_at?->toIso8601String(),
                'deleted_at' => $ticket->deleted_at?->toIso8601String(),
                'deleted_by_name' => $ticket->deletedBy === null
                    ? null
                    : trim($ticket->deletedBy->first_name.' '.$ticket->deletedBy->last_name),
                'delete_reason' => $ticket->delete_reason,
            ]);

        return $this->success('Deleted tickets retrieved', [
            'result' => ['tickets' => $paginator->toArray()],
        ]);
    }
}
