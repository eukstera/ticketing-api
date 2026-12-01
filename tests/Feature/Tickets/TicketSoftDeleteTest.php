<?php

namespace Tests\Feature\Tickets;

use App\Mail\TicketCompletionMail;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketMailLog;
use App\Models\User;
use App\Services\TicketNumberGenerator;
use Database\Factories\TicketFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\ApiTestCase;

/**
 * Soft delete by a Section Head: who may delete and restore, the deleted list, and that a deleted
 * ticket disappears from every list, count, report, the public track and the emailed link.
 */
class TicketSoftDeleteTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['tickets.requestor_portal_url' => 'http://portal.test']);
    }

    private function asHead(): User
    {
        return $this->actingAsAdmin(User::factory()->departmentHead()->inDepartment($this->itDepartment())->create());
    }

    private function deleteTicket(Ticket $ticket, array $body = [])
    {
        return $this->deleteJson("/api/tickets/{$ticket->id}", $body);
    }

    /**
     * @return list<int>
     */
    private function listedIds(): array
    {
        return array_column($this->getJson('/api/getDepartmentTickets')->assertOk()->json('result.ticket.data'), 'id');
    }

    /**
     * Completes a taken ticket as its assignee, which emails the confirmation link, and returns the link token.
     */
    private function completedWithLink(): array
    {
        $assignee = $this->itUser();
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($assignee)->create(['requester_email' => 'juan@hospital.test']);
        Sanctum::actingAs($assignee);
        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the faulty power supply.'])->assertOk();
        $url = Mail::sent(TicketCompletionMail::class)->last()->url;

        return [$ticket, substr($url, strrpos($url, '/') + 1)];
    }

    public function test_a_section_head_soft_deletes_a_ticket_and_the_row_stays(): void
    {
        $head = $this->asHead();
        $ticket = $this->openItTicket();

        $this->deleteTicket($ticket, ['reason' => '  Dummy ticket  '])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Ticket deleted');

        $this->assertNull(Ticket::find($ticket->id));
        $row = Ticket::withTrashed()->findOrFail($ticket->id);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame($head->id, (int) $row->deleted_by);
        $this->assertSame('Dummy ticket', $row->delete_reason);
    }

    public function test_the_reason_is_optional_and_limited_to_255_characters(): void
    {
        $this->asHead();

        $this->deleteTicket($this->openItTicket())->assertOk();
        $this->deleteTicket($this->openItTicket(), ['reason' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_any_status_can_be_deleted(): void
    {
        $this->asHead();
        $assigned = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($this->itUser())->create();

        $this->deleteTicket($assigned)->assertOk();
        $this->assertSoftDeleted('tickets', ['id' => $assigned->id]);
    }

    public function test_normal_users_and_section_secretaries_get_403(): void
    {
        $ticket = $this->openItTicket();

        $this->actingAsUser($this->itUser());
        $this->deleteTicket($ticket)->assertForbidden()->assertJsonPath('success', false);
        $this->postJson("/api/tickets/{$ticket->id}/restore")->assertForbidden();
        $this->getJson('/api/admin/deleted-tickets')->assertForbidden();

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->deleteTicket($ticket)->assertForbidden()->assertJsonPath('success', false);

        $this->assertNotSoftDeleted('tickets', ['id' => $ticket->id]);
    }

    public function test_requires_authentication(): void
    {
        $this->deleteTicket($this->openItTicket())->assertUnauthorized();
    }

    public function test_an_unknown_or_already_deleted_ticket_answers_404(): void
    {
        $this->asHead();
        $ticket = $this->openItTicket();

        $this->deleteJson('/api/tickets/999999')->assertNotFound();
        $this->deleteTicket($ticket)->assertOk();
        $this->deleteTicket($ticket)->assertNotFound();
    }

    public function test_restore_brings_the_ticket_back_and_clears_the_columns(): void
    {
        $this->asHead();
        $ticket = $this->openItTicket();
        $this->deleteTicket($ticket, ['reason' => 'Test'])->assertOk();

        $this->postJson("/api/tickets/{$ticket->id}/restore")
            ->assertOk()
            ->assertJsonPath('message', 'Ticket restored');

        $row = Ticket::findOrFail($ticket->id);
        $this->assertNull($row->deleted_at);
        $this->assertNull($row->deleted_by);
        $this->assertNull($row->delete_reason);
        $this->assertContains($ticket->id, $this->listedIds());
    }

    public function test_restore_answers_404_for_a_ticket_that_is_not_deleted_or_unknown(): void
    {
        $this->asHead();
        $ticket = $this->openItTicket();

        $this->postJson("/api/tickets/{$ticket->id}/restore")->assertNotFound();
        $this->postJson('/api/tickets/999999/restore')->assertNotFound();
    }

    public function test_the_deleted_list_shows_the_documented_fields_and_searches_the_number(): void
    {
        $head = $this->asHead();
        $deleted = $this->openItTicket();
        $other = $this->openItTicket();
        $kept = $this->openItTicket();
        $this->deleteTicket($deleted, ['reason' => 'Dummy'])->assertOk();
        $this->deleteTicket($other)->assertOk();

        $rows = $this->getJson('/api/admin/deleted-tickets')
            ->assertOk()
            ->assertJsonStructure(['result' => ['tickets' => ['data', 'current_page', 'total']]])
            ->json('result.tickets.data');

        $this->assertEqualsCanonicalizing([$deleted->id, $other->id], array_column($rows, 'id'));
        $row = collect($rows)->firstWhere('id', $deleted->id);
        $this->assertSame($deleted->ticket_number, $row['ticket_number']);
        $this->assertSame('Open', $row['status']);
        $this->assertSame($this->itDepartment()->department, $row['department']);
        $this->assertSame(trim($head->first_name.' '.$head->last_name), $row['deleted_by_name']);
        $this->assertSame('Dummy', $row['delete_reason']);
        $this->assertNotNull($row['deleted_at']);
        $this->assertArrayHasKey('requested_at', $row);
        $this->assertNotContains($kept->id, array_column($rows, 'id'));

        $found = $this->getJson('/api/admin/deleted-tickets?search='.urlencode($deleted->ticket_number))->assertOk()->json('result.tickets.data');
        $this->assertSame([$deleted->id], array_column($found, 'id'));
    }

    public function test_a_deleted_ticket_vanishes_from_lists_counts_dashboard_and_detail(): void
    {
        $this->asHead();
        $kept = $this->openItTicket();
        $deleted = $this->openItTicket();

        $before = $this->getJson('/api/dashboard')->assertOk()->json('result.overview.open');
        $this->deleteTicket($deleted)->assertOk();

        $this->assertSame([$kept->id], $this->listedIds());
        $this->assertSame($before - 1, $this->getJson('/api/dashboard')->json('result.overview.open'));
        $this->getJson("/api/tickets/{$deleted->id}")->assertNotFound();
        $this->getJson("/api/tickets/{$deleted->id}/comments")->assertNotFound();
        $this->assertSame([$kept->id], array_column($this->getJson('/api/tickets/new?after_id=0')->assertOk()->json('result.tickets'), 'id'));
    }

    public function test_a_deleted_ticket_is_not_in_the_consolidated_report(): void
    {
        $this->asHead();
        $kept = $this->openItTicket();
        $deleted = $this->openItTicket();
        $this->deleteTicket($deleted)->assertOk();

        $range = http_build_query(['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]);
        $numbers = array_column($this->getJson('/api/reports/consolidated?'.$range)->assertOk()->json('result.tickets.data'), 'ticket_number');

        $this->assertNotContains($deleted->ticket_number, $numbers);
        $this->assertContains($kept->ticket_number, $numbers);
    }

    public function test_a_deleted_ticket_cannot_be_tracked(): void
    {
        $this->asHead();
        $ticket = $this->openItTicket();
        $payload = ['ticket_number' => $ticket->ticket_number];

        $this->postJson('/api/track', $payload)->assertOk();
        $this->deleteTicket($ticket)->assertOk();
        $this->postJson('/api/track', $payload)->assertNotFound();
    }

    public function test_the_emailed_confirmation_link_of_a_deleted_ticket_answers_404_and_works_again_on_restore(): void
    {
        [$ticket, $token] = $this->completedWithLink();
        $this->getJson("/api/confirm/{$token}")->assertOk();

        $this->asHead();
        $this->deleteTicket($ticket)->assertOk();

        $this->getJson("/api/confirm/{$token}")->assertNotFound();
        $this->postJson("/api/confirm/{$token}/confirm")->assertNotFound();
        $this->postJson("/api/confirm/{$token}/dispute", ['reason' => 'Still broken'])->assertNotFound();

        $this->postJson("/api/tickets/{$ticket->id}/restore")->assertOk();
        $this->getJson("/api/confirm/{$token}")->assertOk();
    }

    public function test_the_scheduled_commands_skip_deleted_tickets(): void
    {
        [$ticket] = $this->completedWithLink();
        $this->asHead();
        $this->deleteTicket($ticket)->assertOk();

        TicketMailLog::query()->update(['status' => 'failed', 'attempts' => 1, 'sent_at' => null, 'next_attempt_at' => now()->subMinute()]);
        TicketConfirmation::query()->update(['expires_at' => now()->subMinute()]);
        Mail::fake();

        $this->artisan('tickets:retry-mail')->assertSuccessful();
        $this->artisan('tickets:auto-close-confirmations')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('failed', TicketMailLog::query()->firstOrFail()->status);
        $this->assertSame('pending', TicketConfirmation::query()->firstOrFail()->state);
    }

    public function test_a_deleted_ticket_number_is_never_reused(): void
    {
        $this->asHead();
        $first = $this->openItTicket();
        $this->deleteTicket($first)->assertOk();

        $generator = app(TicketNumberGenerator::class);
        $this->assertNotSame($first->ticket_number, $generator->generate());

        // A counter row created later is seeded from the deleted tickets too.
        DB::table('ticket_sequences')->delete();
        $month = now()->format('m');
        $year = now()->format('Y');
        TicketFactory::new()->forDepartment($this->itDepartment())->create(['ticket_number' => "{$month}-99999-{$year}", 'deleted_at' => now()]);

        $this->assertSame("{$month}-100000-{$year}", $generator->generate());
    }
}
