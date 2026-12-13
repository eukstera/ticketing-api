<?php

namespace App\Http\Controllers;

use App\Http\Requests\HoldTicketRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\DateCategory;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Puts a taken ticket on hold (status Pending, waiting for parts). Only In-progress and Overdue tickets
 * can be held. It writes an "On Hold Date" activity with the reason and expected date; the SLA clock
 * gives the held working days back (see Ticket::heldWorkingDays). Who may do it is checked in
 * HoldTicketRequest.
 */
class HoldTicketController extends Controller
{
    use ApiResponseTrait;

    public const CATEGORY = 'On Hold Date';

    public function __invoke(HoldTicketRequest $request, Ticket $ticket): JsonResponse
    {
        $pendingId = Status::where('label', 'Pending')->value('id');
        $categoryId = DateCategory::where('category', self::CATEGORY)->value('id');

        if ($pendingId === null || $categoryId === null) {
            return $this->error('The Pending status is not set up. Run php artisan migrate.', 500);
        }

        $reason = trim($request->validated('reason'));
        $expected = $request->validated('expected_date');

        $error = DB::transaction(function () use ($request, $ticket, $pendingId, $categoryId, $reason, $expected) {
            // Lock the row and re-check, so a double click has one winner.
            $locked = Ticket::query()->whereKey($ticket->id)->with('ticketStatus')->lockForUpdate()->firstOrFail();
            $label = $locked->ticketStatus->label;

            if (! in_array($label, ['In-progress', 'Overdue'], true)) {
                return $this->refusal($label);
            }

            $locked->update(['status_id' => $pendingId]);

            TicketDateActivity::create([
                'ticket_id' => $locked->id,
                'date_category_id' => $categoryId,
                'user_id' => $request->user()->id,
                'remarks' => "Reason: {$reason}".($expected !== null ? "; Expected: {$expected}" : ''),
                'status' => 1,
            ]);

            return null;
        });

        if ($error !== null) {
            return $this->error($error, 409);
        }

        $ticket->refresh()->load(TicketDetailResource::RELATIONS);

        return $this->success('Ticket put on hold', ['result' => ['ticket' => new TicketDetailResource($ticket)]]);
    }

    private function refusal(string $label): string
    {
        return match ($label) {
            'Open' => 'Take the ticket before putting it on hold.',
            'Pending' => 'This ticket is already on hold.',
            'Completed', 'Pending Confirmation' => 'A finished ticket cannot be put on hold.',
            'False Alarm' => 'A false-alarm ticket cannot be put on hold.',
            default => 'A blank or void job order cannot be put on hold. Fill it in first.',
        };
    }
}
