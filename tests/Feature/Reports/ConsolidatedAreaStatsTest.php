<?php

namespace Tests\Feature\Reports;

use App\Models\Status;
use App\Models\Ticket;
use App\Models\TicketConfirmation;
use App\Models\TicketDateActivity;
use App\Models\TicketIT;
use App\Models\TicketSurvey;
use App\Models\User;
use Database\Factories\TicketConfirmationFactory;
use Database\Factories\TicketFactory;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\ApiTestCase;

/**
 * The area map of the Consolidated Report (result.area_stats and the Areas sheet), the
 * has_survey_comment filter, the survey_comment of each row and the Client remarks column.
 */
class ConsolidatedAreaStatsTest extends ApiTestCase
{
    private const RANGE = ['from' => '2026-05-01', 'to' => '2026-05-31'];

    private function statusId(string $label): int
    {
        return (int) Status::where('label', $label)->value('id');
    }

    private function ticket(string $area, string $requestedAt = '2026-05-04 09:00:00', ?string $status = null): Ticket
    {
        $ticket = TicketFactory::new()->forDepartment($this->itDepartment())->requestedAt($requestedAt)->open()->create();
        TicketIT::query()->where('ticket_id', $ticket->id)->update(['name_of_area' => $area]);

        if ($status !== null) {
            $ticket->update(['status_id' => $this->statusId($status)]);
        }

        return $ticket;
    }

    /**
     * Completes the ticket at the given moment (confirmed), with a survey of the score and an optional comment.
     */
    private function finish(Ticket $ticket, string $at, ?int $score = null, ?string $comment = null): void
    {
        $staff = User::factory()->inDepartment($this->itDepartment())->create();
        $ticket->update(['status_id' => $this->statusId('Completed'), 'assigned_user' => $staff->id]);
        TicketDateActivity::unguarded(fn () => TicketDateActivity::create([
            'ticket_id' => $ticket->id,
            'date_category_id' => 3,
            'user_id' => $staff->id,
            'status' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ]));

        $confirmation = TicketConfirmationFactory::new()->completedAt($at)->create([
            'ticket_id' => $ticket->id,
            'completed_by' => $staff->id,
            'completion_notes' => 'Fixed.',
            'state' => TicketConfirmation::CONFIRMED,
        ]);

        if ($score !== null) {
            TicketSurvey::create(array_merge(
                ['ticket_confirmation_id' => $confirmation->id, 'ticket_id' => $ticket->id, 'submitted_at' => now(), 'comments' => $comment],
                array_fill_keys(TicketSurvey::BLOCKS, $score),
            ));
        }
    }

    /**
     * Pharmacy: 4 tickets (one written "pharmacy "), 2 completed (120 and 240 minutes, scores 5 and 4), 1 overdue.
     * ICU and Admin: 1 open ticket each. A voided blank job order has no area.
     */
    private function seedAreas(): void
    {
        $this->finish($this->ticket('Pharmacy', '2026-05-04 09:00:00'), '2026-05-04 11:00:00', 5, '  Very fast service  ');
        $this->finish($this->ticket('Pharmacy', '2026-05-05 09:00:00'), '2026-05-05 13:00:00', 4, '   ');
        $this->ticket('Pharmacy', '2026-05-06 09:00:00', 'Overdue');
        $this->ticket('pharmacy ', '2026-05-07 09:00:00');
        $this->ticket('ICU', '2026-05-08 09:00:00');
        $this->ticket('Admin', '2026-05-09 09:00:00');
    }

    private function report(array $query = []): TestResponse
    {
        return $this->getJson('/api/reports/consolidated?'.http_build_query(self::RANGE + $query));
    }

    private function areas(array $query = []): array
    {
        return array_column($this->report($query)->assertOk()->json('result.area_stats'), null, 'name');
    }

    private function encoder(): User
    {
        return User::factory()->inDepartment($this->itDepartment())->encoder()->create();
    }

