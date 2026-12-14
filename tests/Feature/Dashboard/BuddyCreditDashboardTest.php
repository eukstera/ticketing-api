<?php

namespace Tests\Feature\Dashboard;

use App\Models\Ticket;
use App\Models\TicketHandler;
use App\Models\User;
use Database\Factories\TicketFactory;
use Tests\ApiTestCase;

/**
 * The dashboard credits a buddy like the lead: the completed and in-progress numbers of the top performers
 * count a ticket once for each handler.
 */
class BuddyCreditDashboardTest extends ApiTestCase
{
    private function staff(string $first): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => 'Tech']);
    }

    private function buddy(Ticket $ticket, User $user): void
    {
        TicketHandler::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'added_via' => 'assigned']);
    }

    private function performers(): array
    {
        return collect($this->getJson('/api/dashboard')->assertOk()->json('result.top_performers'))->keyBy('user_id')->all();
    }

    public function test_a_buddy_gets_the_completed_credit_of_the_lead_once_per_ticket(): void
    {
        $this->travelTo('2026-05-15 10:00:00');
        $this->actingAsUser($this->itUser());
        $lead = $this->staff('Lena');
        $buddy = $this->staff('Bo');
        $it = $this->itDepartment();

        $first = TicketFactory::new()->forDepartment($it)->assigned($lead)->completed($lead)->create();
        $second = TicketFactory::new()->forDepartment($it)->assigned($lead)->completed($lead)->create();
        $this->buddy($first, $buddy);
        $this->buddy($second, $buddy);
        $solo = TicketFactory::new()->forDepartment($it)->assigned($lead)->completed($lead)->create();

        $response = $this->getJson('/api/dashboard')->assertOk();
        $performers = $this->performers();

        $this->assertSame(3, $performers[$lead->id]['completed']);
        $this->assertSame(2, $performers[$buddy->id]['completed']);
        $this->assertSame(1, $performers[$lead->id]['rank']);
        $this->assertSame(2, $performers[$buddy->id]['rank']);
        $this->assertSame(3, $response->json('result.overview.completed'));
        $this->assertNotNull($solo->id);
    }

    public function test_a_person_who_is_lead_and_buddy_of_a_ticket_counts_once(): void
    {
        $this->travelTo('2026-05-15 10:00:00');
        $this->actingAsUser($this->itUser());
        $lead = $this->staff('Lena');
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($lead)->completed($lead)->create();
        $this->buddy($ticket, $lead);

        $this->assertSame(1, $this->performers()[$lead->id]['completed']);
    }

    public function test_in_progress_counts_the_tickets_a_person_leads_or_helps_with(): void
    {
        $this->travelTo('2026-05-15 10:00:00');
        $this->actingAsUser($this->itUser());
        $lead = $this->staff('Lena');
        $buddy = $this->staff('Bo');
        $it = $this->itDepartment();

        $done = TicketFactory::new()->forDepartment($it)->assigned($lead)->completed($lead)->create();
        $this->buddy($done, $buddy);
        $working = TicketFactory::new()->forDepartment($it)->assigned($lead)->create();
        $this->buddy($working, $buddy);
        TicketFactory::new()->forDepartment($it)->assigned($lead)->create();
        $this->buddy(TicketFactory::new()->forDepartment($it)->assigned($lead)->create(), $lead);

        $performers = $this->performers();

        $this->assertSame(3, $performers[$lead->id]['in_progress']);
        $this->assertSame(1, $performers[$buddy->id]['in_progress']);
    }

    public function test_buddies_of_other_departments_tickets_and_other_months_are_not_credited(): void
    {
        $this->travelTo('2026-05-15 10:00:00');
        $this->actingAsUser($this->itUser());
        $lead = $this->staff('Lena');
        $helper = $this->staff('Bo');
        $engineering = User::factory()->inDepartment($this->engineeringDepartment())->create();

        $foreign = TicketFactory::new()->forDepartment($this->engineeringDepartment())->assigned($engineering)->completed($engineering)->create();
        $this->buddy($foreign, $helper);
        $this->assertArrayNotHasKey($helper->id, $this->performers());

        $this->travelTo('2026-04-20 10:00:00');
        $old = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($lead)->completed($lead)->create();
        $this->buddy($old, $helper);
        $this->travelTo('2026-05-15 10:00:00');

        $this->assertArrayNotHasKey($helper->id, $this->performers());
        $this->assertArrayNotHasKey($lead->id, $this->performers());
    }
}
