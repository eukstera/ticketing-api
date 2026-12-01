<?php

namespace Tests\Feature\Tickets;

use App\Jobs\SendTicketMail;
use App\Models\TicketMailLog;
use App\Services\CompletionConfirmationService;
use Illuminate\Support\Facades\Bus;
use Tests\ApiTestCase;

/**
 * How the confirmation emails are handed over: after the response (default) or to the queue worker
 * (TICKET_MAIL_DELIVERY=queue), so the Complete button never waits for the mail server.
 */
class MailDeliveryModeTest extends ApiTestCase
{
    private function log(): TicketMailLog
    {
        $log = new TicketMailLog;
        $log->id = 41;

        return $log;
    }

    public function test_the_default_sends_after_the_response(): void
    {
        Bus::fake();

        app(CompletionConfirmationService::class)->dispatchMail($this->log(), 'token');

        Bus::assertDispatchedAfterResponse(SendTicketMail::class, fn (SendTicketMail $job) => $job->mailLogId === 41 && $job->token === 'token');
    }

    public function test_queue_mode_pushes_the_job_to_the_queue_and_not_after_the_response(): void
    {
        config(['tickets.mail_delivery' => 'queue']);
        Bus::fake();

        app(CompletionConfirmationService::class)->dispatchMail($this->log(), 'token');

        Bus::assertDispatched(SendTicketMail::class, fn (SendTicketMail $job) => $job->mailLogId === 41 && $job->token === 'token');
        Bus::assertNotDispatchedAfterResponse(SendTicketMail::class);
    }

    public function test_nothing_is_sent_without_a_mail_log(): void
    {
        Bus::fake();

        app(CompletionConfirmationService::class)->dispatchMail(null);

        Bus::assertNothingDispatched();
    }

    public function test_the_smtp_timeout_is_short_by_default(): void
    {
        $this->assertSame(10, config('mail.mailers.smtp.timeout'));
    }
}
