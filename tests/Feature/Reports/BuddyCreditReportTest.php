<?php

namespace Tests\Feature\Reports;

use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\TicketHandler;
use App\Models\TicketIT;
use App\Models\User;
use Database\Factories\TicketConfirmationFactory;
use Database\Factories\TicketFactory;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\ApiTestCase;

/**
 * Buddy credit in the reports: the consolidated report (rows, by_staff, the staff filter, the totals, the
 * Excel) and the accomplishment report credit the lead and every buddy of a ticket, and a ticket still
 * counts once in the totals.
 */
class BuddyCreditReportTest extends ApiTestCase
{
    private const RANGE = ['from' => '2026-05-01', 'to' => '2026-05-31'];

    private function staff(string $first, string $last = 'Tech'): User
    {
        return User::factory()->inDepartment($this->itDepartment())->create(['first_name' => $first, 'last_name' => $last]);
    }

    private function reader(): User
    {
        return User::factory()->inDepartment($this->itDepartment())->encoder()->create();
    }

    private function statusId(string $label): int
    {
        return (int) Status::where('label', $label)->value('id');
    }

    private function ticket(string $requestedAt, User $lead, string $area = 'Pharmacy'): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->requestedAt($requestedAt)->assigned($lead)->create();
        TicketIT::query()->where('ticket_id', $ticket->id)->update(['name_of_area' => $area]);

