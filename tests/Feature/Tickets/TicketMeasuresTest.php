<?php

namespace Tests\Feature\Tickets;

use App\Models\DateCategory;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Carbon;
use Tests\ApiTestCase;

/**
 * The take measure (request to taken, 4 working hours) and the resolve measure (taken to completion,
 * priority SLA in working days plus the days on hold) on the list rows and the ticket detail.
 * The week used: Monday 18 May 2026 is a working day, 16 and 17 May are the weekend before it.
 */
class TicketMeasuresTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function staff(): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create();
    }

    /**
     * An IT ticket requested at $requestedAt: Open, or In-progress and taken at $takenAt, with an SLA of $sla days.
     */
    private function ticket(string $requestedAt, ?string $takenAt = null, ?string $status = null, int $sla = 2): Ticket
    {
        $factory = TicketFactory::new()->forDepartment($this->itDepartment());
        $factory = $takenAt !== null ? $factory->assigned($this->staff())->takenAt($takenAt) : $factory->open();
        $ticket = $factory->requestedAt($requestedAt)->create();
        $ticket->priority->update(['sla_days' => $sla]);

        if ($status !== null) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
        }

        return $ticket;
    }

    private function activity(Ticket $ticket, string $category, string $at): void
    {
        TicketDateActivity::unguarded(fn () => TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => (int) DateCategory::where('category', $category)->value('id'),
            'user_id' => $ticket->assigned_user,
            'remarks' => 'Reason: parts',
            'status' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ]));
    }

    private function detail(Ticket $ticket): array
    {
        return $this->getJson("/api/tickets/{$ticket->id}")->assertOk()->json('result.ticket');
    }

    private function row(Ticket $ticket, string $query = ''): ?array
    {
        $rows = $this->getJson('/api/getDepartmentTickets?per_page=100'.$query)->assertOk()->json('result.ticket.data');

        return collect($rows)->firstWhere('id', $ticket->id);
    }

    private function same(string $expected, ?string $actual): void
    {
        $this->assertNotNull($actual);
        $this->assertTrue(Carbon::parse($expected)->equalTo(Carbon::parse($actual)), "expected {$expected}, got {$actual}");
    }

    private function takeFields(array $payload): array
    {
        return array_intersect_key($payload, array_flip(['take_due_at', 'take_target_minutes', 'take_minutes', 'take_remaining_minutes', 'is_take_late', 'was_take_late']));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsUser($this->staff());
    }

    // ------------------------------------------------------------- take

    public function test_an_open_ticket_inside_the_target_has_working_minutes_left(): void
    {
        Carbon::setTestNow('2026-05-18 11:00:00');
        $ticket = $this->ticket('2026-05-18 09:00:00');

        foreach ([$this->detail($ticket), $this->row($ticket)] as $payload) {
            $this->same('2026-05-18 13:00:00', $payload['take_due_at']);
            $this->assertSame(240, $payload['take_target_minutes']);
            $this->assertNull($payload['take_minutes']);
            $this->assertSame(120, $payload['take_remaining_minutes']);
            $this->assertFalse($payload['is_take_late']);
            $this->assertNull($payload['was_take_late']);
            $this->assertNull($payload['due_at']);
            $this->assertNull($payload['resolve_due_at']);
            $this->assertNull($payload['resolve_minutes']);
            $this->assertFalse($payload['is_overdue']);
        }
    }

    public function test_an_open_ticket_past_the_target_is_take_late_with_negative_minutes(): void
    {
        Carbon::setTestNow('2026-05-18 15:00:00');
        $ticket = $this->ticket('2026-05-18 09:00:00');

        $payload = $this->detail($ticket);

        $this->assertSame(-120, $payload['take_remaining_minutes']);
        $this->assertTrue($payload['is_take_late']);
        $this->assertNull($payload['was_take_late']);
        $this->assertTrue($this->row($ticket)['is_take_late']);
    }

    public function test_a_request_after_hours_starts_counting_at_the_next_opening(): void
    {
        Carbon::setTestNow('2026-05-18 09:00:00');
        // Friday 15 May 16:00: one hour left on Friday, three hours on Monday morning.
        $friday = $this->ticket('2026-05-15 16:00:00');
        // Saturday 16 May 10:00 counts from Monday 08:00.
        $saturday = $this->ticket('2026-05-16 10:00:00');
        // Monday 06:00 counts from 08:00.
        $early = $this->ticket('2026-05-18 06:00:00');

        $this->same('2026-05-18 11:00:00', $this->detail($friday)['take_due_at']);
        $this->same('2026-05-18 12:00:00', $this->detail($saturday)['take_due_at']);
        $this->same('2026-05-18 12:00:00', $this->detail($early)['take_due_at']);
    }

    public function test_remaining_minutes_over_a_weekend_only_count_working_time(): void
    {
        Carbon::setTestNow('2026-05-16 12:00:00');
        $ticket = $this->ticket('2026-05-15 16:00:00');

        $this->assertSame(180, $this->detail($ticket)['take_remaining_minutes']);
        $this->assertFalse($this->detail($ticket)['is_take_late']);
    }

    public function test_a_taken_ticket_has_the_wall_clock_take_time_and_whether_it_was_late(): void
    {
        Carbon::setTestNow('2026-05-19 12:00:00');
        $inTime = $this->ticket('2026-05-18 09:00:00', '2026-05-18 11:30:00');
        // Requested Monday 15:00, taken Tuesday 11:00: 2 + 3 working hours = 300 minutes, over the 240 target.
        $late = $this->ticket('2026-05-18 15:00:00', '2026-05-19 11:00:00');

        foreach ([$this->detail($inTime), $this->row($inTime)] as $payload) {
            $this->assertSame(150, $payload['take_minutes']);
            $this->assertNull($payload['take_remaining_minutes']);
            $this->assertFalse($payload['is_take_late']);
            $this->assertFalse($payload['was_take_late']);
            $this->assertSame(240, $payload['take_target_minutes']);
        }

        $this->assertSame(1200, $this->detail($late)['take_minutes']);
        $this->assertTrue($this->detail($late)['was_take_late']);
        $this->assertFalse($this->detail($late)['is_take_late']);
        $this->same('2026-05-19 10:00:00', $this->detail($late)['take_due_at']);
    }

    public function test_a_ticket_created_already_assigned_has_a_take_time_of_zero(): void
    {
        Carbon::setTestNow('2026-05-18 12:00:00');
        $ticket = $this->ticket('2026-05-18 09:00:00', '2026-05-18 09:00:00');

        $payload = $this->detail($ticket);

        $this->assertSame(0, $payload['take_minutes']);
        $this->assertFalse($payload['was_take_late']);
    }

    public function test_reassigning_does_not_restart_the_take_clock(): void
    {
        Carbon::setTestNow('2026-05-19 12:00:00');
        $ticket = $this->ticket('2026-05-18 09:00:00', '2026-05-18 15:00:00');
        $before = $this->detail($ticket);

        $this->actingAsAdmin(User::factory()->departmentHead()->inDepartment($this->itDepartment())->create());
        $this->patchJson("/api/tickets/{$ticket->id}/assignee", ['user_id' => $this->staff()->id])->assertOk();

        $after = $this->detail($ticket);
        $this->assertSame($before['take_minutes'], $after['take_minutes']);
        $this->assertSame($before['was_take_late'], $after['was_take_late']);
        $this->assertSame(360, $after['take_minutes']);
    }

    public function test_a_reopened_ticket_counts_the_take_from_the_reopen(): void
    {
        Carbon::setTestNow('2026-05-19 09:00:00');
        $ticket = $this->ticket('2026-05-11 09:00:00');
        $this->activity($ticket, 'Reopened Date', '2026-05-18 09:00:00');

        $payload = $this->detail($ticket);

        $this->same('2026-05-18 13:00:00', $payload['take_due_at']);
        $this->assertTrue($payload['is_take_late']);
        $this->assertSame('2026-05-18', substr($payload['clock_started_at'], 0, 10));
    }

    public function test_blank_void_and_false_alarm_tickets_have_no_take_fields(): void
    {
        Carbon::setTestNow('2026-05-18 12:00:00');

        foreach (['Blank', 'Void', 'False Alarm'] as $status) {
            $ticket = $this->ticket('2026-05-18 09:00:00', null, $status);

            foreach ([$this->detail($ticket), $this->row($ticket, '&status='.urlencode($status))] as $payload) {
                $this->assertSame(
                    ['take_due_at' => null, 'take_target_minutes' => null, 'take_minutes' => null, 'take_remaining_minutes' => null, 'is_take_late' => null, 'was_take_late' => null],
                    $this->takeFields($payload),
                    $status,
                );
            }
        }
    }

    public function test_the_take_late_filter_lists_only_open_tickets_past_the_target(): void
    {
        Carbon::setTestNow('2026-05-18 15:00:00');
        $late = $this->ticket('2026-05-18 09:00:00');
        $inTime = $this->ticket('2026-05-18 13:00:00');
        $takenLate = $this->ticket('2026-05-18 08:00:00', '2026-05-18 14:00:00');

        $ids = array_column($this->getJson('/api/getDepartmentTickets?take_late=1')->assertOk()->json('result.ticket.data'), 'id');
        $this->assertSame([$late->id], $ids);

        $all = array_column($this->getJson('/api/getDepartmentTickets?take_late=0')->assertOk()->json('result.ticket.data'), 'id');
        $this->assertEqualsCanonicalizing([$late->id, $inTime->id, $takenLate->id], $all);

        $counts = collect($this->getJson('/api/getDepartmentTickets?take_late=1')->json('result.status_counts'))->pluck('count', 'label');
        $this->assertSame(1, $counts['All']);

        $this->getJson('/api/getDepartmentTickets?take_late=maybe')->assertUnprocessable();
    }

    // ------------------------------------------------------------- resolve

    public function test_the_resolve_due_date_counts_from_the_take_and_is_the_due_at(): void
    {
        Carbon::setTestNow('2026-05-19 12:00:00');
        // Requested Friday, taken Monday 18 May 09:00, 2 working days: due Wednesday 20 May 00:00.
        $ticket = $this->ticket('2026-05-15 09:00:00', '2026-05-18 09:00:00');

        foreach ([$this->detail($ticket), $this->row($ticket)] as $payload) {
            $this->same('2026-05-20 00:00:00', $payload['resolve_due_at']);
            $this->same('2026-05-20 00:00:00', $payload['due_at']);
            $this->assertFalse($payload['is_overdue']);
            $this->assertNull($payload['resolve_minutes']);
        }

        Carbon::setTestNow('2026-05-20 08:00:00');
        $this->assertTrue($this->detail($ticket)['is_overdue']);
        $this->assertTrue($this->row($ticket)['is_overdue']);
    }

    public function test_resolve_minutes_run_from_the_take_to_the_completion_minus_the_time_on_hold(): void
    {
        Carbon::setTestNow('2026-05-21 12:00:00');
        $ticket = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', 'Completed', 3);
        $this->activity($ticket, 'On Hold Date', '2026-05-18 12:00:00');
        $this->activity($ticket, 'Resumed Date', '2026-05-18 14:00:00');
        $this->activity($ticket, 'Completed Date', '2026-05-19 12:00:00');

        // Monday 09:00 to Tuesday 12:00 is 27 hours; 2 hours were on hold.
        foreach ([$this->detail($ticket), $this->row($ticket)] as $payload) {
            $this->assertSame(1500, $payload['resolve_minutes']);
            $this->assertSame(60, $payload['take_minutes']);
            $this->assertFalse($payload['is_overdue']);
        }
    }

    public function test_resolve_minutes_exist_for_a_ticket_waiting_for_confirmation_only_after_the_completion(): void
    {
        Carbon::setTestNow('2026-05-21 12:00:00');
        $ticket = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', 'Pending Confirmation', 3);
        $this->activity($ticket, 'Completed Date', '2026-05-18 11:00:00');

        $this->assertSame(120, $this->detail($ticket)['resolve_minutes']);

        $inProgress = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', null, 3);
        $this->assertNull($this->detail($inProgress)['resolve_minutes']);
    }

    public function test_the_due_date_gets_the_held_working_days_added(): void
    {
        Carbon::setTestNow('2026-05-26 12:00:00');
        $ticket = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', null, 2);
        $this->activity($ticket, 'On Hold Date', '2026-05-19 10:00:00');
        $this->activity($ticket, 'Resumed Date', '2026-05-21 10:00:00');

        // 2 SLA days + 2 held days (Tuesday, Wednesday) counted from Monday 18 May: due Friday 22 May.
        $this->same('2026-05-22 00:00:00', $this->detail($ticket)['resolve_due_at']);
        $this->assertSame(2, $this->detail($ticket)['on_hold_days']);
    }

    public function test_an_overdue_status_stays_overdue_and_an_open_ticket_is_never_overdue(): void
    {
        Carbon::setTestNow('2026-06-30 12:00:00');
        $overdue = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', 'Overdue', 1);
        $open = $this->ticket('2026-05-18 08:00:00', null, null, 1);

        $this->assertTrue($this->detail($overdue)['is_overdue']);
        $this->assertFalse($this->detail($open)['is_overdue']);
        $this->assertFalse($this->row($open)['is_overdue']);
    }

    public function test_the_existing_fields_are_unchanged(): void
    {
        Carbon::setTestNow('2026-05-19 12:00:00');
        $ticket = $this->ticket('2026-05-15 09:00:00', '2026-05-18 09:00:00');

        $detail = $this->detail($ticket);

        foreach (['id', 'ticket_number', 'status', 'priority', 'assignee', 'on_hold_days', 'can_hold', 'can_resume', 'hold', 'clock_started_at', 'timeline'] as $key) {
            $this->assertArrayHasKey($key, $detail);
        }
        $this->same('2026-05-15 09:00:00', $detail['clock_started_at']);

        $row = $this->row($ticket);
        foreach (['clock_started_at', 'due_at', 'is_overdue', 'on_hold_days', 'can_hold', 'can_resume', 'hold'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
    }

    public function test_a_pending_row_carries_the_hold_block(): void
    {
        Carbon::setTestNow('2026-05-19 12:00:00');
        $ticket = $this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00', 'Pending');
        $this->activity($ticket, 'On Hold Date', '2026-05-19 10:00:00');
        TicketDateActivity::query()->where('ticket_id', $ticket->id)->where('date_category_id', DateCategory::where('category', 'On Hold Date')->value('id'))
            ->update(['remarks' => 'Reason: Waiting for the new power supply; Expected: 2026-05-25']);

        $hold = $this->row($ticket)['hold'];

        $this->assertSame('Waiting for the new power supply', $hold['reason']);
        $this->assertSame('2026-05-25', $hold['expected_date']);
        $this->assertSame(['id', 'name'], array_keys($hold['held_by']));
        $this->assertNotNull($hold['held_at']);
        $this->assertNull($this->row($this->ticket('2026-05-18 08:00:00', '2026-05-18 09:00:00'))['hold']);
    }
}
