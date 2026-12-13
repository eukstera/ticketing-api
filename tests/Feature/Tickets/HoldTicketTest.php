<?php

namespace Tests\Feature\Tickets;

use App\Models\DateCategory;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\ApiTestCase;

/**
 * Putting a ticket on hold (status Pending) and resuming it: permissions, the allowed statuses,
 * validation, the timeline entries, the held working days that move the due date, the overdue
 * promotion, the counts and the can_hold / can_resume / hold fields.
 */
class HoldTicketTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function staff(string $first = 'Anna', string $last = 'Tech'): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => $last]);
    }

    private function sectionHead(): User
    {
        return User::factory()->departmentHead()->inDepartment($this->itDepartment())->create(['first_name' => 'Hanna', 'last_name' => 'Head']);
    }

    /**
     * A taken (In-progress) IT ticket, requested at the given moment, with an SLA of 3 working days.
     */
    private function taken(User $assignee, string $requestedAt = 'now', ?string $status = null): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($assignee)->requestedAt($requestedAt === 'now' ? now() : $requestedAt)->create();
        $ticket->priority->update(['sla_days' => 3]);

        if ($status !== null) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
        }

        return $ticket;
    }

    private function hold(Ticket $ticket, array $body = ['reason' => 'Waiting for parts'])
    {
        return $this->postJson("/api/tickets/{$ticket->id}/hold", $body);
    }

    private function resume(Ticket $ticket, array $body = [])
    {
        return $this->postJson("/api/tickets/{$ticket->id}/resume", $body);
    }

    private function label(Ticket $ticket): string
    {
        return $ticket->fresh()->ticketStatus->label;
    }

    private function activity(Ticket $ticket, string $category, string $at): void
    {
        TicketDateActivity::unguarded(fn () => TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => (int) DateCategory::where('category', $category)->value('id'),
            'user_id' => $ticket->assigned_user,
            'remarks' => 'Reason: test',
            'status' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ]));
    }

    private function heldDays(Ticket $ticket): int
    {
        return $ticket->fresh(['ticketStatus', 'priority', 'dateActivities.dateCategory'])->heldWorkingDays();
    }

    // ------------------------------------------------------------- permissions

    public function test_a_guest_gets_401(): void
    {
        $ticket = $this->taken($this->staff());

        $this->hold($ticket)->assertUnauthorized();
        $this->resume($ticket)->assertUnauthorized();
    }

    public function test_the_assignee_and_a_section_head_may_hold_and_resume(): void
    {
        $assignee = $this->staff();
        $first = $this->taken($assignee);
        $second = $this->taken($assignee);

        $this->actingAsUser($assignee);
        $this->hold($first)->assertOk();
        $this->resume($first)->assertOk();

        $this->actingAsAdmin($this->sectionHead());
        $this->hold($second)->assertOk();
        $this->resume($second)->assertOk();
    }

    public function test_other_staff_and_section_secretaries_get_403(): void
    {
        $ticket = $this->taken($this->staff());

        $this->actingAsUser($this->staff('Other', 'Staff'));
        $this->hold($ticket)->assertForbidden()->assertJsonPath('success', false);

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->hold($ticket)->assertForbidden();

        $this->assertSame('In-progress', $this->label($ticket));

        $this->actingAsAdmin($this->sectionHead());
        $this->hold($ticket)->assertOk();

        $this->actingAsUser($this->staff('Other', 'Staff'));
        $this->resume($ticket)->assertForbidden();
        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->resume($ticket)->assertForbidden();
        $this->assertSame('Pending', $this->label($ticket));
    }

    public function test_an_unknown_or_deleted_ticket_answers_404(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $ticket->delete();
        $this->actingAsUser($assignee);

        $this->hold($ticket)->assertNotFound();
        $this->resume($ticket)->assertNotFound();
        $this->postJson('/api/tickets/999999/hold', ['reason' => 'Waiting for parts'])->assertNotFound();
    }

    // ------------------------------------------------------------- statuses

    public function test_only_in_progress_and_overdue_tickets_can_be_held(): void
    {
        $assignee = $this->staff();
        $this->actingAsAdmin($this->sectionHead());

        foreach (['In-progress', 'Overdue'] as $status) {
            $this->hold($this->taken($assignee, 'now', $status))->assertOk()->assertJsonPath('result.ticket.status.label', 'Pending');
        }

        $messages = [
            'Open' => 'Take the ticket before putting it on hold.',
            'Pending' => 'This ticket is already on hold.',
            'Completed' => 'A finished ticket cannot be put on hold.',
            'Pending Confirmation' => 'A finished ticket cannot be put on hold.',
            'False Alarm' => 'A false-alarm ticket cannot be put on hold.',
            'Blank' => 'A blank or void job order cannot be put on hold. Fill it in first.',
            'Void' => 'A blank or void job order cannot be put on hold. Fill it in first.',
        ];

        foreach ($messages as $status => $message) {
            $this->hold($this->taken($assignee, 'now', $status))->assertStatus(409)->assertJsonPath('message', $message);
        }
    }

    public function test_only_a_pending_ticket_can_be_resumed(): void
    {
        $assignee = $this->staff();
        $this->actingAsAdmin($this->sectionHead());

        foreach (['Open', 'In-progress', 'Overdue', 'Completed', 'Pending Confirmation', 'False Alarm', 'Blank', 'Void'] as $status) {
            $this->resume($this->taken($assignee, 'now', $status))
                ->assertStatus(409)
                ->assertJsonPath('message', 'Only a ticket that is on hold can be resumed.');
        }
    }

    // ------------------------------------------------------------- validation

    public function test_the_hold_body_is_validated(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);

        $this->hold($ticket, [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->hold($ticket, ['reason' => 'Wait'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->hold($ticket, ['reason' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->hold($ticket, ['reason' => 'Waiting for parts', 'expected_date' => now()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors(['expected_date']);
        $this->hold($ticket, ['reason' => 'Waiting for parts', 'expected_date' => '12/25/2026'])->assertUnprocessable()->assertJsonValidationErrors(['expected_date']);
        $this->hold($ticket, ['reason' => 'Waiting for parts', 'expected_date' => 'tomorrow'])->assertUnprocessable()->assertJsonValidationErrors(['expected_date']);

        $this->assertSame('In-progress', $this->label($ticket));

        $this->hold($ticket, ['reason' => 'Waiting for parts', 'expected_date' => now()->toDateString()])->assertOk();
    }

    public function test_the_resume_note_is_limited_to_255_characters(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $this->resume($ticket, ['note' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    }

    // ------------------------------------------------------------- effects

    public function test_hold_sets_pending_and_writes_the_timeline_entry_and_the_hold_block(): void
    {
        $assignee = $this->staff('Anna', 'Tech');
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $expected = now()->addDays(3)->toDateString();

        $response = $this->hold($ticket, ['reason' => '  Waiting for the new power supply  ', 'expected_date' => $expected])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Ticket put on hold')
            ->assertJsonPath('result.ticket.id', $ticket->id)
            ->assertJsonPath('result.ticket.status.label', 'Pending')
            ->assertJsonPath('result.ticket.is_overdue', false)
            ->assertJsonPath('result.ticket.hold.reason', 'Waiting for the new power supply')
            ->assertJsonPath('result.ticket.hold.expected_date', $expected)
            ->assertJsonPath('result.ticket.hold.held_by.id', $assignee->id)
            ->assertJsonPath('result.ticket.hold.held_by.name', 'Anna Tech')
            ->assertJsonPath('result.ticket.can_hold', false)
            ->assertJsonPath('result.ticket.can_resume', true);

        $entry = collect($response->json('result.ticket.timeline'))->firstWhere('category', 'On Hold Date');
        $this->assertSame('Anna Tech', $entry['user']);
        $this->assertSame("Reason: Waiting for the new power supply; Expected: {$expected}", $entry['remarks']);
        $this->assertNotNull($entry['created_at']);
        $this->assertNotNull($response->json('result.ticket.hold.held_at'));
    }

    public function test_hold_without_an_expected_date_has_a_plain_reason_and_a_null_date(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);

        $response = $this->hold($ticket)->assertOk()->assertJsonPath('result.ticket.hold.expected_date', null);

        $entry = collect($response->json('result.ticket.timeline'))->firstWhere('category', 'On Hold Date');
        $this->assertSame('Reason: Waiting for parts', $entry['remarks']);
    }

    public function test_resume_goes_back_to_in_progress_and_writes_the_resumed_entry(): void
    {
        $assignee = $this->staff('Anna', 'Tech');
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $response = $this->resume($ticket, ['note' => '  Parts arrived  '])
            ->assertOk()
            ->assertJsonPath('message', 'Work resumed')
            ->assertJsonPath('result.ticket.status.label', 'In-progress')
            ->assertJsonPath('result.ticket.hold', null)
            ->assertJsonPath('result.ticket.can_hold', true)
            ->assertJsonPath('result.ticket.can_resume', false);

        $entry = collect($response->json('result.ticket.timeline'))->firstWhere('category', 'Resumed Date');
        $this->assertSame('Anna Tech', $entry['user']);
        $this->assertSame('Parts arrived', $entry['remarks']);

        $this->hold($ticket)->assertOk();
        $second = collect($this->resume($ticket)->assertOk()->json('result.ticket.timeline'))->where('category', 'Resumed Date')->last();
        $this->assertNull($second['remarks']);
    }

    public function test_resume_goes_straight_to_overdue_when_the_due_date_has_passed(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee, now()->subDays(30)->toDateTimeString());
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $this->resume($ticket)->assertOk()->assertJsonPath('result.ticket.status.label', 'Overdue')->assertJsonPath('result.ticket.is_overdue', true);
    }

    // ------------------------------------------------------------- other endpoints

    public function test_complete_on_a_pending_ticket_answers_409_resume_work_first(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the faulty power supply.'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Resume work first.');

        $this->assertSame('Pending', $this->label($ticket));
    }

    public function test_assign_on_a_pending_ticket_answers_409_and_change_assignee_works(): void
    {
        $assignee = $this->staff();
        $new = $this->staff('New', 'Person');
        $ticket = $this->taken($assignee);
        $this->actingAsAdmin($this->sectionHead());
        $this->hold($ticket)->assertOk();

        $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $new->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'A ticket on hold cannot be assigned. Resume it first, or change the assigned personnel.');

        $this->patchJson("/api/tickets/{$ticket->id}/assignee", ['user_id' => $new->id])
            ->assertOk()
            ->assertJsonPath('result.ticket.status.label', 'Pending')
            ->assertJsonPath('result.ticket.assignee.id', $new->id);
    }

    public function test_false_alarm_on_a_pending_ticket_stays_409(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $this->postJson("/api/tickets/{$ticket->id}/false-alarm", ['reason' => 'Not a real request'])->assertStatus(409);
    }

    // ------------------------------------------------------------- held working days and the due date

    public function test_held_working_days_same_day_weekend_still_on_hold_and_two_holds(): void
    {
        $assignee = $this->staff();
        $monday = '2026-12-07 09:00:00';

        $same = $this->taken($assignee, $monday);
        $this->activity($same, 'On Hold Date', '2026-12-08 10:00:00');
        $this->activity($same, 'Resumed Date', '2026-12-08 15:00:00');
        $this->assertSame(0, $this->heldDays($same));

        $weekend = $this->taken($assignee, $monday);
        $this->activity($weekend, 'On Hold Date', '2026-12-11 10:00:00');
        $this->activity($weekend, 'Resumed Date', '2026-12-14 09:00:00');
        $this->assertSame(1, $this->heldDays($weekend));

        $saturday = $this->taken($assignee, $monday);
        $this->activity($saturday, 'On Hold Date', '2026-12-12 10:00:00');
        $this->activity($saturday, 'Resumed Date', '2026-12-14 09:00:00');
        $this->assertSame(0, $this->heldDays($saturday));

        $two = $this->taken($assignee, $monday);
        $this->activity($two, 'On Hold Date', '2026-12-08 10:00:00');
        $this->activity($two, 'Resumed Date', '2026-12-09 10:00:00');
        $this->activity($two, 'On Hold Date', '2026-12-10 10:00:00');
        $this->activity($two, 'Resumed Date', '2026-12-11 10:00:00');
        $this->assertSame(2, $this->heldDays($two));

        $before = $this->taken($assignee, $monday);
        $this->activity($before, 'On Hold Date', '2026-12-01 10:00:00');
        $this->activity($before, 'Resumed Date', '2026-12-04 10:00:00');
        $this->assertSame(0, $this->heldDays($before));

        $open = $this->taken($assignee, $monday, 'Pending');
        $this->activity($open, 'On Hold Date', '2026-12-08 10:00:00');
        Carbon::setTestNow('2026-12-10 08:00:00');
        $this->assertSame(2, $this->heldDays($open));
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->assertSame(3, $this->heldDays($open));
    }

    public function test_the_due_date_moves_by_the_held_working_days_and_promote_overdue_follows_it(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee, '2026-12-07 09:00:00');
        $this->assertEquals(Carbon::parse('2026-12-10'), $ticket->fresh(['priority', 'dateActivities.dateCategory'])->dueAt());

        $this->activity($ticket, 'On Hold Date', '2026-12-08 10:00:00');
        $this->activity($ticket, 'Resumed Date', '2026-12-11 10:00:00');

        $this->assertSame(3, $this->heldDays($ticket));
        $this->assertEquals(Carbon::parse('2026-12-15'), $ticket->fresh(['priority', 'dateActivities.dateCategory'])->dueAt());

        Carbon::setTestNow('2026-12-14 09:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('In-progress', $this->label($ticket));

        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Overdue', $this->label($ticket));
    }

    public function test_promote_overdue_skips_a_pending_ticket_and_marks_it_after_the_resume(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee, '2026-12-07 09:00:00', 'Pending');
        $this->activity($ticket, 'On Hold Date', '2026-12-07 10:00:00');
        Carbon::setTestNow('2026-12-30 09:00:00');

        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Pending', $this->label($ticket));

        // The 17 working days spent on hold are given back, so the resume does not make it overdue.
        $this->actingAsUser($assignee);
        $this->resume($ticket)->assertOk();
        $this->assertSame('In-progress', $this->label($ticket));

        Carbon::setTestNow('2027-01-04 09:00:00');
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
        $this->assertSame('Overdue', $this->label($ticket));
    }

    // ------------------------------------------------------------- payloads, counts, track, reports

    public function test_rows_and_the_detail_carry_on_hold_days_and_the_can_flags(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $other = $this->taken($this->staff('Other', 'Staff'));

        $row = fn () => collect($this->getJson('/api/getDepartmentTickets')->assertOk()->json('result.ticket.data'))->firstWhere('id', $ticket->id);

        $this->actingAsUser($assignee);
        $this->assertSame(['on_hold_days' => 0, 'can_hold' => true, 'can_resume' => false], array_intersect_key($row(), array_flip(['on_hold_days', 'can_hold', 'can_resume'])));
        $this->getJson("/api/tickets/{$ticket->id}")->assertOk()->assertJsonPath('result.ticket.can_hold', true)->assertJsonPath('result.ticket.hold', null)->assertJsonPath('result.ticket.on_hold_days', 0);

        $this->hold($ticket)->assertOk();
        $this->assertSame(['can_hold' => false, 'can_resume' => true], array_intersect_key($row(), array_flip(['can_hold', 'can_resume'])));
        $this->assertSame('Pending', $row()['status']);

        $this->actingAsUser($this->staff('Other', 'Staff'));
        $this->assertSame(['can_hold' => false, 'can_resume' => false], array_intersect_key($row(), array_flip(['can_hold', 'can_resume'])));
        $this->getJson("/api/tickets/{$ticket->id}")->assertOk()->assertJsonPath('result.ticket.can_resume', false);

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->assertSame(['can_hold' => false, 'can_resume' => false], array_intersect_key($row(), array_flip(['can_hold', 'can_resume'])));

        $this->actingAsAdmin($this->sectionHead());
        $this->assertTrue($row()['can_resume']);
        $this->assertTrue(collect($this->getJson('/api/getDepartmentTickets')->json('result.ticket.data'))->firstWhere('id', $other->id)['can_hold']);
    }

    public function test_the_list_counts_and_the_dashboard_include_pending(): void
    {
        $assignee = $this->staff();
        $this->actingAsUser($assignee);
        $this->hold($this->taken($assignee))->assertOk();
        $this->taken($assignee);

        $counts = collect($this->getJson('/api/getDepartmentTickets')->assertOk()->json('result.status_counts'))->pluck('count', 'label');
        $this->assertSame(1, $counts['Pending']);
        $this->assertSame(1, $counts['In-progress']);
        $this->assertSame(2, $counts['All']);

        $pendingId = Status::where('label', 'Pending')->value('id');
        $filtered = $this->getJson('/api/getDepartmentTickets?status_id='.$pendingId)->assertOk()->json('result.ticket.data');
        $this->assertCount(1, $filtered);

        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('result.overview.pending', 1)->assertJsonPath('result.overview.in_progress', 1);
    }

    public function test_the_public_track_flags_a_ticket_on_hold_without_the_reason(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);

        $this->postJson('/api/track', ['ticket_number' => $ticket->ticket_number])->assertOk()->assertJsonPath('result.ticket.on_hold', false);

        $this->actingAsUser($assignee);
        $this->hold($ticket, ['reason' => 'Secret reason here', 'expected_date' => now()->addDay()->toDateString()])->assertOk();

        $response = $this->postJson('/api/track', ['ticket_number' => $ticket->ticket_number])->assertOk()
            ->assertJsonPath('result.ticket.status', 'Pending')
            ->assertJsonPath('result.ticket.on_hold', true);
        $this->assertStringNotContainsString('Secret reason here', $response->getContent());
    }

    public function test_a_pending_ticket_is_in_the_consolidated_report_as_neither_completed_nor_overdue(): void
    {
        $assignee = $this->staff();
        $ticket = $this->taken($assignee);
        $this->actingAsUser($assignee);
        $this->hold($ticket)->assertOk();

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $range = http_build_query(['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]);
        $result = $this->getJson('/api/reports/consolidated?'.$range)->assertOk()->json('result');

        $row = collect($result['tickets']['data'])->firstWhere('id', $ticket->id);
        $this->assertSame('Pending', $row['status']);
        $this->assertFalse($row['is_overdue']);
        $this->assertNull($row['completed_at']);
        $this->assertSame(0, $result['summary']['completed']);
        $this->assertSame(0, $result['summary']['overdue']);
        $this->assertSame(1, collect($result['breakdowns']['by_status'])->firstWhere('label', 'Pending')['count']);
    }
}