        return $ticket;
    }

    private function buddy(Ticket $ticket, User $user): void
    {
        TicketHandler::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'added_via' => 'assigned']);
    }

    private function complete(Ticket $ticket, string $at, string $notes = 'Replaced the faulty power supply.'): TicketConfirmation
    {
        $ticket->update(['status_id' => $this->statusId('Completed')]);
        TicketDateActivity::unguarded(fn () => TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => 3,
            'user_id' => $ticket->assigned_user,
            'status' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ]));

        return TicketConfirmationFactory::new()->completedAt($at)->create([
            'ticket_id' => $ticket->id,
            'completed_by' => $ticket->assigned_user,
            'completion_notes' => $notes,
            'state' => TicketConfirmation::CONFIRMED,
        ]);
    }

    private function report(array $query = []): TestResponse
    {
        return $this->getJson('/api/reports/consolidated?'.http_build_query(self::RANGE + $query));
    }

    /**
     * @return array<int, array<string, mixed>> by_staff rows keyed by staff id
     */
    private function byStaff(TestResponse $response): array
    {
        return collect($response->json('result.breakdowns.by_staff'))->keyBy('staff_id')->all();
    }

    // ------------------------------------------------------------- consolidated report

    public function test_by_staff_credits_the_lead_and_every_buddy_but_the_totals_count_the_ticket_once(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $cara = $this->staff('Cara');

        $shared = $this->ticket('2026-05-04 09:00:00', $anna);
        $this->buddy($shared, $ben);
        $this->buddy($shared, $cara);
        $this->complete($shared, '2026-05-04 11:00:00');
        $alone = $this->ticket('2026-05-05 09:00:00', $anna);

        $response = $this->report()->assertOk()
            ->assertJsonPath('result.summary.total', 2)
            ->assertJsonPath('result.summary.completed', 1);
        $staff = $this->byStaff($response);

        $this->assertCount(3, $staff);
        $this->assertSame(2, $staff[$anna->id]['handled']);
        $this->assertSame(1, $staff[$anna->id]['completed']);
        $this->assertSame(1, $staff[$ben->id]['handled']);
        $this->assertSame(1, $staff[$ben->id]['completed']);
        $this->assertSame('Ben Tech', $staff[$ben->id]['name']);
        $this->assertSame(1, $staff[$cara->id]['handled']);
        $this->assertSame($staff[$anna->id]['avg_resolution_minutes'], $staff[$ben->id]['avg_resolution_minutes']);
        $this->assertSame($staff[$anna->id]['avg_take_minutes'], $staff[$cara->id]['avg_take_minutes']);
        $this->assertSame(2, array_sum(array_column($response->json('result.breakdowns.by_status'), 'count')));
        $this->assertSame(2, collect($response->json('result.breakdowns.by_requesting_area'))->sum('count'));
        $this->assertSame(2, $response->json('result.tickets.total') ?? count($response->json('result.tickets.data')));
        $this->assertNotNull($alone->id);
    }

    public function test_a_person_who_is_lead_and_buddy_of_one_ticket_counts_once(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ticket = $this->ticket('2026-05-04 09:00:00', $anna);
        // A stray buddy row for the lead itself must not count the ticket twice.
        $this->buddy($ticket, $anna);

        $response = $this->report()->assertOk();

        $this->assertSame(1, $this->byStaff($response)[$anna->id]['handled']);
        $this->assertCount(1, $response->json('result.tickets.data.0.handlers'));
    }

    public function test_each_row_lists_its_handlers_lead_first_then_the_buddies_in_the_order_they_joined(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $cara = $this->staff('Cara');
        $ticket = $this->ticket('2026-05-04 09:00:00', $anna);
        $this->buddy($ticket, $cara);
        $this->buddy($ticket, $ben);
        $this->ticket('2026-05-05 09:00:00', $ben);
        TicketFactory::new()->forDepartment($this->itDepartment())->requestedAt('2026-05-06 09:00:00')->open()->create();

        $rows = collect($this->report()->assertOk()->json('result.tickets.data'))->keyBy('ticket_number');

        $this->assertSame([
            ['id' => $anna->id, 'name' => 'Anna Tech', 'role' => 'lead'],
            ['id' => $cara->id, 'name' => 'Cara Tech', 'role' => 'buddy'],
            ['id' => $ben->id, 'name' => 'Ben Tech', 'role' => 'buddy'],
        ], $rows[$ticket->ticket_number]['handlers']);
        $this->assertSame('Anna Tech', $rows[$ticket->ticket_number]['handled_by']);

        $empty = $rows->first(fn (array $row) => $row['handled_by'] === null);
        $this->assertSame([], $empty['handlers']);
    }

    public function test_the_staff_filter_matches_tickets_where_the_person_is_the_lead_or_a_buddy(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $cara = $this->staff('Cara');

        $led = $this->ticket('2026-05-04 09:00:00', $ben);
        $helped = $this->ticket('2026-05-05 09:00:00', $anna);
        $this->buddy($helped, $ben);
        $other = $this->ticket('2026-05-06 09:00:00', $anna);
        $this->buddy($other, $cara);

        $response = $this->report(['staff_id' => [$ben->id]])->assertOk()
            ->assertJsonPath('result.summary.total', 2);

        $this->assertEqualsCanonicalizing(
            [$led->ticket_number, $helped->ticket_number],
            array_column($response->json('result.tickets.data'), 'ticket_number'),
        );
        $staff = $this->byStaff($response);
        $this->assertSame([$ben->id], array_keys($staff));
        $this->assertSame(2, $staff[$ben->id]['handled']);

        $both = $this->report(['staff_id' => [$ben->id, $cara->id]])->assertOk()->assertJsonPath('result.summary.total', 3);
        $this->assertEqualsCanonicalizing([$ben->id, $cara->id], array_keys($this->byStaff($both)));
    }

    public function test_a_ticket_matching_the_staff_filter_twice_is_listed_once(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $ticket = $this->ticket('2026-05-04 09:00:00', $anna);
        $this->buddy($ticket, $ben);

        $this->report(['staff_id' => [$anna->id, $ben->id]])->assertOk()
            ->assertJsonPath('result.summary.total', 1)
            ->assertJsonCount(1, 'result.tickets.data');
    }

    public function test_the_excel_has_a_helpers_column_at_the_end_and_the_staff_sheet_follows_by_staff(): void
    {
        $this->actingAsUser($this->reader());
        $anna = $this->staff('Anna');
        $ben = $this->staff('Ben');
        $cara = $this->staff('Cara');
        $ticket = $this->ticket('2026-05-04 09:00:00', $anna);
        $this->buddy($ticket, $ben);
        $this->buddy($ticket, $cara);
        $this->complete($ticket, '2026-05-04 11:00:00');
        $this->ticket('2026-05-05 09:00:00', $anna);

        $response = $this->get('/api/reports/consolidated/export?'.http_build_query(self::RANGE))->assertOk();
        $spreadsheet = IOFactory::load($response->baseResponse->getFile()->getPathname());

        $tickets = $spreadsheet->getSheetByName('Tickets');
        $this->assertSame('Handled by', $tickets->getCell('H1')->getValue());
        $this->assertSame('Take time (hours)', $tickets->getCell('R1')->getValue());
        $this->assertSame('Resolve time (hours)', $tickets->getCell('S1')->getValue());
        $this->assertSame('Helpers', $tickets->getCell('T1')->getValue());
        $this->assertSame('A1:T3', $tickets->getAutoFilter()->getRange());
        $this->assertEquals(30, $tickets->getColumnDimension('T')->getWidth());

        $helpers = [];
        foreach ([2, 3] as $line) {
            $helpers[$tickets->getCell("A{$line}")->getValue()] = $tickets->getCell("T{$line}")->getValue();
            $this->assertSame('Anna Tech', $tickets->getCell("H{$line}")->getValue());
        }
        $this->assertSame('Ben Tech, Cara Tech', $helpers[$ticket->ticket_number]);
        $this->assertCount(1, array_filter($helpers, fn ($value) => $value === null));

        $staff = $spreadsheet->getSheetByName('Staff');
        $counts = [];
        foreach ([2, 3, 4] as $line) {
            $counts[$staff->getCell("A{$line}")->getValue()] = (int) $staff->getCell("B{$line}")->getValue();
        }
        $this->assertSame(['Anna Tech' => 2, 'Ben Tech' => 1, 'Cara Tech' => 1], $counts);
        $this->assertSame('Total credits (a ticket counts for each handler)', $staff->getCell('A5')->getValue());
    }

    // ------------------------------------------------------------- accomplishment report

    private function range(): array
    {
        return ['date_from' => '2026-05-01', 'date_to' => '2026-05-07'];
    }

    private function accomplishmentText(array $extra = []): string
    {
        $path = $this->get('/api/reports/accomplishment?'.http_build_query($this->range() + $extra))
            ->assertOk()->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        return html_entity_decode(strip_tags($xml));
    }

    private function completionFor(User $lead, string $notes, string $at, string $state = TicketConfirmation::PENDING): TicketConfirmation
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($lead)->create();

        return TicketConfirmationFactory::new()->completedAt($at)->create([
            'ticket_id' => $ticket->id,
            'completed_by' => $lead->id,
            'completion_notes' => $notes,
            'state' => $state,
        ]);
    }

    public function test_a_buddys_report_lists_the_ticket_with_the_completion_notes_once(): void
    {
        $lead = $this->staff('Lena');
        $buddy = $this->actingAsUser($this->staff('Bo'));
        $confirmation = $this->completionFor($lead, 'Swapped the router', '2026-05-03 09:00:00');
        $this->buddy($confirmation->ticket, $buddy);
        $own = $this->completionFor($buddy, 'Reset the switch', '2026-05-04 09:00:00');
        $this->buddy($own->ticket, $lead);

        $text = $this->accomplishmentText();

        $this->assertSame(1, substr_count($text, 'Swapped the router'));
        $this->assertSame(1, substr_count($text, 'J.O.#'.$confirmation->ticket->ticket_number));
        $this->assertSame(1, substr_count($text, 'Reset the switch'));
    }

    public function test_the_report_leaves_out_tickets_of_other_buddies_and_leads(): void
    {
        $lead = $this->staff('Lena');
        $buddy = $this->actingAsUser($this->staff('Bo'));
        $other = $this->staff('Otto');
        $mine = $this->completionFor($lead, 'Swapped the router', '2026-05-03 09:00:00');
        $this->buddy($mine->ticket, $buddy);
        $theirs = $this->completionFor($lead, 'Rewired the lab', '2026-05-03 10:00:00');
        $this->buddy($theirs->ticket, $other);
        $alone = $this->completionFor($lead, 'Cleaned the server room', '2026-05-03 11:00:00');

        $text = $this->accomplishmentText();

        $this->assertStringContainsString('Swapped the router', $text);
        $this->assertStringNotContainsString('Rewired the lab', $text);
        $this->assertStringNotContainsString('Cleaned the server room', $text);
        $this->assertNotNull($alone->id);
    }

    public function test_a_buddy_is_not_credited_while_the_completion_is_reported_as_not_fixed_or_outside_the_range(): void
    {
        $lead = $this->staff('Lena');
        $buddy = $this->actingAsUser($this->staff('Bo'));
        $disputed = $this->completionFor($lead, 'Disputed fix', '2026-05-03 09:00:00', TicketConfirmation::DISPUTED);
        $this->buddy($disputed->ticket, $buddy);
        $late = $this->completionFor($lead, 'Fixed too late', '2026-06-10 09:00:00');
        $this->buddy($late->ticket, $buddy);

        $text = $this->accomplishmentText();

        $this->assertStringNotContainsString('Disputed fix', $text);
        $this->assertStringNotContainsString('Fixed too late', $text);
    }

    public function test_a_section_head_gets_the_same_report_for_a_buddy(): void
    {
        $lead = $this->staff('Lena');
        $buddy = $this->staff('Bo');
        $confirmation = $this->completionFor($lead, 'Swapped the router', '2026-05-03 09:00:00');
        $this->buddy($confirmation->ticket, $buddy);
        $this->actingAsAdmin();

        $text = $this->accomplishmentText(['user_id' => $buddy->id]);

        $this->assertStringContainsString('Swapped the router', $text);
        $this->assertStringContainsString('BO TECH', $text);
        $this->assertStringNotContainsString('Swapped the router', $this->accomplishmentText(['user_id' => $this->staff('Cy')->id]));
    }
}
