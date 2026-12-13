<?php

namespace Tests\Feature\Reports;

use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\TicketIT;
use App\Models\User;
use Database\Factories\PriorityFactory;
use Database\Factories\TicketConfirmationFactory;
use Database\Factories\TicketFactory;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\ApiTestCase;

/**
 * Take and resolve times in the Consolidated Report: the summary, the staff and area averages, the ticket
 * rows, the within-SLA rule (completed before the resolve due date) and the extra Excel columns.
 */
class ConsolidatedMeasuresTest extends ApiTestCase
{
    private const RANGE = ['from' => '2026-05-01', 'to' => '2026-05-31'];

    private function encoder(): User
    {
        return User::factory()->inDepartment($this->itDepartment())->encoder()->create();
    }

    /**
     * A completed ticket in the area: requested, taken and completed at the given moments.
     */
    private function completed(string $area, string $requested, string $taken, string $completedAt, int $sla, User $handler): Ticket
    {
        $priority = PriorityFactory::new()->slaDays($sla)->create(['department_id' => $this->itDepartment()->id]);
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->assigned($handler)->takenAt($taken)->requestedAt($requested)->create(['priority_id' => $priority->id]);
        TicketIT::query()->where('ticket_id', $ticket->id)->update(['name_of_area' => $area]);
        $ticket->update(['status_id' => Status::where('label', 'Completed')->value('id')]);
        TicketDateActivity::unguarded(fn () => TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => 3,
            'user_id' => $handler->id,
            'status' => 1,
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]));
        TicketConfirmationFactory::new()->completedAt($completedAt)->create([
            'ticket_id' => $ticket->id,
            'completed_by' => $handler->id,
            'completion_notes' => 'Fixed.',
            'state' => TicketConfirmation::CONFIRMED,
        ]);

        return $ticket;
    }

    /**
     * Anna's ticket: taken after 2 hours (120 min), resolved in 22 hours (1320 min), SLA 3 days: within.
     * Ben's ticket: taken after 2 days (2880 min), resolved in 2 days (2880 min), SLA 1 day: late.
     */
    private function seedTickets(): array
    {
        $anna = User::factory()->inDepartment($this->itDepartment())->create(['first_name' => 'Anna', 'last_name' => 'Reyes']);
        $ben = User::factory()->inDepartment($this->itDepartment())->create(['first_name' => 'Ben', 'last_name' => 'Cruz']);

        return [
            $this->completed('Pharmacy', '2026-05-04 09:00:00', '2026-05-04 11:00:00', '2026-05-05 09:00:00', 3, $anna),
            $this->completed('Pharmacy', '2026-05-04 09:00:00', '2026-05-06 09:00:00', '2026-05-08 09:00:00', 1, $ben),
        ];
    }

    public function test_the_summary_staff_and_areas_carry_the_average_take_and_resolve_times(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedTickets();

        $result = $this->getJson('/api/reports/consolidated?'.http_build_query(self::RANGE))->assertOk()->json('result');

        $this->assertEquals(1500, $result['summary']['avg_take_minutes']);
        $this->assertEquals(2100, $result['summary']['avg_resolve_minutes']);
        $this->assertEquals(50.0, $result['summary']['within_sla_percent']);

        $staff = array_column($result['breakdowns']['by_staff'], null, 'name');
        $this->assertEquals(120, $staff['Anna Reyes']['avg_take_minutes']);
        $this->assertEquals(1320, $staff['Anna Reyes']['avg_resolve_minutes']);
        $this->assertEquals(100.0, $staff['Anna Reyes']['within_sla_percent']);
        $this->assertEquals(2880, $staff['Ben Cruz']['avg_take_minutes']);
        $this->assertEquals(2880, $staff['Ben Cruz']['avg_resolve_minutes']);
        $this->assertEquals(0.0, $staff['Ben Cruz']['within_sla_percent']);

        $pharmacy = $result['area_stats'][0];
        $this->assertSame('Pharmacy', $pharmacy['name']);
        $this->assertEquals(1500, $pharmacy['avg_take_minutes']);
        $this->assertEquals(2100, $pharmacy['avg_resolve_minutes']);
    }

    public function test_the_ticket_rows_carry_take_and_resolve_minutes_and_keep_the_resolution_time(): void
    {
        $this->actingAsUser($this->encoder());
        [$anna] = $this->seedTickets();

        $rows = collect($this->getJson('/api/reports/consolidated?'.http_build_query(self::RANGE))->assertOk()->json('result.tickets.data'));
        $row = $rows->firstWhere('id', $anna->id);

        $this->assertSame(120, $row['take_minutes']);
        $this->assertSame(1320, $row['resolve_minutes']);
        // Request to completion is unchanged: Monday 4 May 09:00 to Tuesday 5 May 09:00.
        $this->assertSame(1440, $row['resolution_minutes']);
        $this->assertTrue($row['within_sla']);
    }

    public function test_the_time_on_hold_gives_days_back_to_the_sla(): void
    {
        $this->actingAsUser($this->encoder());
        $handler = User::factory()->inDepartment($this->itDepartment())->create(['first_name' => 'Cara', 'last_name' => 'Diaz']);
        // Taken Monday 4 May, SLA 2 days (due Wednesday 6 May 00:00), completed Wednesday evening: late.
        $ticket = $this->completed('ICU', '2026-05-04 09:00:00', '2026-05-04 09:00:00', '2026-05-06 20:00:00', 2, $handler);
        $row = fn () => collect($this->getJson('/api/reports/consolidated?'.http_build_query(self::RANGE))->json('result.tickets.data'))->firstWhere('id', $ticket->id);
        $this->assertFalse($row()['within_sla']);

        foreach ([['On Hold Date', 13, '2026-05-05 10:00:00'], ['Resumed Date', 14, '2026-05-06 10:00:00']] as [$name, $id, $at]) {
            TicketDateActivity::unguarded(fn () => TicketDateActivity::create(['ticket_id' => $ticket->id, 'date_category_id' => $id, 'user_id' => $handler->id, 'remarks' => 'Reason: parts', 'status' => 1, 'created_at' => $at, 'updated_at' => $at]));
        }

        // One working day on hold (Tuesday) moves the due date to Thursday 7 May 00:00, so it is within SLA.
        $this->assertTrue($row()['within_sla']);
        // Monday 09:00 to Wednesday 20:00 is 59 hours; 24 of them were on hold.
        $this->assertSame(2100, $row()['resolve_minutes']);
    }

    public function test_the_excel_has_take_and_resolve_columns_on_the_tickets_staff_and_areas_sheets(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedTickets();

        $response = $this->get('/api/reports/consolidated/export?'.http_build_query(self::RANGE))->assertOk();
        $spreadsheet = IOFactory::load($response->baseResponse->getFile()->getPathname());

        $tickets = $spreadsheet->getSheetByName('Tickets');
        $this->assertSame('Void reason', $tickets->getCell('Q1')->getValue());
        $this->assertSame('Take time (hours)', $tickets->getCell('R1')->getValue());
        $this->assertSame('Resolve time (hours)', $tickets->getCell('S1')->getValue());
        $this->assertSame('A1:S3', $tickets->getAutoFilter()->getRange());
        $takes = [(float) $tickets->getCell('R2')->getValue(), (float) $tickets->getCell('R3')->getValue()];
        sort($takes);
        $this->assertEquals([2.0, 48.0], $takes);
        $resolves = [(float) $tickets->getCell('S2')->getValue(), (float) $tickets->getCell('S3')->getValue()];
        sort($resolves);
        $this->assertEquals([22.0, 48.0], $resolves);

        $staff = $spreadsheet->getSheetByName('Staff');
        $this->assertSame('Avg. take time (hours)', $staff->getCell('I1')->getValue());
        $this->assertSame('Avg. resolve time (hours)', $staff->getCell('J1')->getValue());
        $this->assertSame('A1:J3', $staff->getAutoFilter()->getRange());
        $names = [$staff->getCell('A2')->getValue(), $staff->getCell('A3')->getValue()];
        $this->assertEqualsCanonicalizing(['Anna Reyes', 'Ben Cruz'], $names);
        $annaRow = $names[0] === 'Anna Reyes' ? 2 : 3;
        $this->assertEquals(2.0, $staff->getCell("I{$annaRow}")->getValue());
        $this->assertEquals(22.0, $staff->getCell("J{$annaRow}")->getValue());

        $areas = $spreadsheet->getSheetByName('Areas');
        $this->assertSame('Avg. take time (hours)', $areas->getCell('G1')->getValue());
        $this->assertSame('Avg. resolve time (hours)', $areas->getCell('H1')->getValue());
        $this->assertEquals(25.0, $areas->getCell('G2')->getValue());
        $this->assertEquals(35.0, $areas->getCell('H2')->getValue());
        $this->assertSame('A1:H2', $areas->getAutoFilter()->getRange());

        $labels = [];
        foreach ($spreadsheet->getSheetByName('Summary')->getRowIterator(13, 20) as $line) {
            foreach ($line->getCellIterator() as $cell) {
                $labels[] = $cell->getValue();
            }
        }
        $this->assertContains('Avg. take time', $labels);
        $this->assertContains('Avg. resolve time', $labels);
    }
}
