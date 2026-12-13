<?php

namespace Tests\Feature\Console;

use App\Models\Status;
use App\Models\Ticket;
use App\Models\User;
use Database\Factories\PriorityFactory;
use Illuminate\Support\Carbon;
use Tests\Concerns\SeedsReferenceData;
use Tests\TestCase;

class PromoteOverdueTicketsTest extends TestCase
{
    use SeedsReferenceData;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday, so "N days ago" never depends on the weekday the suite runs on.
        $this->travelTo('2026-05-20 12:00:00');
    }

    private function statusLabel(Ticket $ticket): string
    {
        return $ticket->fresh()->ticketStatus->label;
    }

    /**
     * An In-progress ticket requested at $moment and taken at the same moment (or at $takenAt).
     */
    private function ticketRequestedAt(Carbon $moment, int $slaDays = 2, ?Carbon $takenAt = null): Ticket
    {
        $priority = PriorityFactory::new()->slaDays($slaDays)->create(['department_id' => $this->itDepartment()->id]);
        $user = User::factory()->inDepartment($this->itDepartment())->create();
        $factory = Ticket::factory()->assigned($user)->requestedAt($moment);

        return ($takenAt !== null ? $factory->takenAt($takenAt) : $factory)->create(['priority_id' => $priority->id]);
    }

    public function test_weekends_do_not_count_towards_the_sla(): void
    {
        $this->seedReferenceData();
        // Friday take, 1 working day: due at the start of Monday, not on Saturday.
        $friday = $this->ticketRequestedAt(Carbon::parse('2026-05-15 16:00:00'), 1);

        $this->travelTo('2026-05-16 12:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('In-progress', $this->statusLabel($friday));

        $this->travelTo('2026-05-17 23:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('In-progress', $this->statusLabel($friday));

        $this->travelTo('2026-05-18 00:05:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Overdue', $this->statusLabel($friday));
    }

    public function test_a_weekend_take_starts_counting_on_monday(): void
    {
        $this->seedReferenceData();
        // Saturday take, 1 working day: counting starts Monday, due at the start of Tuesday.
        $saturday = $this->ticketRequestedAt(Carbon::parse('2026-05-16 10:00:00'), 1);

        $this->travelTo('2026-05-18 20:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('In-progress', $this->statusLabel($saturday));

        $this->travelTo('2026-05-19 00:05:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Overdue', $this->statusLabel($saturday));
    }

    public function test_an_open_ticket_never_becomes_overdue(): void
    {
        $this->seedReferenceData();
        $priority = PriorityFactory::new()->slaDays(1)->create(['department_id' => $this->itDepartment()->id]);
        $ticket = Ticket::factory()->requestedAt(now()->subDays(30))->create(['priority_id' => $priority->id]);

        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('Open', $this->statusLabel($ticket));
    }

    public function test_the_resolve_clock_starts_at_the_take_not_at_the_request(): void
    {
        $this->seedReferenceData();
        // Requested 10 days ago but only taken yesterday: 2 working days run from yesterday.
        $ticket = $this->ticketRequestedAt(now()->subDays(10), 2, now()->subDay());

        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('In-progress', $this->statusLabel($ticket));

        $this->travelTo('2026-05-22 12:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Overdue', $this->statusLabel($ticket));
    }

    public function test_in_progress_ticket_past_its_sla_becomes_overdue(): void
    {
        $this->seedReferenceData();
        $priority = PriorityFactory::new()->slaDays(1)->create(['department_id' => 1]);
        $user = User::factory()->inDepartment($this->itDepartment())->create();
        $ticket = Ticket::factory()->assigned($user)->requestedAt(now()->subDays(5))->create(['priority_id' => $priority->id]);

        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('Overdue', $this->statusLabel($ticket));
    }

    public function test_ticket_within_its_sla_is_left_alone(): void
    {
        $this->seedReferenceData();
        $ticket = $this->ticketRequestedAt(now()->subHours(2));

        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('In-progress', $this->statusLabel($ticket));
    }

    public function test_cutoff_is_whole_calendar_days(): void
    {
        $this->seedReferenceData();
        $overdue = $this->ticketRequestedAt(now()->subDays(2)->endOfDay());
        $notYet = $this->ticketRequestedAt(now()->subDays(1)->startOfDay());

        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('Overdue', $this->statusLabel($overdue));
        $this->assertSame('In-progress', $this->statusLabel($notYet));
    }

    public function test_completed_and_already_overdue_tickets_are_not_touched(): void
    {
        $this->seedReferenceData();
        $priority = PriorityFactory::new()->slaDays(1)->create(['department_id' => 1]);
        $user = User::factory()->inDepartment($this->itDepartment())->create();
        $completed = Ticket::factory()->completed()->requestedAt(now()->subDays(9))->create(['priority_id' => $priority->id]);
        $overdue = Ticket::factory()->assigned($user)->overdue()->requestedAt(now()->subDays(9))->create(['priority_id' => $priority->id]);
        $stamp = $overdue->fresh()->updated_at;

        $this->travel(1)->hours();
        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('Completed', $this->statusLabel($completed));
        $this->assertSame('Overdue', $this->statusLabel($overdue));
        $this->assertTrue($stamp->equalTo($overdue->fresh()->updated_at));
    }

    public function test_an_overdue_ticket_nobody_took_goes_back_to_open(): void
    {
        $this->seedReferenceData();
        $untaken = Ticket::factory()->overdue()->requestedAt(now()->subDays(9))->create();
        $user = User::factory()->inDepartment($this->itDepartment())->create();
        $taken = Ticket::factory()->assigned($user)->overdue()->requestedAt(now()->subDays(9))->create();

        $this->artisan('tickets:promote-overdue')
            ->expectsOutputToContain('put 1 untaken Overdue ticket(s) back to Open')
            ->assertSuccessful();

        $this->assertSame('Open', $this->statusLabel($untaken));
        $this->assertSame('Overdue', $this->statusLabel($taken));

        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Open', $this->statusLabel($untaken));
    }

    public function test_the_migration_puts_untaken_overdue_tickets_back_to_open_and_is_idempotent(): void
    {
        $this->seedReferenceData();
        $untaken = Ticket::factory()->overdue()->create();
        $untakenToo = Ticket::factory()->overdue()->create();
        $user = User::factory()->inDepartment($this->itDepartment())->create();
        $taken = Ticket::factory()->assigned($user)->overdue()->create();
        $inProgress = Ticket::factory()->assigned($user)->create();

        $migration = require database_path('migrations/2026_12_14_090000_reopen_untaken_overdue_tickets.php');
        $migration->up();
        $migration->up();

        $this->assertSame('Open', $this->statusLabel($untaken));
        $this->assertSame('Open', $this->statusLabel($untakenToo));
        $this->assertSame('Overdue', $this->statusLabel($taken));
        $this->assertSame('In-progress', $this->statusLabel($inProgress));
        $this->assertSame(1, Ticket::query()->where('status_id', Status::where('label', 'Overdue')->value('id'))->count());
    }

    public function test_sla_is_applied_per_priority(): void
    {
        $this->seedReferenceData();
        $short = $this->ticketRequestedAt(now()->subDays(3), 2);
        $long = $this->ticketRequestedAt(now()->subDays(3), 10);

        $this->artisan('tickets:promote-overdue')->assertSuccessful();

        $this->assertSame('Overdue', $this->statusLabel($short));
        $this->assertSame('In-progress', $this->statusLabel($long));
    }

    public function test_command_fails_clearly_without_status_rows(): void
    {
        $this->artisan('tickets:promote-overdue')
            ->expectsOutputToContain('Status lookup rows')
            ->assertFailed();
    }

    public function test_command_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('tickets:promote-overdue')
            ->assertSuccessful();
    }
}