    public function test_area_stats_counts_completed_overdue_and_the_averages_per_area(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $stats = $this->report()->assertOk()->json('result.area_stats');

        $this->assertSame(['Pharmacy', 'Admin', 'ICU'], array_column($stats, 'name'));
        $pharmacy = $stats[0];
        $this->assertSame(['name', 'count', 'completed', 'overdue', 'avg_satisfaction', 'avg_resolution_minutes', 'avg_take_minutes', 'avg_resolve_minutes'], array_keys($pharmacy));
        $this->assertSame(4, $pharmacy['count']);
        $this->assertSame(2, $pharmacy['completed']);
        $this->assertSame(1, $pharmacy['overdue']);
        $this->assertEquals(4.5, $pharmacy['avg_satisfaction']);
        $this->assertEquals(180, $pharmacy['avg_resolution_minutes']);

        $icu = $stats[2];
        $this->assertSame(['count' => 1, 'completed' => 0, 'overdue' => 0, 'avg_satisfaction' => null, 'avg_resolution_minutes' => null, 'avg_take_minutes' => null, 'avg_resolve_minutes' => null], array_diff_key($icu, ['name' => 1]));
    }

    public function test_the_averages_use_the_same_definitions_as_the_summary(): void
    {
        $this->actingAsUser($this->encoder());
        $this->finish($this->ticket('Pharmacy'), '2026-05-04 11:00:00', 5);

        $result = $this->report()->assertOk()->json('result');

        $this->assertEquals($result['summary']['avg_satisfaction'], $result['area_stats'][0]['avg_satisfaction']);
        $this->assertEquals($result['summary']['avg_resolution_minutes'], $result['area_stats'][0]['avg_resolution_minutes']);
    }

    public function test_equal_counts_sort_by_name_and_tickets_without_an_area_are_left_out(): void
    {
        $this->actingAsUser($this->encoder());
        $this->ticket('Zebra Ward');
        $this->ticket('Admin');
        $this->ticket('');

        $this->assertSame(['Admin', 'Zebra Ward'], array_column($this->report()->assertOk()->json('result.area_stats'), 'name'));
    }

    public function test_the_requesting_area_filter_does_not_narrow_area_stats_but_the_other_filters_do(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $result = $this->report(['requesting_area' => ['ICU']])->assertOk()->json('result');

        $this->assertSame(1, $result['summary']['total']);
        $this->assertSame([['name' => 'ICU', 'count' => 1]], $result['breakdowns']['by_requesting_area']);
        $this->assertSame(['Pharmacy', 'Admin', 'ICU'], array_column($result['area_stats'], 'name'));

        $completedOnly = $this->areas(['status_id' => [$this->statusId('Completed')]]);
        $this->assertSame(['Pharmacy'], array_keys($completedOnly));
        $this->assertSame(2, $completedOnly['Pharmacy']['count']);
    }

