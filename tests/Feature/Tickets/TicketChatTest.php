<?php

namespace Tests\Feature\Tickets;

use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketDateActivity;
use App\Models\TicketMessage;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Facades\RateLimiter;
use Tests\ApiTestCase;

/**
 * The requester chat and the follow-up alarm: the public endpoints (identity, statuses, cooldown), the
 * staff endpoints (permissions, replies answering follow-ups), the alarm feed and the list, detail and
 * dashboard fields.
 */
class TicketChatTest extends ApiTestCase
{
    private function staff(string $first = 'Anna'): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => 'Tech']);
    }

    private function ticket(?User $assignee = null, ?string $status = null, string $requestor = 'Juan Dela Cruz'): Ticket
    {
        $factory = TicketFactory::new()->forDepartment($this->itDepartment());
        $ticket = ($assignee !== null ? $factory->assigned($assignee) : $factory->open())->create();
        TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 1)->update(['requestor' => $requestor]);

        if ($status !== null) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
        }

        return $ticket;
    }

    private function body(Ticket $ticket, array $extra = []): array
    {
        return ['ticket_number' => $ticket->ticket_number, 'requestor' => 'Juan Dela Cruz'] + $extra;
    }

    private function send(Ticket $ticket, array $extra = [])
    {
        return $this->postJson('/api/track/messages/send', $this->body($ticket, $extra));
    }

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('x');
    }

    // ------------------------------------------------------------- public identity and list

    public function test_the_ticket_number_alone_identifies_the_ticket_and_the_typed_name_is_ignored(): void
    {
        $ticket = $this->ticket();

        $this->postJson('/api/track/messages', ['ticket_number' => $ticket->ticket_number])->assertOk();
        $this->postJson('/api/track/messages', ['ticket_number' => $ticket->ticket_number, 'requestor' => 'Someone Else'])->assertOk();
        $this->postJson('/api/track/messages', ['ticket_number' => '99-999-2099'])->assertNotFound()->assertJsonPath('message', 'Ticket not found.');

        // The name on the requester's messages is the requester named on the ticket, never a typed name.
        $anonymous = $this->postJson('/api/track/messages/send', ['ticket_number' => $ticket->ticket_number, 'body' => 'Hello'])->assertCreated();
        $this->assertSame('Juan Dela Cruz', $anonymous->json('result.message.name'));

        $named = $this->postJson('/api/track/messages/send', ['ticket_number' => $ticket->ticket_number, 'requestor' => '  Maria  ', 'body' => 'Hi'])->assertCreated();
        $this->assertSame('Juan Dela Cruz', $named->json('result.message.name'));

        TicketDateActivity::where('ticket_id', $ticket->id)->where('date_category_id', 1)->update(['requestor' => null]);
        $this->assertSame('Requester', $this->postJson('/api/track/messages/send', ['ticket_number' => $ticket->ticket_number, 'body' => 'Again'])->json('result.message.name'));

        $ticket->delete();
        $this->postJson('/api/track/messages', ['ticket_number' => $ticket->ticket_number])->assertNotFound();
    }

    public function test_the_list_is_oldest_first_with_the_state(): void
    {
        $ticket = $this->ticket($this->staff());
        $this->send($ticket, ['body' => 'First'])->assertCreated();
        $this->send($ticket, ['body' => 'Second'])->assertCreated();

        $result = $this->postJson('/api/track/messages', $this->body($ticket))->assertOk()->json('result');

        $this->assertSame(['First', 'Second'], array_column($result['messages'], 'body'));
        $this->assertSame('requester', $result['messages'][0]['from']);
        $this->assertSame('Juan Dela Cruz', $result['messages'][0]['name']);
        $this->assertTrue($result['can_message']);
        $this->assertTrue($result['can_follow_up']);
        $this->assertNull($result['follow_up_available_at']);
    }

    // ------------------------------------------------------------- sending

    public function test_body_rules_and_plain_text_storage(): void
    {
        $ticket = $this->ticket($this->staff());

        $this->send($ticket)->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->send($ticket, ['body' => str_repeat('a', 1001)])->assertUnprocessable();

        $html = '<b>bold</b> & <script>alert(1)</script>';
        $this->send($ticket, ['body' => $html])->assertCreated()->assertJsonPath('result.message.body', $html);
        $this->send($ticket, ['body' => str_repeat('é', 1000)])->assertCreated();

        $this->assertSame($html, TicketMessage::query()->orderBy('id')->first()->body);
    }

    public function test_the_chat_is_closed_for_completed_void_blank_and_false_alarm(): void
    {
        foreach (['Completed', 'Void', 'Blank', 'False Alarm'] as $status) {
            $ticket = $this->ticket(null, $status);

            $this->send($ticket, ['body' => 'Hello'])->assertStatus(409)->assertJsonPath('message', 'This conversation is closed.');
            $this->assertFalse($this->postJson('/api/track/messages', $this->body($ticket))->json('result.can_message'), $status);
        }

        foreach (['Open', 'In-progress', 'Overdue', 'Pending', 'Pending Confirmation'] as $status) {
            $this->send($this->ticket(null, $status), ['body' => 'Hello'])->assertCreated();
        }
    }

    public function test_follow_ups_are_allowed_only_while_the_ticket_is_worked_on(): void
    {
        foreach (['Open', 'In-progress', 'Overdue', 'Pending'] as $status) {
            $this->send($this->ticket(null, $status), ['follow_up' => true])->assertCreated()->assertJsonPath('result.message.is_follow_up', true);
        }

        $ticket = $this->ticket(null, 'Pending Confirmation');
        $this->send($ticket, ['follow_up' => true])->assertStatus(409)
            ->assertJsonPath('message', 'A follow-up can only be requested on a ticket that is still being worked on.');
        $this->assertFalse($this->postJson('/api/track/messages', $this->body($ticket))->json('result.can_follow_up'));
    }

    public function test_a_follow_up_without_a_body_gets_the_default_text_and_starts_the_cooldown(): void
    {
        $ticket = $this->ticket($this->staff());

        $response = $this->send($ticket, ['follow_up' => true])->assertCreated();
        $this->assertSame('I would like a follow-up on this ticket.', $response->json('result.message.body'));
        $this->assertFalse($response->json('result.can_follow_up'));
        $this->assertNotNull($response->json('result.follow_up_available_at'));

        $this->send($ticket, ['follow_up' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Please wait before asking again.')
            ->assertJsonPath('result.can_follow_up', false);
        $this->send($ticket, ['body' => 'Just a note'])->assertCreated();

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();
        $this->send($ticket, ['follow_up' => true])->assertCreated();
    }

    public function test_a_staff_reply_frees_the_cooldown(): void
    {
        $assignee = $this->staff();
        $ticket = $this->ticket($assignee);
        $this->send($ticket, ['follow_up' => true])->assertCreated();

        $this->actingAsUser($assignee);
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'On it'])->assertCreated()->assertJsonPath('result.follow_up_pending', false);

        $this->assertTrue($this->postJson('/api/track/messages', $this->body($ticket))->json('result.can_follow_up'));
        $this->send($ticket, ['follow_up' => true])->assertCreated();
    }

    // ------------------------------------------------------------- staff

    public function test_staff_names_are_shown_as_first_name_and_department(): void
    {
        $assignee = $this->staff('Anna');
        $ticket = $this->ticket($assignee);
        $this->actingAsUser($assignee);
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'Hi'])->assertCreated()->assertJsonPath('result.message.name', 'Anna (ICTS)');

        $head = User::factory()->departmentHead()->inDepartment($this->engineeringDepartment())->create(['first_name' => 'Ed']);
        $this->actingAsAdmin($head);
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'Hello'])->assertCreated()
            ->assertJsonPath('result.message.name', "Ed ({$this->engineeringDepartment()->department})");

        $names = array_column($this->postJson('/api/track/messages', $this->body($ticket))->json('result.messages'), 'name');
        $this->assertSame(['Anna (ICTS)', "Ed ({$this->engineeringDepartment()->department})"], $names);
    }

    public function test_staff_permissions(): void
    {
        $ticket = $this->ticket($this->staff());

        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'x'])->assertUnauthorized();

        $this->actingAsUser($this->engineeringUser());
        $this->getJson("/api/tickets/{$ticket->id}/messages")->assertForbidden();
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'x'])->assertForbidden();

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->getJson("/api/tickets/{$ticket->id}/messages")->assertOk()->assertJsonPath('result.can_reply', false);
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'x'])->assertForbidden();

        $this->actingAsUser($this->staff('Other'));
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => 'x'])->assertCreated();
        $this->postJson("/api/tickets/{$ticket->id}/messages", ['body' => ''])->assertUnprocessable();

        $closed = $this->ticket(null, 'Completed');
        $this->postJson("/api/tickets/{$closed->id}/messages", ['body' => 'x'])->assertStatus(409)->assertJsonPath('message', 'This conversation is closed.');
        $this->getJson("/api/tickets/{$closed->id}/messages")->assertOk()->assertJsonPath('result.chat_open', false);
    }

    public function test_staff_list_supports_the_after_id_cursor(): void
    {
        $ticket = $this->ticket($this->staff());
        $first = $this->send($ticket, ['body' => 'One'])->json('result.message.id');
        $this->send($ticket, ['body' => 'Two'])->assertCreated();
        $this->actingAsUser($this->staff('Other'));

        $rows = $this->getJson("/api/tickets/{$ticket->id}/messages?after_id={$first}")->assertOk()->json('result.messages');

        $this->assertSame(['Two'], array_column($rows, 'body'));
        $this->assertArrayHasKey('answered_at', $rows[0]);
    }

    // ------------------------------------------------------------- feed

    public function test_the_feed_goes_to_the_assignee_or_the_department_while_unassigned(): void
    {
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $assigned = $this->ticket($anna);
        $unassigned = $this->ticket(null);
        $this->send($assigned, ['body' => 'Quiet note']);
        $this->send($unassigned, ['follow_up' => true]);

        $this->actingAsUser($anna);
        $this->assertSame(0, 0 + count($this->getJson('/api/tickets/follow-ups')->assertOk()->json('result.follow_ups')));
        $cursor = 0;
        $rows = $this->getJson("/api/tickets/follow-ups?after_id={$cursor}")->assertOk()->json('result');
        $this->assertSame([$assigned->ticket_number, $unassigned->ticket_number], array_column($rows['follow_ups'], 'ticket_number'));
        $this->assertSame([false, true], array_column($rows['follow_ups'], 'is_follow_up'));
        $this->assertSame('Anna Tech', $rows['follow_ups'][0]['assigned_name']);
        $this->assertNull($rows['follow_ups'][1]['assigned_user']);
        $this->assertFalse($rows['has_more']);
        $this->assertSame(end($rows['follow_ups'])['id'], $rows['latest_id']);

        $this->actingAsUser($ben);
        $ids = array_column($this->getJson('/api/tickets/follow-ups?after_id=0')->json('result.follow_ups'), 'ticket_number');
        $this->assertSame([$unassigned->ticket_number], $ids);

        $this->actingAsUser($this->engineeringUser());
        $this->assertSame([], $this->getJson('/api/tickets/follow-ups?after_id=0')->json('result.follow_ups'));

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->assertSame([], $this->getJson('/api/tickets/follow-ups?after_id=0')->json('result.follow_ups'));
    }

    public function test_the_feed_hides_deleted_tickets_closed_chats_and_staff_messages_and_pages(): void
    {
        $anna = $this->staff();
        $deleted = $this->ticket($anna);
        $closing = $this->ticket($anna);
        $kept = $this->ticket($anna);
        $this->send($deleted, ['body' => 'a']);
        $this->send($closing, ['body' => 'b']);
        $this->send($kept, ['body' => 'c']);
        $deleted->delete();
        $closing->update(['status_id' => Status::where('label', 'Completed')->value('id')]);
        $this->actingAsUser($anna);
        $this->postJson("/api/tickets/{$kept->id}/messages", ['body' => 'staff reply']);

        $rows = $this->getJson('/api/tickets/follow-ups?after_id=0')->assertOk()->json('result.follow_ups');
        $this->assertSame([$kept->ticket_number], array_column($rows, 'ticket_number'));

        for ($i = 0; $i < 22; $i++) {
            TicketMessage::create(['ticket_id' => $kept->id, 'sender' => 'requester', 'sender_name' => 'Juan', 'body' => "m{$i}", 'is_follow_up' => false]);
        }
        $page = $this->getJson('/api/tickets/follow-ups?after_id=0')->json('result');
        $this->assertCount(20, $page['follow_ups']);
        $this->assertTrue($page['has_more']);
        $this->assertSame($page['follow_ups'][19]['id'], $page['latest_id']);
        $this->assertSame($this->getJson('/api/tickets/follow-ups')->json('result.latest_id'), TicketMessage::query()->where('ticket_id', $kept->id)->where('sender', 'requester')->max('id'));
    }

    // ------------------------------------------------------------- payloads

    public function test_lists_detail_and_dashboard_carry_the_follow_up_fields(): void
    {
        $anna = $this->staff();
        $pending = $this->ticket($anna);
        $quiet = $this->ticket($anna);
        $this->send($pending, ['follow_up' => true]);
        $this->send($quiet, ['body' => 'Hello']);
        $this->actingAsUser($anna);

        $rows = collect($this->getJson('/api/getDepartmentTickets')->assertOk()->json('result.ticket.data'));
        $this->assertTrue($rows->firstWhere('id', $pending->id)['follow_up_pending']);
        $this->assertSame(1, $rows->firstWhere('id', $pending->id)['messages_count']);
        $this->assertFalse($rows->firstWhere('id', $quiet->id)['follow_up_pending']);

        $filtered = $this->getJson('/api/getDepartmentTickets?follow_up=1')->assertOk();
        $this->assertSame([$pending->id], array_column($filtered->json('result.ticket.data'), 'id'));
        $this->assertSame(1, collect($filtered->json('result.status_counts'))->firstWhere('label', 'All')['count']);

        $this->getJson("/api/tickets/{$pending->id}")->assertOk()->assertJsonPath('result.ticket.follow_up_pending', true)->assertJsonPath('result.ticket.messages_count', 1);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('result.overview.follow_ups', 1);

        $pending->delete();
        $this->getJson('/api/dashboard')->assertJsonPath('result.overview.follow_ups', 0);
    }

    public function test_a_follow_up_only_counts_while_the_chat_is_open(): void
    {
        $anna = $this->staff();
        $ticket = $this->ticket($anna);
        $this->send($ticket, ['follow_up' => true])->assertCreated();
        $this->actingAsUser($anna);

        $state = function () use ($ticket) {
            $row = collect($this->getJson('/api/getDepartmentTickets')->json('result.ticket.data'))->firstWhere('id', $ticket->id);
            $filtered = array_column($this->getJson('/api/getDepartmentTickets?follow_up=1')->json('result.ticket.data'), 'id');

            return [
                ($row['follow_up_pending'] ?? false),
                $this->getJson("/api/tickets/{$ticket->id}")->json('result.ticket.follow_up_pending'),
                in_array($ticket->id, $filtered, true),
                $this->getJson('/api/dashboard')->json('result.overview.follow_ups'),
            ];
        };

        $this->assertSame([true, true, true, 1], $state());

        $ticket->update(['status_id' => Status::where('label', 'Pending Confirmation')->value('id')]);
        $this->assertSame([true, true, true, 1], $state());

        foreach (['Completed', 'Void', 'Blank', 'False Alarm'] as $status) {
            $ticket->update(['status_id' => Status::where('label', $status)->value('id')]);
            $this->assertSame([false, false, false, 0], $state(), $status);
        }

        // The stored follow-up is untouched.
        $this->assertNull(TicketMessage::where('ticket_id', $ticket->id)->first()->answered_at);
    }

    public function test_the_dashboard_counts_only_the_users_department(): void
    {
        $this->send($this->ticket($this->staff()), ['follow_up' => true]);
        $this->send($this->ticket($this->staff()), ['follow_up' => true]);

        $engineering = TicketFactory::new()->forDepartment($this->engineeringDepartment())->open()->create();
        TicketDateActivity::where('ticket_id', $engineering->id)->where('date_category_id', 1)->update(['requestor' => 'Juan Dela Cruz']);
        $this->send($engineering, ['follow_up' => true])->assertCreated();

        $this->actingAsUser($this->staff());
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('result.overview.follow_ups', 2);

        $this->actingAsUser($this->engineeringUser());
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('result.overview.follow_ups', 1);
    }

    public function test_the_public_endpoints_are_rate_limited(): void
    {
        $ticket = $this->ticket($this->staff());

        for ($i = 0; $i < 10; $i++) {
            $this->send($ticket, ['body' => "m{$i}"])->assertCreated();
        }

        $this->send($ticket, ['body' => 'too many'])->assertStatus(429);
    }
}
