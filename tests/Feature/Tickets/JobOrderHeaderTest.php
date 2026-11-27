<?php

namespace Tests\Feature\Tickets;

use App\Models\FormCode;
use App\Models\Status;
use App\Models\Ticket;
use App\Services\JobOrderData;
use App\Services\JobOrderFormBuilder;
use App\Services\JobOrderPdfBuilder;
use Database\Factories\TicketFactory;
use DOMDocument;
use Illuminate\Support\Facades\View;
use Tests\ApiTestCase;
use ZipArchive;

/**
 * The document code row under the Job Order header: one boxed row of three cells with the form's
 * document code, its effectivity date and the page number. The values come from the form_codes table
 * on every download: the "job_order" row for the filled job order (PDF and Excel) and the
 * "job_order_blank" row for a blank job order PDF. The old code box beside the flag is gone from the
 * header picture, and the survey page's own form code picture is untouched.
 */
class JobOrderHeaderTest extends ApiTestCase
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** sha256 of the template's header picture: the letterhead and logos only, no code box. */
    private const HEADER_SHA = 'bb473548ed79aa2a2e5f0cf42031447b51a182bca4a8ff0d13a929218b197e3b';

    /** sha256 of the survey form code picture, which this feature leaves alone. */
    private const SURVEY_CODE_SHA = '606d14ff0a9f7c3205d95d898497c82e53976b867c7edaff79cb8fd432c47e86';

    private function templatePart(string $part): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(resource_path(JobOrderFormBuilder::TEMPLATE)) === true);
        $bytes = $zip->getFromName($part);
        $zip->close();
        $this->assertNotFalse($bytes);

        return $bytes;
    }

    private function setCode(string $key, string $code, string $date): void
    {
        FormCode::query()->where('key', $key)->update(['document_code' => $code, 'effectivity_date' => $date]);
    }

    private function filledTicket(): Ticket
    {
        return TicketFactory::new()->forDepartment($this->itDepartment())->open()->create(['ticket_number' => '10-003-2026']);
    }

    private function blankTicket(): Ticket
    {
        $this->actingAsUser($this->itUser());
        $id = $this->postJson('/api/tickets/blank-job-order')->assertCreated()->json('result.ticket.id');

        return Ticket::findOrFail($id);
    }

    /**
     * The code values the PDF view is rendered with for a ticket.
     *
     * @return array{document_code: string, effectivity_date: string}
     */
    private function pdfCode(Ticket $ticket): array
    {
        $code = [];
        View::composer('job-order.pdf', function ($view) use (&$code) {
            $code = $view->getData()['code'];
        });

        $path = app(JobOrderPdfBuilder::class)->build($ticket);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($path));
        @unlink($path);

        return $code;
    }

    /**
     * Row 1 of the filled workbook: cell ref => text, plus the merged ranges and the row attributes.
     *
     * @return array{cells: array<string, string>, merges: list<string>, row: array<string, string>, rows: list<string>}
     */
    private function excelRowOne(Ticket $ticket): array
    {
        $path = app(JobOrderFormBuilder::class)->build($ticket);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        $doc = new DOMDocument;
        $doc->loadXML($xml);

        $cells = [];
        $row = [];
        $rows = [];
        foreach ($doc->getElementsByTagNameNS(self::NS, 'row') as $element) {
            $rows[] = $element->getAttribute('r');

            if ($element->getAttribute('r') === '1') {
                $row = ['ht' => $element->getAttribute('ht'), 'customHeight' => $element->getAttribute('customHeight')];
                foreach ($element->getElementsByTagNameNS(self::NS, 'c') as $cell) {
                    if ($cell->textContent !== '') {
                        $cells[$cell->getAttribute('r')] = $cell->textContent;
                    }
                }
            }
        }

        $merges = [];
        foreach ($doc->getElementsByTagNameNS(self::NS, 'mergeCell') as $merge) {
            $merges[] = $merge->getAttribute('ref');
        }

        return ['cells' => $cells, 'merges' => $merges, 'row' => $row, 'rows' => $rows];
    }

    public function test_the_template_header_picture_has_no_code_box_and_the_survey_code_is_unchanged(): void
    {
        $this->assertSame(self::HEADER_SHA, hash('sha256', $this->templatePart('xl/media/image1.png')));
        $this->assertSame(self::SURVEY_CODE_SHA, hash('sha256', $this->templatePart('xl/media/image7.png')));

        // The old box sat beside the flag: nothing dark may be left in that corner of the picture.
        $image = imagecreatefromstring($this->templatePart('xl/media/image1.png'));
        $this->assertSame([859, 100], [imagesx($image), imagesy($image)]);
        for ($y = 38; $y < 97; $y++) {
            for ($x = 733; $x < 859; $x++) {
                $this->assertSame(0xFFFFFF, imagecolorat($image, $x, $y) & 0xFFFFFF, "pixel {$x},{$y} is not blank");
            }
        }
    }

    public function test_the_pdf_shows_the_current_values_in_three_boxed_cells(): void
    {
        $ticket = $this->filledTicket();
        $this->setCode(FormCode::JOB_ORDER, 'GBTRGHSC-ICTS-04-0003-0001', 'December 1, 2026');

        $html = view('job-order.pdf', [
            'd' => JobOrderData::fromTicket($ticket->fresh()),
            'img' => ['header_job_order' => 'x', 'header_survey' => 'x', 'form_code_survey' => 'x', 'smiley' => array_fill(0, 5, 'x')],
            'code' => FormCode::printed(FormCode::JOB_ORDER),
        ])->render();

        $this->assertStringContainsString('Document Code: <b>GBTRGHSC-ICTS-04-0003-0001</b>', $html);
        $this->assertStringContainsString('Effectivity Date: <b>December 1, 2026</b>', $html);
        $this->assertStringContainsString('Page <b>1</b> of <b>2</b>', $html);
        $this->assertStringContainsString('font-family: Helvetica', $html);
        $this->assertSame(1, substr_count($html, 'Document Code:'), 'the row is on page 1 only');
    }

    public function test_the_filled_pdf_uses_the_job_order_row_and_follows_an_edit(): void
    {
        $ticket = $this->filledTicket();

        $this->assertSame(FormCode::DEFAULTS[FormCode::JOB_ORDER], $this->pdfCode($ticket));

        $this->setCode(FormCode::JOB_ORDER, 'GBTRGHSC-ICTS-04-0003-0001', 'December 1, 2026');
        $this->setCode(FormCode::JOB_ORDER_BLANK, 'SOMETHING-ELSE', '(TBA)');

        $this->assertSame(['document_code' => 'GBTRGHSC-ICTS-04-0003-0001', 'effectivity_date' => 'December 1, 2026'], $this->pdfCode($ticket));
    }

    public function test_the_blank_pdf_uses_the_blank_row_and_follows_an_edit(): void
    {
        $ticket = $this->blankTicket();

        $this->assertSame(FormCode::DEFAULTS[FormCode::JOB_ORDER_BLANK], $this->pdfCode($ticket));

        $this->setCode(FormCode::JOB_ORDER_BLANK, 'GBTRGHSC-ICTS-04-0004-0001', 'January 5, 2027');

        $this->assertSame(['document_code' => 'GBTRGHSC-ICTS-04-0004-0001', 'effectivity_date' => 'January 5, 2027'], $this->pdfCode($ticket));
    }

    public function test_a_blank_form_that_has_been_filled_in_goes_back_to_the_job_order_row(): void
    {
        $ticket = $this->blankTicket();
        $ticket->update(['status_id' => Status::where('label', 'In-progress')->value('id')]);

        $this->assertSame(FormCode::DEFAULTS[FormCode::JOB_ORDER], $this->pdfCode($ticket->fresh()));
    }

    public function test_the_excel_has_the_three_merged_cells_in_the_empty_first_row(): void
    {
        $ticket = $this->filledTicket();

        $row = $this->excelRowOne($ticket);

        $this->assertSame([
            'A1' => 'Document Code: GBTRGHSC-ICTS-04-0003-0000',
            'H1' => 'Effectivity Date: (TBA)',
            'N1' => 'Page 1 of 2',
        ], $row['cells']);
        $this->assertEqualsCanonicalizing(['A1:G1', 'H1:M1', 'N1:P1'], array_values(array_intersect($row['merges'], ['A1:G1', 'H1:M1', 'N1:P1'])));
        $this->assertSame(['ht' => '15', 'customHeight' => '1'], $row['row'], 'the row keeps the default height, so nothing moves down');
        $this->assertSame('1', $row['rows'][0]);
        $this->assertSame('2', $row['rows'][1], 'the title row is still row 2');
    }

    public function test_the_excel_follows_an_edit(): void
    {
        $ticket = $this->filledTicket();
        $this->setCode(FormCode::JOB_ORDER, 'GBTRGHSC-ICTS-04-0003-0001', 'December 1, 2026');
        $this->setCode(FormCode::JOB_ORDER_BLANK, 'SOMETHING-ELSE', '(TBA)');

        $cells = $this->excelRowOne($ticket)['cells'];

        $this->assertSame('Document Code: GBTRGHSC-ICTS-04-0003-0001', $cells['A1']);
        $this->assertSame('Effectivity Date: December 1, 2026', $cells['H1']);
    }

    public function test_the_download_endpoints_still_work(): void
    {
        $this->actingAsUser($this->itUser());
        $ticket = $this->openItTicket();
        $this->actingAsUser($this->itUser());

        $this->get("/api/tickets/{$ticket->id}/job-order")->assertOk();
        $this->get("/api/tickets/{$ticket->id}/job-order?format=pdf")->assertOk();
    }
}