    public function test_has_survey_comment_narrows_the_summary_list_breakdowns_and_area_stats(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $result = $this->report(['has_survey_comment' => 1])->assertOk()->json('result');

        $this->assertTrue($result['filters']['has_survey_comment']);
        $this->assertSame(1, $result['summary']['total']);
        $this->assertSame(1, $result['summary']['completed']);
        $this->assertSame([['name' => 'Pharmacy', 'count' => 1]], $result['breakdowns']['by_requesting_area']);
        $this->assertCount(1, $result['tickets']['data']);
        $this->assertSame('Very fast service', $result['tickets']['data'][0]['survey_comment']);
        $this->assertSame(1, $result['area_stats'][0]['count']);
        $this->assertCount(1, $result['area_stats']);
        $this->assertEquals(5, $result['area_stats'][0]['avg_satisfaction']);

        $this->assertFalse($this->report()->json('result.filters.has_survey_comment'));
        $this->report(['has_survey_comment' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors(['has_survey_comment']);
    }

    public function test_rows_carry_a_trimmed_survey_comment_or_null(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $rows = $this->report()->assertOk()->json('result.tickets.data');
        $comments = array_column($rows, 'survey_comment');

        $this->assertContains('Very fast service', $comments);
        $this->assertCount(1, array_filter($comments, fn ($comment) => $comment !== null));
        $this->assertCount(6, $rows);
    }

    public function test_permissions_are_unchanged(): void
    {
        $this->actingAsUser();
        $this->report()->assertForbidden();
        $this->getJson('/api/reports/consolidated/export?'.http_build_query(self::RANGE))->assertForbidden();

        $this->actingAsAdmin(User::factory()->departmentHead()->inDepartment($this->itDepartment())->create());
        $this->report()->assertOk()->assertJsonStructure(['result' => ['area_stats']]);
    }

    public function test_the_export_has_a_client_remarks_column_and_an_areas_sheet(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $response = $this->get('/api/reports/consolidated/export?'.http_build_query(self::RANGE))->assertOk();
        $spreadsheet = IOFactory::load($response->baseResponse->getFile()->getPathname());

        $this->assertSame(['Summary', 'Tickets', 'Staff', 'Satisfaction', 'Areas'], $spreadsheet->getSheetNames());

        $tickets = $spreadsheet->getSheetByName('Tickets');
        $this->assertSame('Satisfaction (1-5)', $tickets->getCell('M1')->getValue());
        $this->assertSame('Client remarks', $tickets->getCell('N1')->getValue());
        $this->assertSame('Reported as not fixed', $tickets->getCell('O1')->getValue());
        $this->assertSame('Action taken', $tickets->getCell('P1')->getValue());
        $this->assertSame('Void reason', $tickets->getCell('Q1')->getValue());
        $this->assertSame('A1:T7', $tickets->getAutoFilter()->getRange());
        $remarks = array_filter(array_map(fn (int $row) => $tickets->getCell("N{$row}")->getValue(), range(2, 7)));
        $this->assertSame(['Very fast service'], array_values($remarks));

        $areas = $spreadsheet->getSheetByName('Areas');
        $this->assertSame(['Requesting department', 'Tickets', 'Completed', 'Overdue', 'Avg. satisfaction (1-5)', 'Avg. resolution (hours)'], [
            $areas->getCell('A1')->getValue(), $areas->getCell('B1')->getValue(), $areas->getCell('C1')->getValue(),
            $areas->getCell('D1')->getValue(), $areas->getCell('E1')->getValue(), $areas->getCell('F1')->getValue(),
        ]);
        $this->assertSame('Pharmacy', $areas->getCell('A2')->getValue());
        $this->assertSame(4, (int) $areas->getCell('B2')->getValue());
        $this->assertSame(2, (int) $areas->getCell('C2')->getValue());
        $this->assertSame(1, (int) $areas->getCell('D2')->getValue());
        $this->assertEquals(4.5, $areas->getCell('E2')->getValue());
        $this->assertEquals(3.0, $areas->getCell('F2')->getValue());
        $this->assertSame('Admin', $areas->getCell('A3')->getValue());
        $this->assertSame('ICU', $areas->getCell('A4')->getValue());
    }

    public function test_the_export_honours_has_survey_comment(): void
    {
        $this->actingAsUser($this->encoder());
        $this->seedAreas();

        $response = $this->get('/api/reports/consolidated/export?'.http_build_query(self::RANGE + ['has_survey_comment' => 1]))->assertOk();
        $spreadsheet = IOFactory::load($response->baseResponse->getFile()->getPathname());

        $tickets = $spreadsheet->getSheetByName('Tickets');
        $this->assertSame(2, $tickets->getHighestRow());
        $this->assertSame('Very fast service', $tickets->getCell('N2')->getValue());
        $this->assertSame(2, $spreadsheet->getSheetByName('Areas')->getHighestRow());

        $labels = [];
        foreach ($spreadsheet->getSheetByName('Summary')->getRowIterator(4, 12) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $labels[] = $cell->getValue();
            }
        }
        $this->assertContains('Only tickets with a survey comment', $labels);
    }
}
