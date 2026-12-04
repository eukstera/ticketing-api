<?php

namespace Tests\Feature\Tickets;

use App\Jobs\SendTicketMail;
use App\Mail\TicketCompletionMail;
use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\TicketMailLog;
use App\Models\User;
use Database\Factories\TicketFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\ApiTestCase;

/**
 * Giving a ticket its requester email afterwards (PATCH /tickets/{ticket}/requester-email), with an optional
 * resend of the confirmation link, and the optional email on the staff "request ticket" form.
 */
class RequesterEmailTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['tickets.requestor_portal_url' => 'http://portal.test']);
    }

    private function url(Ticket $ticket): string
    {
        return "/api/tickets/{$ticket->id}/requester-email";
    }

    private function takenTicket(?string $email = null, ?User $assignee = null): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())
            ->assigned($assignee ?? $this->itUser())->create(['requester_email' => $email]);
        TicketDateActivity::query()->where('ticket_id', $ticket->id)->where('date_category_id', 1)
            ->update(['requestor' => 'Juan Dela Cruz', 'user_id' => null]);

        return $ticket;
    }

    /**
     * A ticket the assignee has completed, so it waits for the requester. Returns the ticket and the emailed token.
     *
     * @return array{0: Ticket, 1: ?string}
     */
    private function waiting(?string $email = null): array
    {
        $assignee = $this->itUser();
        $ticket = $this->takenTicket($email, $assignee);

        $this->actingAsUser($assignee);
        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the faulty power supply.'])->assertOk();

        $mail = Mail::sent(TicketCompletionMail::class)->last();

        return [$ticket->fresh(), $mail === null ? null : substr($mail->url, strrpos($mail->url, '/') + 1)];
    }

    private function setStatus(Ticket $ticket, string $label): void
    {
        $ticket->update(['status_id' => Status::where('label', $label)->value('id')]);
    }

    // ---------------------------------------------------------------- the request ticket form

    public function test_the_staff_request_form_stores_an_optional_requester_email(): void
    {
        $assignee = $this->itUser();
        $this->actingAsUser($this->itUser());

        $id = $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($assignee, ['requestor_email' => '  Juan@Hospital.TEST ']))
            ->assertCreated()->json('result.ticket.id');
        $this->assertSame('juan@hospital.test', Ticket::findOrFail($id)->requester_email);

        $blank = $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($assignee, ['requestor_email' => '   ']))
            ->assertCreated()->json('result.ticket.id');
        $this->assertNull(Ticket::findOrFail($blank)->requester_email);

        $none = $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($assignee))->assertCreated()->json('result.ticket.id');
        $this->assertNull(Ticket::findOrFail($none)->requester_email);
    }

    public function test_the_staff_request_form_rejects_a_bad_requester_email(): void
    {
        $assignee = $this->itUser();
        $this->actingAsUser($this->itUser());

        foreach (['not-an-email', str_repeat('a', 250).'@x.test'] as $bad) {
            $this->postJson('/api/saveRequestTicketIT', $this->requestTicketPayload($assignee, ['requestor_email' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors(['requestor_email']);
        }
    }

    // ---------------------------------------------------------------- saving the email

    public function test_the_email_is_saved_on_a_ticket_that_is_not_completed_yet(): void
    {
        $ticket = $this->takenTicket();
        $this->actingAsUser($this->itUser());

        $this->patchJson($this->url($ticket), ['requester_email' => ' Maria@Hospital.TEST ', 'resend' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Requester email updated')
            ->assertJsonPath('result.requester_email', 'maria@hospital.test')
            ->assertJsonPath('result.confirmation', null);

        $this->assertSame('maria@hospital.test', $ticket->fresh()->requester_email);
        $this->assertSame(0, TicketMailLog::query()->count());
        Mail::assertNothingSent();
    }

    public function test_the_email_given_before_completion_receives_the_completion_mail(): void
    {
        $assignee = $this->itUser();
        $ticket = $this->takenTicket(null, $assignee);
        $this->actingAsUser($assignee);
        $this->patchJson($this->url($ticket), ['requester_email' => 'maria@hospital.test'])->assertOk();

        $this->postJson("/api/tickets/{$ticket->id}/complete", ['notes' => 'Replaced the faulty power supply.'])->assertOk();

        Mail::assertSent(TicketCompletionMail::class, fn ($mail) => $mail->hasTo('maria@hospital.test'));
    }

    public function test_without_resend_a_waiting_ticket_and_its_confirmation_only_get_the_address(): void
    {
        [$ticket] = $this->waiting();
        $this->assertSame(0, TicketMailLog::query()->count());

        $this->patchJson($this->url($ticket), ['requester_email' => 'maria@hospital.test'])
            ->assertOk()
            ->assertJsonPath('message', 'Requester email updated')
            ->assertJsonPath('result.confirmation.state', 'pending');

        $this->assertSame('maria@hospital.test', $ticket->fresh()->requester_email);
        $this->assertSame('maria@hospital.test', TicketConfirmation::query()->where('ticket_id', $ticket->id)->value('requester_email'));
        $this->assertSame(0, TicketMailLog::query()->count());
        Mail::assertNothingSent();
    }

    public function test_resend_sends_the_confirmation_to_the_new_address_and_the_old_link_stops_working(): void
    {
        [$ticket, $oldToken] = $this->waiting('old@hospital.test');
        $this->assertNotNull($oldToken);
        Mail::fake();

        $this->patchJson($this->url($ticket), ['requester_email' => 'new@hospital.test', 'resend' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Requester email updated and confirmation sent')
            ->assertJsonPath('result.requester_email', 'new@hospital.test');

        Mail::assertSent(TicketCompletionMail::class, fn ($mail) => $mail->hasTo('new@hospital.test'));
        $newToken = substr(Mail::sent(TicketCompletionMail::class)->last()->url, strlen('http://portal.test/confirm/'));
        $this->assertNotSame($oldToken, $newToken);
        $this->getJson("/api/confirm/{$oldToken}")->assertNotFound();
        $this->getJson("/api/confirm/{$newToken}")->assertOk();
        $this->assertSame(2, TicketMailLog::query()->count());
        $this->assertSame('new@hospital.test', TicketMailLog::query()->latest('id')->value('to_email'));
    }

    public function test_resend_for_a_ticket_that_had_no_email_sends_the_first_confirmation(): void
    {
        [$ticket, $token] = $this->waiting(null);
        $this->assertNull($token);

        $this->patchJson($this->url($ticket), ['requester_email' => 'maria@hospital.test', 'resend' => true])->assertOk();

        Mail::assertSent(TicketCompletionMail::class, fn ($mail) => $mail->hasTo('maria@hospital.test'));
    }

    public function test_the_resend_honours_the_queue_delivery_setting(): void
    {
        [$ticket] = $this->waiting('old@hospital.test');
        config(['tickets.mail_delivery' => 'queue']);
        Bus::fake();

        $this->patchJson($this->url($ticket), ['requester_email' => 'new@hospital.test', 'resend' => true])->assertOk();

        Bus::assertDispatched(SendTicketMail::class);
        Bus::assertNotDispatchedAfterResponse(SendTicketMail::class);
    }

    public function test_a_false_alarm_ticket_can_be_given_an_email_but_nothing_is_sent(): void
    {
        $ticket = $this->takenTicket();
        $this->setStatus($ticket, 'False Alarm');
        $this->actingAsUser($this->itUser());

        $this->patchJson($this->url($ticket), ['requester_email' => 'maria@hospital.test', 'resend' => true])
            ->assertOk()->assertJsonPath('message', 'Requester email updated');

        $this->assertSame('maria@hospital.test', $ticket->fresh()->requester_email);
        Mail::assertNothingSent();
    }

    public function test_a_void_job_order_cannot_be_given_an_email(): void
    {
        $ticket = $this->takenTicket();
        $this->setStatus($ticket, 'Void');
        $this->actingAsUser($this->itUser());

        $this->patchJson($this->url($ticket), ['requester_email' => 'maria@hospital.test'])->assertStatus(409);

        $this->assertNull($ticket->fresh()->requester_email);
    }

    // ---------------------------------------------------------------- who and what

    public function test_the_email_is_required_valid_and_not_too_long(): void
    {
        $ticket = $this->takenTicket();
        $this->actingAsUser($this->itUser());

        foreach ([[], ['requester_email' => ''], ['requester_email' => 'nope'], ['requester_email' => str_repeat('a', 250).'@x.test'], ['requester_email' => ['a@b.test']]] as $body) {
            $this->patchJson($this->url($ticket), $body)->assertUnprocessable()->assertJsonValidationErrors(['requester_email']);
        }

        $this->patchJson($this->url($ticket), ['requester_email' => 'ok@hospital.test', 'resend' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors(['resend']);
    }

    public function test_only_the_handling_department_and_section_heads_may_use_it(): void
    {
        $ticket = $this->takenTicket();

        $this->actingAsUser($this->engineeringUser());
        $this->patchJson($this->url($ticket), ['requester_email' => 'a@hospital.test'])->assertForbidden();

        $this->actingAsUser(User::factory()->inDepartment($this->itDepartment())->encoder()->create());
        $this->patchJson($this->url($ticket), ['requester_email' => 'a@hospital.test'])
            ->assertForbidden()->assertJsonPath('message', 'Section Secretaries have read-only access.');

        $this->assertNull($ticket->fresh()->requester_email);

        $this->actingAsAdmin();
        $this->patchJson($this->url($ticket), ['requester_email' => 'a@hospital.test'])->assertOk();
        $this->assertSame('a@hospital.test', $ticket->fresh()->requester_email);
    }

    public function test_a_guest_is_unauthenticated_and_a_deleted_ticket_is_not_found(): void
    {
        $ticket = $this->takenTicket();

        $this->patchJson($this->url($ticket), ['requester_email' => 'a@hospital.test'])->assertUnauthorized();

        $this->actingAsAdmin();
        $ticket->delete();
        $this->patchJson($this->url($ticket), ['requester_email' => 'a@hospital.test'])->assertNotFound();
    }
}
