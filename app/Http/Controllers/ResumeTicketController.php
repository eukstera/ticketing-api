<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResumeTicketRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\DateCategory;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Resumes a ticket that is on hold. It goes back to In-progress, or straight to Overdue when the due
 * date (which now includes the held working days) has already passed, and writes a "Resumed Date"
 * activity with the optional note. Who may do it is checked in ResumeTicketRequest.
 */
class ResumeTicketController extends Controller
{
    use ApiResponseTrait;

    public const CATEGORY = 'Resumed Date';

    public function __invoke(ResumeTicketRequest $request, Ticket $ticket): JsonResponse
    {
        $statusIds = Status::whereIn('label', ['In-progress', 'Overdue'])->pluck('id', 'label');
        $categoryId = DateCategory::where('category', self::CATEGORY)->value('id');

        if ($statusIds->count() < 2 || $categoryId === null) {
            return $this->error('The Resumed Date category is not set up. Run php artisan migrate.', 500);
        }

        $note = $request->filled('note') ? trim($request->validated('note')) : null;
        $note = $note === '' ? null : $note;

        $refused = DB::transaction(function () use ($request, $ticket, $statusIds, $categoryId, $note) {
            // Lock the row and re-check, so a double click has one winner.
            $locked = Ticket::query()->whereKey($ticket->id)->with('ticketStatus')->lockForUpdate()->firstOrFail();

            if ($locked->ticketStatus->label !== 'Pending') {
                return true;
            }

            TicketDateActivity::create([
                'ticket_id' => $locked->id,
                'date_category_id' => $categoryId,
                'user_id' => $request->user()->id,
                'remarks' => $note,
                'status' => 1,
            ]);

            // The due date reads the timeline, so reload it now that the resume is in.
            $locked->setRelation('ticketStatus', null);
            $locked->load(['priority', 'dateActivities.dateCategory']);
            $dueAt = $locked->dueAt();

            $locked->update(['status_id' => $dueAt !== null && now()->greaterThanOrEqualTo($dueAt) ? $statusIds['Overdue'] : $statusIds['In-progress']]);

            return false;
        });

        if ($refused) {
            return $this->error('Only a ticket that is on hold can be resumed.', 409);
        }

        $ticket->refresh()->load(TicketDetailResource::RELATIONS);

        return $this->success('Work resumed', ['result' => ['ticket' => new TicketDetailResource($ticket)]]);
    }
}
