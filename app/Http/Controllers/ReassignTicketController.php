<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReassignTicketRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\DateCategory;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\User;
use App\Services\TicketHandlers;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Changes the assigned personnel of a taken ticket (Section Heads only, by the can:admin route
 * middleware), finished tickets included. It moves tickets.assigned_user and the Assigned Date
 * activity; for a Pending Confirmation or Completed ticket it also moves the credit of the latest
 * completion (the Completed Date activity's user and the latest confirmation's completed_by), which
 * is what the Accomplishment Report and the dashboard read. The old lead stays as a buddy of the ticket. Status, dates, link and emails stay as
 * they are and no mail is sent. Each change adds a "Reassigned Date" activity as the audit trail.
 */
class ReassignTicketController extends Controller
{
    use ApiResponseTrait;

    public const CATEGORY = 'Reassigned Date';

    private const FINISHED = ['Pending Confirmation', 'Completed'];

    private const ALLOWED = ['In-progress', 'Overdue', 'Pending', 'Pending Confirmation', 'Completed'];

    public function __invoke(ReassignTicketRequest $request, Ticket $ticket): JsonResponse
    {
        $categoryId = DateCategory::where('category', self::CATEGORY)->value('id');

        if ($categoryId === null) {
            return $this->error('The Reassigned Date category is not set up. Run php artisan migrate.', 500);
        }

        $userId = (int) $request->validated('user_id');
        $reason = $request->filled('reason') ? trim($request->validated('reason')) : null;
        $reason = $reason === '' ? null : $reason;

        $error = DB::transaction(function () use ($request, $ticket, $categoryId, $userId, $reason) {
            // Lock the row and re-check, so two changes at once have one winner.
            $locked = Ticket::query()->whereKey($ticket->id)->with('ticketStatus')->lockForUpdate()->firstOrFail();
            $label = $locked->ticketStatus->label;

            if (! in_array($label, self::ALLOWED, true)) {
                return [$this->refusal($label), 409];
            }

            if ((int) $locked->assigned_user === $userId) {
                return ['Already assigned to this person.', 422];
            }

            $old = $locked->assigned_user !== null ? User::find($locked->assigned_user) : null;
            $new = User::findOrFail($userId);

            $locked->update(['assigned_user' => $userId]);

            // The old lead stays on the ticket as a buddy; the new lead stops being one.
            app(TicketHandlers::class)->demoteLead($locked, $old?->id, $userId, $request->user());

            TicketDateActivity::updateOrCreate(
                ['ticket_id' => $locked->id, 'date_category_id' => DateCategory::where('category', 'Assigned Date')->value('id')],
                ['user_id' => $userId, 'status' => 1],
            );

            if (in_array($label, self::FINISHED, true)) {
                $this->moveCredit($locked, $userId);
            }

            TicketDateActivity::create([
                'ticket_id' => $locked->id,
                'date_category_id' => $categoryId,
                'user_id' => $request->user()->id,
                'remarks' => 'Reassigned from '.($old ? $this->name($old) : 'no one').' to '.$this->name($new).($reason !== null ? ". Reason: {$reason}" : ''),
                'status' => 1,
            ]);

            return null;
        });

        if ($error !== null) {
            return $this->error($error[0], $error[1], $error[1] === 422 ? ['user_id' => [$error[0]]] : null);
        }

        $ticket->refresh()->load(TicketDetailResource::RELATIONS);

        return $this->success('Assigned personnel changed', ['result' => ['ticket' => new TicketDetailResource($ticket)]]);
    }

    /**
     * Gives the latest completion to the new person. Earlier completions (reported as not fixed) stay.
     */
    private function moveCredit(Ticket $ticket, int $userId): void
    {
        TicketDateActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('date_category_id', DateCategory::where('category', 'Completed Date')->value('id'))
            ->orderByDesc('id')
            ->first()
            ?->update(['user_id' => $userId]);

        TicketConfirmation::query()
            ->where('ticket_id', $ticket->id)
            ->orderByDesc('id')
            ->first()
            ?->update(['completed_by' => $userId]);
    }

    private function refusal(string $label): string
    {
        return match ($label) {
            'Open' => 'Use Assign for an open ticket.',
            'False Alarm' => 'A false-alarm ticket cannot be reassigned.',
            default => 'A blank or void job order cannot be reassigned. Fill it in first.',
        };
    }

    private function name(User $user): string
    {
        return trim($user->first_name.' '.$user->last_name);
    }
}
