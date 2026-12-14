<?php

namespace Tests\Feature\Tickets;

use App\Http\Controllers\AccomplishmentReportController;
use App\Mail\TicketCompletionMail;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\ApiTestCase;

/**
 * Changing the assigned personnel as a Section Head: permissions, the allowed statuses, validation, the
 * audit row, and that the credit of a finished ticket moves in the Accomplishment Report, the
 * Consolidated Report and the dashboard while the status, dates and emails stay as they were.
 */
class ReassignTicketTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['tickets.requestor_portal_url' => 'http://portal.test']);
    }

    private function asHead(): User
    {
        return $this->actingAsAdmin(User::factory()->departmentHead()->inDepartment($this->itDepartment())->create(['first_name' => 'Hanna', 'last_name' => 'Head']));
    }

    private function staff(string $first, string $last): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => $last]);
    }

    private function takenTicket(User $assignee, ?string $status = null): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($assignee)->create(['requester_email' => 'juan@hospital.test']);

        if ($status !== null) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
        }

        return $ticket;
    }

    /**
     * Completes the ticket as its assignee (Pending Confirmation) and returns the emailed link token.
     */
    private function complete(Ticket $ticket, User $assignee): string
    {
        Sanctum::actingAs($assignee);
        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the faulty power supply.'])->assertOk();
        $url = Mail::sent(TicketCompletionMail::class)->last()->url;

        return substr($url, strrpos($url, '/') + 1);
    }

    private function reassign(Ticket $ticket, array $body)
    {
        return $this->patchJson("/api/tickets/{$ticket->id}/assignee", $body);
    }

    /**
     * @return list<string>
     */
    private function accomplishmentNumbers(User $user): array
    {
        $method = new ReflectionMethod(AccomplishmentReportController::class, 'actionsTaken');

        return $method->invoke(new AccomplishmentReportController, $user->id, Carbon::now()->subDay(), Carbon::now()->addDay())
            ->pluck('ticket_number')->all();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function consolidatedByStaff(): array
    {
        $range = http_build_query(['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]);

        return array_column($this->getJson('/api/reports/consolidated?'.$range)->assertOk()->json('result.breakdowns.by_staff'), null, 'name');
    }

    // ------------------------------------------------------------- permissions

    public function test_a_guest_gets_401(): void
    {
        $ticket = $this->takenTicket($this->staff('Old', 'Tech'));

        $this->reassign($ticket, ['user_id' => $this->staff('New', 'Tech')->id])->assertUnauthorized();
    }

    public function test_normal_users_and_section_secretaries_get_403(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Tech');
        $ticket = $this->takenTicket($old);

        $this->actingAsUser($old);
        $this->reassign($ticket, ['user_id' => $new->id])->assertForbidden()->assertJsonPath('success', false);

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->reassign($ticket, ['user_id' => $new->id])->assertForbidden();

        $this->assertSame($old->id, (int) $ticket->fresh()->assigned_user);
    }

    public function test_the_admin_gate_is_global_so_a_head_of_another_department_may_reassign(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Tech');
        $ticket = $this->takenTicket($old);
        $this->actingAsAdmin(User::factory()->departmentHead()->inDepartment($this->engineeringDepartment())->create());

        $this->reassign($ticket, ['user_id' => $new->id])->assertOk();
    }

    public function test_an_unknown_or_deleted_ticket_answers_404(): void
    {
        $this->asHead();
        $new = $this->staff('New', 'Tech');
        $ticket = $this->takenTicket($this->staff('Old', 'Tech'));
        $ticket->delete();

        $this->patchJson('/api/tickets/999999/assignee', ['user_id' => $new->id])->assertNotFound();
        $this->reassign($ticket, ['user_id' => $new->id])->assertNotFound();
    }

    // ------------------------------------------------------------- statuses

    public function test_in_progress_and_overdue_tickets_can_be_reassigned(): void
    {
        $this->asHead();
        $new = $this->staff('New', 'Tech');

        foreach (['In-progress', 'Overdue'] as $status) {
            $ticket = $this->takenTicket($this->staff('Old', 'Tech'), $status);

            $this->reassign($ticket, ['user_id' => $new->id])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('message', 'Assigned personnel changed')
                ->assertJsonPath('result.ticket.id', $ticket->id)
                ->assertJsonPath('result.ticket.status.label', $status)
                ->assertJsonPath('result.ticket.assignee.id', $new->id);

            $this->assertSame($new->id, (int) $ticket->fresh()->assigned_user);
        }
    }

    public function test_an_open_ticket_answers_409_use_assign(): void
    {
        $this->asHead();
        $ticket = $this->openItTicket();

        $this->reassign($ticket, ['user_id' => $this->staff('New', 'Tech')->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Use Assign for an open ticket.');
    }

    public function test_false_alarm_blank_and_void_tickets_answer_409(): void
    {
        $this->asHead();
        $new = $this->staff('New', 'Tech');

        foreach (['False Alarm' => 'A false-alarm ticket cannot be reassigned.', 'Blank' => 'A blank or void job order cannot be reassigned. Fill it in first.', 'Void' => 'A blank or void job order cannot be reassigned. Fill it in first.'] as $status => $message) {
            $ticket = $this->takenTicket($this->staff('Old', 'Tech'), $status);

            $this->reassign($ticket, ['user_id' => $new->id])->assertStatus(409)->assertJsonPath('message', $message);
        }
    }

    // ------------------------------------------------------------- validation

    public function test_user_id_and_reason_are_validated(): void
    {
        $this->asHead();
        $old = $this->staff('Old', 'Tech');
        $ticket = $this->takenTicket($old);

        $this->reassign($ticket, [])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

        $inactive = User::factory()->inDepartment($this->itDepartment())->inactive()->create();
        $this->reassign($ticket, ['user_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

        $other = User::factory()->inDepartment($this->engineeringDepartment())->create();
        $this->reassign($ticket, ['user_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

        $this->reassign($ticket, ['user_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

        $this->reassign($ticket, ['user_id' => $old->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', 'Already assigned to this person.');

        $this->reassign($ticket, ['user_id' => $this->staff('New', 'Tech')->id, 'reason' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame($old->id, (int) $ticket->fresh()->assigned_user);
    }

    // ------------------------------------------------------------- effect and audit

    public function test_the_assigned_activity_follows_and_the_audit_row_has_the_exact_remarks(): void
    {
        $head = $this->asHead();
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Person');
        $ticket = $this->takenTicket($old);

        $response = $this->reassign($ticket, ['user_id' => $new->id, 'reason' => '  Old is on leave  '])->assertOk();

        $assigned = TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 2)->get();
        $this->assertCount(1, $assigned);
        $this->assertSame($new->id, (int) $assigned->first()->user_id);

        $audit = collect($response->json('result.ticket.timeline'))->firstWhere('category', 'Reassigned Date');
        $this->assertSame([
            'id' => $audit['id'],
            'category' => 'Reassigned Date',
            'user' => 'Hanna Head',
            'remarks' => 'Reassigned from Old Tech to New Person. Reason: Old is on leave',
            'created_at' => $audit['created_at'],
        ], $audit);
        $this->assertNotNull($audit['created_at']);
        $this->assertSame($head->id, (int) TicketDateActivity::findOrFail($audit['id'])->user_id);

        // The timeline of GET /tickets/{ticket} carries it too.
        $detail = collect($this->getJson("/api/tickets/{$ticket->id}")->assertOk()->json('result.ticket.timeline'))->firstWhere('category', 'Reassigned Date');
        $this->assertSame($audit['remarks'], $detail['remarks']);
    }

    public function test_without_a_reason_the_remarks_have_no_reason_part_and_a_blank_reason_is_null(): void
    {
        $this->asHead();
        $ticket = $this->takenTicket($this->staff('Old', 'Tech'));
        $new = $this->staff('New', 'Person');

        $response = $this->reassign($ticket, ['user_id' => $new->id, 'reason' => '   '])->assertOk();

        $audit = collect($response->json('result.ticket.timeline'))->firstWhere('category', 'Reassigned Date');
        $this->assertSame('Reassigned from Old Tech to New Person', $audit['remarks']);
    }

    public function test_each_reassignment_adds_an_audit_row_and_does_not_disturb_the_sla_clock(): void
    {
        $this->asHead();
        $ticket = $this->takenTicket($this->staff('Old', 'Tech'));
        $ticket->load('dateActivities.dateCategory');
        $clock = $ticket->clockStartedAt();
        $due = $ticket->dueAt();

        $this->reassign($ticket, ['user_id' => $this->staff('Second', 'Tech')->id])->assertOk();
        $this->reassign($ticket, ['user_id' => $this->staff('Third', 'Tech')->id])->assertOk();

        $fresh = $ticket->fresh()->load('dateActivities.dateCategory');
        $this->assertSame(2, $fresh->dateActivities->filter(fn ($a) => $a->dateCategory?->category === 'Reassigned Date')->count());
        $this->assertEquals($clock, $fresh->clockStartedAt());
        $this->assertEquals($due, $fresh->dueAt());
    }

    // ------------------------------------------------------------- finished tickets

    public function test_the_new_lead_is_credited_for_a_pending_confirmation_ticket_and_the_old_lead_keeps_credit_as_a_buddy(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Person');
        $ticket = $this->takenTicket($old);
        $token = $this->complete($ticket, $old);
        $confirmation = TicketConfirmation::where('ticket_id', $ticket->id)->firstOrFail();
        $statusBefore = $ticket->fresh()->status_id;
        $completedAt = TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 3)->value('created_at');

        $this->assertSame([$ticket->ticket_number], $this->accomplishmentNumbers($old));

        $this->asHead();
        Mail::fake();
        $this->reassign($ticket, ['user_id' => $new->id])->assertOk()->assertJsonPath('result.ticket.status.label', 'Pending Confirmation');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame($statusBefore, $ticket->fresh()->status_id);
        $this->assertEquals($completedAt, TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 3)->value('created_at'));
        $this->assertSame($new->id, (int) TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 3)->value('user_id'));
        $this->assertSame($new->id, (int) $confirmation->fresh()->completed_by);
        $this->assertSame('pending', $confirmation->fresh()->state);
        $this->assertEquals($confirmation->expires_at, $confirmation->fresh()->expires_at);
        // The replaced lead stays on the ticket as a buddy, and a buddy is credited like the lead.
        $this->assertSame([$ticket->ticket_number], $this->accomplishmentNumbers($old));
        $this->assertSame([$ticket->ticket_number], $this->accomplishmentNumbers($new));

        // The emailed link still works.
        $this->getJson("/api/confirm/{$token}")->assertOk()->assertJsonPath('result.confirmation.state', 'pending');
    }

    public function test_the_new_lead_is_credited_for_a_completed_ticket_in_every_report_and_the_old_lead_stays_credited_as_a_buddy(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Person');
        $ticket = $this->takenTicket($old);
        $token = $this->complete($ticket, $old);
        $this->postJson("/api/confirm/{$token}/confirm")->assertOk();
        $this->assertSame('Completed', $ticket->fresh()->ticketStatus->label);

        $this->asHead();
        $before = $this->consolidatedByStaff();
        $this->assertSame(1, $before['Old Tech']['completed']);
        $this->assertArrayNotHasKey('New Person', $before);

        $this->reassign($ticket, ['user_id' => $new->id])->assertOk()->assertJsonPath('result.ticket.status.label', 'Completed');

        $after = $this->consolidatedByStaff();
        $this->assertSame(1, $after['Old Tech']['completed']);
        $this->assertSame(1, $after['New Person']['completed']);
        $this->assertSame([$ticket->ticket_number], $this->accomplishmentNumbers($old));
        $this->assertSame([$ticket->ticket_number], $this->accomplishmentNumbers($new));

        $performers = array_column($this->getJson('/api/dashboard')->assertOk()->json('result.top_performers'), 'name');
        $this->assertContains('New Person', $performers);
        $this->assertContains('Old Tech', $performers);
    }

    public function test_an_earlier_completion_cycle_is_left_alone(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Person');
        $ticket = $this->takenTicket($old);

        $token = $this->complete($ticket, $old);
        $this->postJson("/api/confirm/{$token}/dispute", ['reason' => 'Still broken'])->assertOk();
        $this->complete($ticket, $old);

        $firstConfirmation = TicketConfirmation::where('ticket_id', $ticket->id)->orderBy('id')->firstOrFail();
        $secondConfirmation = TicketConfirmation::where('ticket_id', $ticket->id)->orderByDesc('id')->firstOrFail();
        $completedActivities = TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 3)->orderBy('id')->get();
        $this->assertCount(2, $completedActivities);

        $this->asHead();
        $this->reassign($ticket, ['user_id' => $new->id])->assertOk();

        $this->assertSame($old->id, (int) $firstConfirmation->fresh()->completed_by);
        $this->assertSame($new->id, (int) $secondConfirmation->fresh()->completed_by);
        $this->assertSame($old->id, (int) $completedActivities[0]->fresh()->user_id);
        $this->assertSame($new->id, (int) $completedActivities[1]->fresh()->user_id);
    }

    public function test_reassigning_an_unfinished_ticket_leaves_earlier_completions_untouched(): void
    {
        $old = $this->staff('Old', 'Tech');
        $new = $this->staff('New', 'Person');
        $ticket = $this->takenTicket($old);
        $token = $this->complete($ticket, $old);
        $this->postJson("/api/confirm/{$token}/dispute", ['reason' => 'Still broken'])->assertOk();
        $this->assertSame('In-progress', $ticket->fresh()->ticketStatus->label);

        $this->asHead();
        $this->reassign($ticket, ['user_id' => $new->id])->assertOk();

        $this->assertSame($old->id, (int) TicketConfirmation::where('ticket_id', $ticket->id)->value('completed_by'));
        $this->assertSame($old->id, (int) TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 3)->value('user_id'));
    }

    public function test_the_new_category_does_not_break_the_detail_clock_or_the_reports(): void
    {
        $old = $this->staff('Old', 'Tech');
        $ticket = $this->takenTicket($old);
        $this->asHead();
        $this->reassign($ticket, ['user_id' => $this->staff('New', 'Person')->id])->assertOk();

        $this->getJson("/api/tickets/{$ticket->id}")->assertOk()->assertJsonPath('result.ticket.status.label', 'In-progress');
        $this->getJson('/api/getDepartmentTickets')->assertOk();
        $this->consolidatedByStaff();
        $this->assertNotNull($ticket->fresh()->load('dateActivities.dateCategory')->clockStartedAt());
        $this->artisan('tickets:promote-overdue')->assertSuccessful();
    }
}
