<?php

namespace Tests\Feature\Tickets;

use App\Models\HelpEvent;
use App\Models\HelpRequest;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketHandler;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Facades\Mail;
use Tests\ApiTestCase;

/**
 * The buddy system: help requests (ask, cancel, accept, the race), buddies (add, remove, leave, the cap),
 * the help alarm feed (who sees what, cursor), the rights of a buddy (also a Section Secretary), my tickets,
 * the change of lead, the auto-cancel, buddy_ids on create and assign, the list filters and the payload fields.
 */
class BuddySystemTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function staff(string $first = 'Anna'): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => 'Tech']);
    }

    private function sectionHead(): User
    {
        return User::factory()->departmentHead()->inDepartment($this->itDepartment())->create(['first_name' => 'Hanna', 'last_name' => 'Head']);
    }

    private function secretary(): User
    {
        return User::factory()->encoder()->inDepartment($this->itDepartment())->create(['first_name' => 'Sam', 'last_name' => 'Secretary']);
    }

    private function ticket(User $lead, ?string $status = null): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($lead)->create();

        if ($status !== null) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
        }

        return $ticket;
    }

    private function buddy(Ticket $ticket, User $user, string $via = 'assigned'): void
    {
        TicketHandler::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'added_via' => $via]);
    }

    private function ask(Ticket $ticket, array $body = [])
    {
        return $this->postJson("/api/tickets/{$ticket->id}/help-requests", $body);
    }

    private function names(array $json): array
    {
        return array_column($json, 'name');
    }

    // ------------------------------------------------------------- ask for help

    public function test_the_lead_asks_for_help_and_the_request_is_recorded(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $ticket = $this->ticket($lead);

        $response = $this->ask($ticket, ['note' => 'Need a second pair of hands'])->assertCreated();

        $response->assertJsonPath('result.help_request.note', 'Need a second pair of hands')
            ->assertJsonPath('result.help_request.requested_by.id', $lead->id)
            ->assertJsonPath('result.help_request.requested_by.name', 'Anna Tech')
            ->assertJsonPath('result.ticket.open_help_request.id', $response->json('result.help_request.id'))
            ->assertJsonPath('success', true);
        $this->assertNotNull($response->json('result.help_request.created_at'));

        $entry = TicketDateActivity::where('ticket_id', $ticket->id)->whereHas('dateCategory', fn ($q) => $q->where('category', 'Help Requested Date'))->first();
        $this->assertSame($lead->id, (int) $entry->user_id);
        $this->assertSame('Need a second pair of hands', $entry->remarks);
        $this->assertDatabaseHas('help_events', ['type' => 'help_requested', 'ticket_id' => $ticket->id, 'actor_id' => $lead->id, 'department_id' => $this->itDepartment()->id]);
    }

    public function test_the_note_is_optional_and_limited_to_255_characters(): void
    {
        $lead = $this->actingAsUser($this->staff());

        $this->ask($this->ticket($lead), ['note' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->ask($this->ticket($lead), ['note' => str_repeat('a', 255)])->assertCreated();

        $plain = $this->ask($this->ticket($lead))->assertCreated();
        $this->assertNull($plain->json('result.help_request.note'));
        $this->assertNull(TicketDateActivity::where('ticket_id', $plain->json('result.ticket.id'))->whereHas('dateCategory', fn ($q) => $q->where('category', 'Help Requested Date'))->first()->remarks);
    }

    public function test_only_the_lead_may_ask_for_help(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $buddy = $this->staff('Ben');
        $this->buddy($ticket, $buddy);

        foreach ([$buddy, $this->sectionHead(), $this->staff('Other')] as $other) {
            $this->actingAsUser($other);
            $this->ask($ticket)->assertForbidden();
        }

        $this->assertSame(0, HelpRequest::count());
        $this->getJson('/api/help-events')->assertOk();
        $this->postJson('/api/tickets/9999/help-requests')->assertNotFound();
    }

    public function test_help_can_only_be_asked_while_the_ticket_is_being_worked_on_and_once_at_a_time(): void
    {
        $lead = $this->actingAsUser($this->staff());

        foreach (['In-progress', 'Overdue', 'Pending'] as $status) {
            $this->ask($this->ticket($lead, $status))->assertCreated();
        }

        foreach (['Completed', 'Pending Confirmation', 'False Alarm'] as $status) {
            $this->ask($this->ticket($lead, $status))->assertStatus(409);
        }

        $ticket = $this->ticket($lead);
        $this->ask($ticket)->assertCreated();
        $this->ask($ticket)->assertStatus(409)->assertJsonPath('message', 'A help request is already open.');
        $this->assertSame(1, HelpRequest::where('ticket_id', $ticket->id)->count());
    }

    public function test_a_deleted_ticket_is_not_found(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $ticket = $this->ticket($lead);
        $ticket->delete();

        $this->ask($ticket)->assertNotFound();
    }

    // ------------------------------------------------------------- cancel

    public function test_the_lead_or_a_section_head_cancels_an_open_request(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $ticket = $this->ticket($lead);
        $rid = $this->ask($ticket)->json('result.help_request.id');

        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/{$rid}")->assertOk()->assertJsonPath('result.ticket.open_help_request', null);
        $this->assertSame('cancelled', HelpRequest::find($rid)->status);

        $rid = $this->ask($ticket)->json('result.help_request.id');
        $this->actingAsUser($this->sectionHead());
        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/{$rid}")->assertOk();
        $this->assertSame('cancelled', HelpRequest::find($rid)->status);
    }

    public function test_cancelling_is_refused_for_others_and_missing_requests_are_404(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $ticket = $this->ticket($lead);
        $other = $this->ticket($lead);
        $rid = $this->ask($ticket)->json('result.help_request.id');

        $this->actingAsUser($this->staff('Ben'));
        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/{$rid}")->assertForbidden();

        $this->actingAsUser($lead);
        $this->deleteJson("/api/tickets/{$other->id}/help-requests/{$rid}")->assertNotFound();
        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/9999")->assertNotFound();
        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/{$rid}")->assertOk();
        $this->deleteJson("/api/tickets/{$ticket->id}/help-requests/{$rid}")->assertNotFound();
    }

    // ------------------------------------------------------------- accept

    public function test_a_colleague_accepts_and_becomes_a_buddy(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $this->actingAsUser($lead);
        $rid = $this->ask($ticket)->json('result.help_request.id');

        $ben = $this->actingAsUser($this->staff('Ben'));
        $response = $this->postJson("/api/help-requests/{$rid}/accept")->assertOk();

        $response->assertJsonPath('result.ticket.open_help_request', null);
        $handlers = $response->json('result.ticket.handlers');
        $this->assertSame(['lead', 'buddy'], array_column($handlers, 'role'));
        $this->assertSame([$lead->id, $ben->id], array_column($handlers, 'id'));
        $this->assertSame(['assigned', 'request'], array_column($handlers, 'added_via'));
        $this->assertNotNull($handlers[0]['added_at']);

        $this->assertDatabaseHas('ticket_handlers', ['ticket_id' => $ticket->id, 'user_id' => $ben->id, 'added_via' => 'request', 'help_request_id' => $rid]);
        $request = HelpRequest::find($rid);
        $this->assertSame('accepted', $request->status);
        $this->assertSame($ben->id, (int) $request->accepted_by);
        $this->assertNotNull($request->accepted_at);

        $entry = TicketDateActivity::where('ticket_id', $ticket->id)->whereHas('dateCategory', fn ($q) => $q->where('category', 'Helper Joined Date'))->first();
        $this->assertSame($ben->id, (int) $entry->user_id);
        $this->assertSame('Joined after a help request', $entry->remarks);
        $this->assertDatabaseHas('help_events', ['type' => 'help_accepted', 'ticket_id' => $ticket->id, 'target_user_id' => $lead->id, 'actor_id' => $ben->id]);
    }

    public function test_a_secretary_and_a_section_head_can_accept(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $first = $this->ticket($lead);
        $second = $this->ticket($lead);
        $r1 = $this->ask($first)->json('result.help_request.id');
        $r2 = $this->ask($second)->json('result.help_request.id');

        $this->actingAsUser($this->secretary());
        $this->postJson("/api/help-requests/{$r1}/accept")->assertOk();
        $this->actingAsUser($this->sectionHead());
        $this->postJson("/api/help-requests/{$r2}/accept")->assertOk();
    }

    public function test_who_may_not_accept(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $ticket = $this->ticket($lead);
        $rid = $this->ask($ticket)->json('result.help_request.id');
        $buddy = $this->staff('Ben');
        $this->buddy($ticket, $buddy);

        foreach ([$lead, $buddy, $this->engineeringUser(), User::factory()->inDepartment($this->itDepartment())->inactive()->create()] as $user) {
            $this->actingAsUser($user);
            $this->postJson("/api/help-requests/{$rid}/accept")->assertForbidden();
        }

        $this->actingAsUser($this->staff('Cy'));
        $this->postJson('/api/help-requests/9999/accept')->assertNotFound();
        $this->assertSame('open', HelpRequest::find($rid)->status);
    }

    public function test_the_first_accept_wins_and_a_closed_request_cannot_be_accepted(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $ticket = $this->ticket($lead);
        $rid = $this->ask($ticket)->json('result.help_request.id');

        $this->actingAsUser($this->staff('Ben'));
        $this->postJson("/api/help-requests/{$rid}/accept")->assertOk();

        $this->actingAsUser($this->staff('Cy'));
        $this->postJson("/api/help-requests/{$rid}/accept")->assertStatus(409)->assertJsonPath('message', 'Someone already accepted this request.');
        $this->assertSame(1, TicketHandler::where('ticket_id', $ticket->id)->count());

        $this->actingAsUser($lead);
        $other = $this->ticket($lead);
        $cancelled = $this->ask($other)->json('result.help_request.id');
        $this->deleteJson("/api/tickets/{$other->id}/help-requests/{$cancelled}")->assertOk();

        $this->actingAsUser($this->staff('Di'));
        $this->postJson("/api/help-requests/{$cancelled}/accept")->assertStatus(409)->assertJsonPath('message', 'This help request is no longer open.');
    }

    public function test_the_cap_stops_an_accept(): void
    {
        config(['tickets.max_buddies' => 2]);
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $ticket = $this->ticket($lead);
        $this->buddy($ticket, $this->staff('B1'));
        $this->buddy($ticket, $this->staff('B2'));
        $rid = $this->ask($ticket)->json('result.help_request.id');

        $this->actingAsUser($this->staff('B3'));
        $this->postJson("/api/help-requests/{$rid}/accept")->assertStatus(409);
        $this->assertSame(2, TicketHandler::where('ticket_id', $ticket->id)->count());
    }

    public function test_the_open_list_shows_what_the_caller_can_accept(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $ticket = $this->ticket($lead);
        $this->ask($ticket, ['note' => 'Cables']);
        $mine = $this->ticket($this->staff('Zed'));
        $joined = $this->ticket($lead);
        $this->ask($joined);

        $ben = $this->staff('Ben');
        $this->buddy($joined, $ben);
        $this->actingAsUser($ben);

        $response = $this->getJson('/api/help-requests/open')->assertOk();
        $rows = $response->json('result.help_requests');
        $this->assertSame([$ticket->id], array_column($rows, 'ticket_id'));
        $this->assertSame($ticket->ticket_number, $rows[0]['ticket_number']);
        $this->assertSame('Cables', $rows[0]['note']);
        $this->assertSame('Anna Tech', $rows[0]['requested_by']['name']);
        $this->assertArrayHasKey('priority', $rows[0]);
        $this->assertArrayHasKey('created_at', $rows[0]);

        $this->actingAsUser($lead);
        $this->assertSame([], $this->getJson('/api/help-requests/open')->json('result.help_requests'));
        $this->actingAsUser($this->engineeringUser());
        $this->assertSame([], $this->getJson('/api/help-requests/open')->json('result.help_requests'));
        $this->assertNotNull($mine);
    }

    public function test_completing_or_rejecting_the_ticket_cancels_its_open_request(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $done = $this->ticket($lead);
        $rejected = $this->ticket($lead);
        $rid1 = $this->ask($done)->json('result.help_request.id');
        $rid2 = $this->ask($rejected)->json('result.help_request.id');

        $this->postJson("/api/tickets/{$done->id}/complete", ['notes' => 'Replaced the cable.'])->assertOk();
        $this->postJson("/api/tickets/{$rejected->id}/false-alarm", ['reason' => 'Not a real fault'])->assertOk();

        $this->assertSame('cancelled', HelpRequest::find($rid1)->status);
        $this->assertSame('cancelled', HelpRequest::find($rid2)->status);

        $this->actingAsUser($this->staff('Ben'));
        $this->assertSame([], $this->getJson('/api/help-requests/open')->json('result.help_requests'));
        $this->postJson("/api/help-requests/{$rid1}/accept")->assertStatus(409);
    }

    // ------------------------------------------------------------- buddies

    public function test_a_section_head_adds_a_buddy(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $ben = $this->staff('Ben');
        $head = $this->actingAsUser($this->sectionHead());

        $response = $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $ben->id])->assertCreated();

        $handlers = $response->json('result.ticket.handlers');
        $this->assertSame([$lead->id, $ben->id], array_column($handlers, 'id'));
        $this->assertDatabaseHas('ticket_handlers', ['ticket_id' => $ticket->id, 'user_id' => $ben->id, 'added_via' => 'assigned', 'added_by' => $head->id]);
        $this->assertDatabaseHas('help_events', ['type' => 'added_as_helper', 'ticket_id' => $ticket->id, 'target_user_id' => $ben->id]);

        $entry = TicketDateActivity::where('ticket_id', $ticket->id)->whereHas('dateCategory', fn ($q) => $q->where('category', 'Helper Joined Date'))->first();
        $this->assertSame($ben->id, (int) $entry->user_id);
        $this->assertSame('Added by Hanna Head', $entry->remarks);
    }

    public function test_adding_a_buddy_is_validated(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $ben = $this->staff('Ben');
        $this->buddy($ticket, $ben);

        $this->actingAsUser($lead);
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $this->staff('Cy')->id])->assertForbidden();
        $this->actingAsUser($ben);
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $this->staff('Cy')->id])->assertForbidden();

        $this->actingAsUser($this->sectionHead());
        $this->postJson("/api/tickets/{$ticket->id}/buddies", [])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $lead->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $ben->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $this->engineeringUser()->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => User::factory()->inDepartment($this->itDepartment())->inactive()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => 99999])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/tickets/9999/buddies', ['user_id' => $ben->id])->assertNotFound();
        $this->assertSame(1, TicketHandler::count());

        // A Secretary may be added too.
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $this->secretary()->id])->assertCreated();
    }

    public function test_the_cap_and_the_status_limit_adding(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        for ($i = 0; $i < 5; $i++) {
            $this->buddy($ticket, $this->staff("B{$i}"));
        }

        $this->actingAsUser($this->sectionHead());
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $this->staff('Six')->id])->assertStatus(409);
        $this->assertSame(5, TicketHandler::count());

        foreach (['Completed', 'False Alarm', 'Pending Confirmation'] as $status) {
            $this->postJson('/api/tickets/'.$this->ticket($lead, $status)->id.'/buddies', ['user_id' => $this->staff('X')->id])->assertStatus(409);
        }

        foreach (['Overdue', 'Pending'] as $status) {
            $this->postJson('/api/tickets/'.$this->ticket($lead, $status)->id.'/buddies', ['user_id' => $this->staff('Y')->id])->assertCreated();
        }
    }

    public function test_a_section_head_removes_a_buddy_and_a_buddy_may_leave(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $ben = $this->staff('Ben');
        $cy = $this->staff('Cy');
        $this->buddy($ticket, $ben);
        $this->buddy($ticket, $cy);

        $head = $this->actingAsUser($this->sectionHead());
        $response = $this->deleteJson("/api/tickets/{$ticket->id}/buddies/{$ben->id}")->assertOk();
        $this->assertSame([$lead->id, $cy->id], array_column($response->json('result.ticket.handlers'), 'id'));

        $this->actingAsUser($cy);
        $this->deleteJson("/api/tickets/{$ticket->id}/buddies/{$cy->id}")->assertOk();

        $remarks = TicketDateActivity::where('ticket_id', $ticket->id)->whereHas('dateCategory', fn ($q) => $q->where('category', 'Helper Removed Date'))->orderBy('id')->get();
        $this->assertSame(['Ben Tech was removed by Hanna Head', 'Cy Tech left'], $remarks->pluck('remarks')->all());
        $this->assertSame($head->id, (int) $remarks[0]->user_id);
        $this->assertSame($cy->id, (int) $remarks[1]->user_id);
        $this->assertSame(0, TicketHandler::count());
    }

    public function test_removal_rules(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $ben = $this->staff('Ben');
        $this->buddy($ticket, $ben);

        $this->actingAsUser($this->staff('Other'));
        $this->deleteJson("/api/tickets/{$ticket->id}/buddies/{$ben->id}")->assertForbidden();
        $this->actingAsUser($lead);
        $this->deleteJson("/api/tickets/{$ticket->id}/buddies/{$ben->id}")->assertForbidden();
        $this->deleteJson("/api/tickets/{$ticket->id}/buddies/{$lead->id}")->assertNotFound();

        $this->actingAsUser($this->sectionHead());
        $this->deleteJson("/api/tickets/{$ticket->id}/buddies/99999")->assertNotFound();
        $this->deleteJson('/api/tickets/9999/buddies/1')->assertNotFound();
        $this->assertSame(1, TicketHandler::count());
    }

    // ------------------------------------------------------------- the help feed

    public function test_the_feed_tells_each_person_only_their_events(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $cy = $this->staff('Cy');
        $ticket = $this->ticket($lead);
        $this->buddy($ticket, $ben);
        $outsider = $this->engineeringUser();

        $this->actingAsUser($lead);
        $rid = $this->ask($ticket, ['note' => 'Cables'])->json('result.help_request.id');

        $first = function (User $user) {
            $this->actingAsUser($user);

            return $this->getJson('/api/help-events?after_id=0')->assertOk();
        };

        // The department except the lead and the buddies; never other departments.
        $seen = $first($cy);
        $seen->assertJsonPath('result.events.0.type', 'help_requested')
            ->assertJsonPath('result.events.0.alarm', true)
            ->assertJsonPath('result.events.0.ticket_id', $ticket->id)
            ->assertJsonPath('result.events.0.ticket_number', $ticket->ticket_number)
            ->assertJsonPath('result.events.0.actor_name', 'Anna Tech')
            ->assertJsonPath('result.events.0.note', 'Cables')
            ->assertJsonPath('result.events.0.help_request_id', $rid)
            ->assertJsonPath('result.has_more', false);
        $this->assertCount(1, $seen->json('result.events'));
        $this->assertSame($seen->json('result.events.0.id'), $seen->json('result.latest_id'));
        $this->assertSame([], $first($lead)->json('result.events'));
        $this->assertSame([], $first($ben)->json('result.events'));
        $this->assertSame([], $first($outsider)->json('result.events'));
        $this->assertCount(1, $first($this->secretary())->json('result.events'));
        $this->assertCount(1, $first($this->sectionHead())->json('result.events'));

        // Accepting tells the lead quietly.
        $this->actingAsUser($cy);
        $this->postJson("/api/help-requests/{$rid}/accept")->assertOk();
        $leadFeed = $first($lead);
        $this->assertSame(['help_accepted'], array_column($leadFeed->json('result.events'), 'type'));
        $this->assertFalse($leadFeed->json('result.events.0.alarm'));
        $this->assertSame('Cy Tech', $leadFeed->json('result.events.0.actor_name'));

        // Once accepted the request no longer rings anybody.
        $this->assertSame([], $first($this->staff('Late'))->json('result.events'));
    }

    public function test_adding_a_helper_rings_only_that_person(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $ben = $this->staff('Ben');
        $this->actingAsUser($this->sectionHead());
        $this->postJson("/api/tickets/{$ticket->id}/buddies", ['user_id' => $ben->id])->assertCreated();

        $this->actingAsUser($ben);
        $feed = $this->getJson('/api/help-events?after_id=0')->assertOk();
        $this->assertSame(['added_as_helper'], array_column($feed->json('result.events'), 'type'));
        $this->assertTrue($feed->json('result.events.0.alarm'));
        $this->assertSame('Hanna Head', $feed->json('result.events.0.actor_name'));

        foreach ([$lead, $this->staff('Cy'), $this->sectionHead()] as $other) {
            $this->actingAsUser($other);
            $this->assertSame([], $this->getJson('/api/help-events?after_id=0')->json('result.events'));
        }
    }

    public function test_the_first_call_gives_only_the_latest_id_and_the_cursor_pages(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        for ($i = 0; $i < 22; $i++) {
            $this->ask($this->ticket($lead))->assertCreated();
        }

        $this->actingAsUser($this->staff('Ben'));
        $start = $this->getJson('/api/help-events')->assertOk();
        $this->assertSame([], $start->json('result.events'));
        $latest = $start->json('result.latest_id');
        $this->assertSame(HelpEvent::max('id'), $latest);

        $page = $this->getJson('/api/help-events?after_id=0')->assertOk();
        $this->assertCount(20, $page->json('result.events'));
        $this->assertTrue($page->json('result.has_more'));

        $next = $this->getJson('/api/help-events?after_id='.$page->json('result.latest_id'))->assertOk();
        $this->assertCount(2, $next->json('result.events'));
        $this->assertFalse($next->json('result.has_more'));
        $this->assertSame($latest, $next->json('result.latest_id'));

        $none = $this->getJson("/api/help-events?after_id={$latest}")->assertOk();
        $this->assertSame([], $none->json('result.events'));
        $this->assertSame($latest, $none->json('result.latest_id'));

        $this->getJson('/api/help-events?after_id=abc')->assertUnprocessable();
    }

    public function test_closed_requests_and_deleted_tickets_do_not_ring(): void
    {
        $lead = $this->staff();
        $this->actingAsUser($lead);
        $cancelled = $this->ticket($lead);
        $deleted = $this->ticket($lead);
        $done = $this->ticket($lead);
        $r1 = $this->ask($cancelled)->json('result.help_request.id');
        $this->ask($deleted);
        $this->ask($done);

        $this->deleteJson("/api/tickets/{$cancelled->id}/help-requests/{$r1}")->assertOk();
        $deleted->delete();
        $this->postJson("/api/tickets/{$done->id}/complete", ['notes' => 'Replaced the cable.'])->assertOk();

        $this->actingAsUser($this->staff('Ben'));
        $this->assertSame([], $this->getJson('/api/help-events?after_id=0')->json('result.events'));
        $this->assertSame(0, $this->getJson('/api/help-events')->json('result.latest_id'));
    }

    // ------------------------------------------------------------- rights

    public function test_a_buddy_can_hold_resume_complete_comment_and_reply(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $held = $this->ticket($lead);
        $done = $this->ticket($lead);
        $this->buddy($held, $ben);
        $this->buddy($done, $ben);

        $this->actingAsUser($ben);
        $detail = $this->getJson("/api/tickets/{$held->id}")->assertOk();
        $this->assertTrue($detail->json('result.ticket.can_hold'));
        $this->assertTrue($detail->json('result.ticket.can_complete'));
        $this->assertTrue($detail->json('result.ticket.can_reply'));
        $this->assertFalse($detail->json('result.ticket.can_resume'));

        $this->postJson("/api/tickets/{$held->id}/hold", ['reason' => 'Waiting for parts'])->assertOk();
        $this->assertTrue($this->getJson("/api/tickets/{$held->id}")->json('result.ticket.can_resume'));
        $this->postJson("/api/tickets/{$held->id}/resume")->assertOk();
        $this->postJson("/api/tickets/{$held->id}/messages", ['body' => 'Working on it'])->assertCreated();
        $this->postJson("/api/tickets/{$held->id}/comments", ['comment' => 'Checked the switch'])->assertCreated();
        $this->postJson("/api/tickets/{$done->id}/complete", ['notes' => 'Replaced the cable.'])->assertOk();

        // The credit stays with the lead; the buddy completed it.
        $this->assertSame('Pending Confirmation', $done->fresh()->ticketStatus->label);
    }

    public function test_a_stranger_cannot_work_the_ticket(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);

        foreach ([$this->staff('Other'), $this->engineeringUser()] as $user) {
            $this->actingAsUser($user);
            $this->postJson("/api/tickets/{$ticket->id}/hold", ['reason' => 'Waiting for parts'])->assertForbidden();
            $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the cable.'])->assertForbidden();
        }

        $this->actingAsUser($this->staff('Other'));
        $flags = $this->getJson("/api/tickets/{$ticket->id}")->json('result.ticket');
        $this->assertFalse($flags['can_hold']);
        $this->assertFalse($flags['can_complete']);
    }

    public function test_a_section_head_still_cannot_complete_unless_a_buddy(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $head = $this->actingAsUser($this->sectionHead());

        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the cable.'])->assertForbidden();
        $this->postJson("/api/tickets/{$ticket->id}/hold", ['reason' => 'Waiting for parts'])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/resume")->assertOk();

        $this->buddy($ticket, $head);
        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the cable.'])->assertOk();
    }

    public function test_a_secretary_buddy_has_the_rights_on_that_ticket_only(): void
    {
        $lead = $this->staff();
        $mine = $this->ticket($lead);
        $other = $this->ticket($lead);
        $sam = $this->secretary();
        $this->buddy($mine, $sam);

        $this->actingAsUser($sam);
        $this->assertTrue($this->getJson("/api/tickets/{$mine->id}")->json('result.ticket.can_hold'));
        $this->assertFalse($this->getJson("/api/tickets/{$other->id}")->json('result.ticket.can_hold'));
        $this->assertFalse($this->getJson("/api/tickets/{$other->id}")->json('result.ticket.can_reply'));

        $this->postJson("/api/tickets/{$mine->id}/hold", ['reason' => 'Waiting for parts'])->assertOk();
        $this->postJson("/api/tickets/{$mine->id}/resume")->assertOk();
        $this->postJson("/api/tickets/{$mine->id}/messages", ['body' => 'Hello'])->assertCreated();
        $this->postJson("/api/tickets/{$mine->id}/comments", ['comment' => 'Noted'])->assertCreated();
        $this->postJson("/api/tickets/{$mine->id}/complete", ['notes' => 'Replaced the cable.'])->assertOk();

        $this->postJson("/api/tickets/{$other->id}/hold", ['reason' => 'Waiting for parts'])->assertForbidden();
        $this->postJson("/api/tickets/{$other->id}/messages", ['body' => 'Hello'])->assertForbidden();
        $this->postJson("/api/tickets/{$other->id}/comments", ['comment' => 'Noted'])->assertForbidden();
        // Everything else stays read-only for a Secretary, even on their buddy ticket.
        $this->postJson("/api/tickets/{$other->id}/false-alarm", ['reason' => 'Not real'])->assertForbidden();
        $this->postJson("/api/tickets/{$mine->id}/help-requests")->assertForbidden();
    }

    // ------------------------------------------------------------- lists

    public function test_my_tickets_include_tickets_where_i_am_a_buddy_with_the_flags(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $shared = $this->ticket($lead);
        $own = $this->ticket($ben);
        $other = $this->ticket($lead);
        $this->buddy($shared, $ben);
        $this->actingAsUser($lead);
        $this->ask($shared);

        $this->actingAsUser($ben);
        $rows = collect($this->getJson('/api/getMyTickets')->assertOk()->json('result.ticket.data'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$shared->id, $own->id], $rows->keys()->all());
        $this->assertTrue($rows[$shared->id]['is_buddy']);
        $this->assertFalse($rows[$shared->id]['is_lead']);
        $this->assertTrue($rows[$shared->id]['open_help_request']);
        $this->assertTrue($rows[$shared->id]['can_hold']);
        $this->assertTrue($rows[$shared->id]['can_complete']);
        $this->assertTrue($rows[$own->id]['is_lead']);
        $this->assertFalse($rows[$own->id]['is_buddy']);
        $this->assertFalse($rows[$own->id]['open_help_request']);

        $all = collect($this->getJson('/api/getDepartmentTickets')->json('result.ticket.data'))->keyBy('id');
        $this->assertFalse($all[$other->id]['is_buddy']);
        $this->assertFalse($all[$other->id]['can_complete']);
    }

    public function test_the_help_needed_filter_narrows_the_list_and_the_counts(): void
    {
        $lead = $this->actingAsUser($this->staff());
        $asking = $this->ticket($lead);
        $this->ticket($lead);
        $this->ask($asking);

        $filtered = $this->getJson('/api/getDepartmentTickets?help_needed=1')->assertOk();
        $this->assertSame([$asking->id], array_column($filtered->json('result.ticket.data'), 'id'));
        $this->assertSame(1, collect($filtered->json('result.status_counts'))->firstWhere('label', 'All')['count']);
        $this->assertSame(1, collect($filtered->json('result.status_counts'))->firstWhere('label', 'In-progress')['count']);

        $this->assertCount(1, $this->getJson('/api/getMyTickets?help_needed=1')->json('result.ticket.data'));
        $this->assertCount(2, $this->getJson('/api/getDepartmentTickets?help_needed=0')->json('result.ticket.data'));
        $this->getJson('/api/getDepartmentTickets?help_needed=maybe')->assertUnprocessable();
        $this->getJson('/api/getMyTickets?help_needed=maybe')->assertUnprocessable();
    }

    public function test_the_detail_lists_the_handlers_lead_first_and_none_for_an_untaken_ticket(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $ticket = $this->ticket($lead);
        $this->buddy($ticket, $ben, 'request');
        $this->actingAsUser($lead);

        $payload = $this->getJson("/api/tickets/{$ticket->id}")->assertOk()->json('result.ticket');
        $this->assertSame([
            ['id' => $lead->id, 'name' => 'Anna Tech', 'role' => 'lead', 'added_via' => 'assigned'],
            ['id' => $ben->id, 'name' => 'Ben Tech', 'role' => 'buddy', 'added_via' => 'request'],
        ], array_map(fn ($h) => array_diff_key($h, ['added_at' => 1]), $payload['handlers']));
        $this->assertNotNull($payload['handlers'][1]['added_at']);
        $this->assertNull($payload['open_help_request']);

        $open = $this->openItTicket();
        $this->assertSame([], $this->getJson("/api/tickets/{$open->id}")->json('result.ticket.handlers'));
    }

    // ------------------------------------------------------------- change of lead

    public function test_changing_the_lead_keeps_the_old_lead_as_a_buddy(): void
    {
        config(['tickets.max_buddies' => 1]);
        $old = $this->staff('Old');
        $new = $this->staff('New');
        $ticket = $this->ticket($old);
        $this->buddy($ticket, $new);
        $this->buddy($ticket, $this->staff('Third'));

        $head = $this->actingAsUser($this->sectionHead());
        $response = $this->patchJson("/api/tickets/{$ticket->id}/assignee", ['user_id' => $new->id])->assertOk();

        $handlers = $response->json('result.ticket.handlers');
        $this->assertSame($new->id, $handlers[0]['id']);
        $this->assertSame('lead', $handlers[0]['role']);
        $this->assertContains($old->id, array_column($handlers, 'id'));
        $this->assertDatabaseHas('ticket_handlers', ['ticket_id' => $ticket->id, 'user_id' => $old->id, 'added_via' => 'assigned', 'added_by' => $head->id]);
        $this->assertDatabaseMissing('ticket_handlers', ['ticket_id' => $ticket->id, 'user_id' => $new->id]);
        // The cap does not apply to the demotion.
        $this->assertSame(2, TicketHandler::where('ticket_id', $ticket->id)->count());

        $this->actingAsUser($old);
        $this->assertTrue($this->getJson("/api/tickets/{$ticket->id}")->json('result.ticket.can_hold'));
    }

    public function test_a_section_head_reassigning_through_assign_demotes_the_old_lead_too(): void
    {
        $old = $this->staff('Old');
        $new = $this->staff('New');
        $ticket = $this->ticket($old);

        $this->actingAsUser($this->sectionHead());
        $response = $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $new->id])->assertOk();

        $this->assertSame([$new->id, $old->id], array_column($response->json('result.ticket.handlers'), 'id'));
        $this->assertSame($new->id, (int) $ticket->fresh()->assigned_user);
    }

    public function test_taking_an_untaken_ticket_adds_no_buddies(): void
    {
        $ticket = $this->openItTicket();
        $me = $this->actingAsUser($this->staff());

        $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $me->id])->assertOk()->assertJsonPath('result.ticket.handlers.0.id', $me->id);
        $this->assertSame(0, TicketHandler::count());
    }

    // ------------------------------------------------------------- buddy_ids on create and assign

    public function test_buddy_ids_on_the_staff_request_ticket(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $sam = $this->secretary();
        $creator = $this->actingAsUser($this->staff('Creator'));

        $response = $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($lead, ['buddy_ids' => [$ben->id, $sam->id]]))->assertCreated();

        $ticketId = $response->json('result.ticket.id');
        $this->assertSame([$lead->id, $ben->id, $sam->id], array_column($response->json('result.ticket.handlers'), 'id'));
        $this->assertNull($response->json('result.ticket.open_help_request'));
        $this->assertSame(2, TicketHandler::where('ticket_id', $ticketId)->where('added_via', 'assigned')->where('added_by', $creator->id)->count());
        $this->assertSame(2, HelpEvent::where('type', 'added_as_helper')->where('ticket_id', $ticketId)->count());
        $this->assertSame(['Added by Creator Tech', 'Added by Creator Tech'], TicketDateActivity::where('ticket_id', $ticketId)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Helper Joined Date'))->orderBy('id')->pluck('remarks')->all());

        $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($lead))->assertCreated();
        $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($lead, ['buddy_ids' => []]))->assertCreated();
    }

    public function test_buddy_ids_are_validated_and_nothing_is_saved_on_failure(): void
    {
        $lead = $this->staff();
        $ben = $this->staff('Ben');
        $this->actingAsUser($this->staff('Creator'));
        $before = Ticket::count();

        $bad = [
            'over the cap' => [array_map(fn ($i) => $this->staff("C{$i}")->id, range(1, 6))],
            'duplicates' => [[$ben->id, $ben->id]],
            'the lead' => [[$lead->id]],
            'other department' => [[$this->engineeringUser()->id]],
            'inactive' => [[User::factory()->inDepartment($this->itDepartment())->inactive()->create()->id]],
            'unknown' => [[999999]],
            'not an array' => ['abc'],
        ];

        foreach ($bad as $label => [$ids]) {
            $response = $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($lead, ['buddy_ids' => $ids]))->assertUnprocessable();
            $this->assertTrue(collect(array_keys($response->json('errors')))->contains(fn ($key) => str_starts_with($key, 'buddy_ids')), $label);
        }

        $this->assertSame($before, Ticket::count());
        $this->assertSame(0, TicketHandler::count());
        $this->assertSame(0, HelpEvent::count());
    }

    public function test_buddy_ids_on_assign_are_for_section_heads_only(): void
    {
        $ben = $this->staff('Ben');
        $me = $this->staff('Me');
        $ticket = $this->openItTicket();

        // Taking it yourself, or a non-head assigning, may not send helpers.
        $this->actingAsUser($me);
        $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $me->id, 'buddy_ids' => [$ben->id]])
            ->assertForbidden()->assertJsonPath('message', 'Only a Section Head can add helpers when assigning.');
        $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $me->id])->assertOk();
        $this->assertSame(0, TicketHandler::count());

        $other = $this->openItTicket();
        $head = $this->actingAsUser($this->sectionHead());
        $lead = $this->staff('Lead');
        $response = $this->postJson("/api/tickets/{$other->id}/assign", ['user_id' => $lead->id, 'buddy_ids' => [$ben->id]])->assertOk();

        $this->assertSame([$lead->id, $ben->id], array_column($response->json('result.ticket.handlers'), 'id'));
        $this->assertDatabaseHas('ticket_handlers', ['ticket_id' => $other->id, 'user_id' => $ben->id, 'added_via' => 'assigned', 'added_by' => $head->id]);
        $this->assertDatabaseHas('help_events', ['type' => 'added_as_helper', 'ticket_id' => $other->id, 'target_user_id' => $ben->id]);
        $this->assertSame('Added by Hanna Head', TicketDateActivity::where('ticket_id', $other->id)
            ->whereHas('dateCategory', fn ($q) => $q->where('category', 'Helper Joined Date'))->value('remarks'));
    }

    public function test_buddy_ids_on_assign_are_validated_and_nothing_is_saved_on_failure(): void
    {
        $lead = $this->staff('Lead');
        $ben = $this->staff('Ben');
        $ticket = $this->openItTicket();
        $this->actingAsUser($this->sectionHead());

        foreach ([[$ben->id, $ben->id], [$lead->id], [$this->engineeringUser()->id], array_map(fn ($i) => $this->staff("C{$i}")->id, range(1, 6))] as $ids) {
            $this->postJson("/api/tickets/{$ticket->id}/assign", ['user_id' => $lead->id, 'buddy_ids' => $ids])->assertUnprocessable()->assertJsonValidationErrors('buddy_ids'.(count($ids) > 5 ? '' : '.0'));
        }

        $this->assertNull($ticket->fresh()->assigned_user);
        $this->assertSame(0, TicketHandler::count());
    }

    public function test_buddy_ids_on_fill_blank(): void
    {
        $owner = $this->actingAsUser($this->staff('Owner'));
        $ben = $this->staff('Ben');
        $payload = [
            'requested_at' => now()->subDay()->format('Y-m-d H:i'),
            'requestor' => 'Juan Dela Cruz',
            'area_supervisor' => 'Maria Santos',
            'type_of_concern' => 'Software',
            'name_of_area' => 'Pharmacy',
            'remarks' => 'The billing app freezes when saving.',
            'priority' => 2,
        ];

        $blank = Ticket::findOrFail($this->postJson('/api/tickets/blank-job-order')->assertCreated()->json('result.ticket.id'));

        // The owner is not a Section Head.
        $this->patchJson("/api/tickets/{$blank->id}/fill-blank", $payload + ['buddy_ids' => [$ben->id]])
            ->assertForbidden()->assertJsonPath('message', 'Only a Section Head can add helpers when assigning.');
        $this->assertSame('Blank', $blank->fresh()->ticketStatus->label);

        $head = $this->actingAsUser($this->sectionHead());
        $this->patchJson("/api/tickets/{$blank->id}/fill-blank", $payload + ['buddy_ids' => [$owner->id]])->assertUnprocessable()->assertJsonValidationErrors('buddy_ids.0');
        $this->patchJson("/api/tickets/{$blank->id}/fill-blank", $payload + ['buddy_ids' => [$ben->id, $ben->id]])->assertUnprocessable();
        $this->assertSame('Blank', $blank->fresh()->ticketStatus->label);
        $this->assertSame(0, TicketHandler::count());

        $response = $this->patchJson("/api/tickets/{$blank->id}/fill-blank", $payload + ['buddy_ids' => [$ben->id]])->assertOk();
        $this->assertSame([$owner->id, $ben->id], array_column($response->json('result.ticket.handlers'), 'id'));
        $this->assertDatabaseHas('ticket_handlers', ['ticket_id' => $blank->id, 'user_id' => $ben->id, 'added_by' => $head->id]);
        $this->assertDatabaseHas('help_events', ['type' => 'added_as_helper', 'ticket_id' => $blank->id, 'target_user_id' => $ben->id]);
    }

    public function test_reopening_clears_the_buddies(): void
    {
        $lead = $this->staff();
        $ticket = $this->ticket($lead);
        $this->buddy($ticket, $this->staff('Ben'));
        $this->actingAsUser($lead);
        $this->postJson("/api/tickets/{$ticket->id}/false-alarm", ['reason' => 'Not a real fault'])->assertOk();

        $this->actingAsUser($this->sectionHead());
        $this->postJson("/api/tickets/{$ticket->id}/reopen")->assertOk();

        $this->assertSame(0, TicketHandler::count());
        $this->assertSame([], $this->getJson("/api/tickets/{$ticket->id}")->json('result.ticket.handlers'));
    }

    public function test_the_new_endpoints_need_a_token(): void
    {
        $this->getJson('/api/help-events')->assertUnauthorized();
        $this->getJson('/api/help-requests/open')->assertUnauthorized();
        $this->postJson('/api/help-requests/1/accept')->assertUnauthorized();
        $this->postJson('/api/tickets/1/help-requests')->assertUnauthorized();
        $this->postJson('/api/tickets/1/buddies')->assertUnauthorized();
        $this->deleteJson('/api/tickets/1/buddies/1')->assertUnauthorized();
    }
}
