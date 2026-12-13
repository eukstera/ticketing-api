<?php

namespace App\Console\Commands;

use App\Models\Priority;
use App\Models\Status;
use App\Models\Ticket;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scheduled every 5 minutes. Moves In-progress tickets to Overdue once their resolve due date (the take
 * plus the priority's SLA in working days, plus the days on hold) has passed. Open tickets only have the
 * take timer and never turn Overdue; an Overdue ticket nobody has taken (older data) is put back to Open.
 * A calendar-day query narrows the rows first, then each ticket gets the exact working-day check.
 */
#[Signature('tickets:promote-overdue')]
#[Description('Mark In-progress tickets as Overdue once their resolve SLA (in working days, Monday to Friday, from the take) has passed')]
class PromoteOverdueTickets extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $statusIds = Status::whereIn('label', ['Open', 'In-progress', 'Overdue'])->pluck('id', 'label');

        if ($statusIds->count() < 3) {
            $this->error('Status lookup rows (Open, In-progress, Overdue) are missing.');

            return self::FAILURE;
        }

        // Overdue only ever means late to resolve: with nobody assigned it was just never taken.
        $healed = Ticket::where('status_id', $statusIds['Overdue'])->whereNull('assigned_user')->update(['status_id' => $statusIds['Open']]);

        $promoted = 0;

        foreach (Priority::where('sla_days', '>', 0)->get() as $priority) {
            // Working days never run out sooner than calendar days, so tickets whose calendar
            // deadline is still ahead cannot be due yet: only the rest are checked precisely.
            $cutoff = now()->subDays($priority->sla_days)->endOfDay();

            $dueIds = Ticket::where('priority_id', $priority->id)
                ->where('status_id', $statusIds['In-progress'])
                ->whereHas('dateActivities', function ($query) use ($cutoff) {
                    $query->where('created_at', '<=', $cutoff)
                        ->whereHas('dateCategory', fn ($category) => $category->where('category', 'Requested Date'));
                })
                ->with(['priority', 'dateActivities.dateCategory'])
                ->get()
                // The resolve clock starts at the take; the due moment skips weekends and the time on hold.
                ->filter(fn (Ticket $ticket) => ($dueAt = $ticket->dueAt()) !== null && now()->greaterThanOrEqualTo($dueAt))
                ->pluck('id');

            $promoted += Ticket::whereIn('id', $dueIds)->update(['status_id' => $statusIds['Overdue']]);
        }

        $this->info("Promoted {$promoted} ticket(s) to Overdue".($healed > 0 ? "; put {$healed} untaken Overdue ticket(s) back to Open" : '').'.');

        return self::SUCCESS;
    }
}
