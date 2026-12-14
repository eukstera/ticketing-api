<?php

namespace App\Services;

use App\Models\FormCode;
use App\Models\Ticket;
use DOMDocument;
use DOMElement;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Fills the ICTS Job Request / Customer Satisfaction workbook for a ticket.
 *
 * The template is patched in place: only the text of the JO number, a set of
 * value cells and a few appended styles change. Every other part of the zip
 * (header pictures, smiley drawings, print setup) is carried over untouched. Row 1, the empty band
 * between the page header picture and the title, gets one bordered row of three merged cells: the
 * document code, the effectivity date (both read from form_codes) and the page number.
 */
class JobOrderFormBuilder
{
    public const TEMPLATE = 'templates/jo-form.xlsx';

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const TEMPLATE_NUMBER = '10-100-26';

    private const SHEET_JOB_ORDER = 'xl/worksheets/sheet1.xml';

    private const SHEET_SURVEY = 'xl/worksheets/sheet2.xml';

    /** The three cells of the code row (ISO header style) across columns A to P, about 43% / 30% / 26% of the width. */
    private const CODE_ROW_CELLS = ['A1:G1', 'H1:M1', 'N1:P1'];

    /** Box cell style: bold, centred, boxed. */
    private const TICK_STYLE = 17;

    /** @var array<string, string> priority key => box cell */
    private const PRIORITY_BOXES = ['ihomis' => 'M5', 'urgent' => 'M6', 'important' => 'M7', 'long_term' => 'M10'];

    /** @var array<string, string> category key => box cell */
    private const CATEGORY_BOXES = [
        'hardware' => 'K25',
        'software' => 'K26',
        'network' => 'K27',
        'photoshop' => 'K28',
        'audio' => 'K29',
        'tutorial' => 'K30',
        'others' => 'K31',
    ];

    /**
     * Builds the filled workbook and returns the path of a temporary file.
     */
    public function build(Ticket $ticket): string
    {
        $template = resource_path(self::TEMPLATE);

        if (! is_file($template)) {
            throw new RuntimeException('The job order template is missing.');
        }

        $data = JobOrderData::fromTicket($ticket);

        $path = tempnam(sys_get_temp_dir(), 'jo');
        $zip = new ZipArchive;

        try {
            copy($template, $path);

            if ($zip->open($path) !== true) {
                throw new RuntimeException('The job order template could not be opened.');
            }

            $zip->addFromString('xl/sharedStrings.xml', $this->patchJobOrderNumber($this->part($zip, 'xl/sharedStrings.xml'), $data->number));

            [$styles, $styleIds] = $this->patchStyles($this->part($zip, 'xl/styles.xml'));
            $zip->addFromString('xl/styles.xml', $styles);

            $zip->addFromString(self::SHEET_JOB_ORDER, $this->patchJobOrderSheet($this->part($zip, self::SHEET_JOB_ORDER), $this->cells($data, $styleIds), $styleIds['code_row'], FormCode::printed(FormCode::JOB_ORDER)));
            $zip->addFromString(self::SHEET_SURVEY, $this->part($zip, self::SHEET_SURVEY, fn (string $xml) => str_replace(' tabSelected="1"', '', $xml)));
            $zip->addFromString('xl/workbook.xml', $this->part($zip, 'xl/workbook.xml', fn (string $xml) => str_replace('activeTab="1"', 'activeTab="0"', $xml)));

            $zip->close();
        } catch (Throwable $e) {
            @$zip->close();
            @unlink($path);

            throw $e;
        }

        return $path;
    }

    public function displayNumber(Ticket $ticket): string
    {
        return JobOrderData::displayNumber($ticket);
    }

    public function filename(Ticket $ticket): string
    {
        return JobOrderData::filename($ticket, 'xlsx');
    }

    private function part(ZipArchive $zip, string $name, ?callable $transform = null): string
    {
        $xml = $zip->getFromName($name);

        if ($xml === false) {
            throw new RuntimeException("The job order template is missing {$name}.");
        }

        return $transform ? $transform($xml) : $xml;
    }

    /**
     * Both pages show the same shared string, so one edit sets the number on each.
     */
    private function patchJobOrderNumber(string $xml, string $number): string
    {
        $doc = $this->load($xml);
        $matches = [];

        foreach ($doc->getElementsByTagNameNS(self::NS, 'si') as $item) {
            if (trim($item->textContent) === self::TEMPLATE_NUMBER) {
                $matches[] = $item;
            }
        }

        if (count($matches) !== 1) {
            throw new RuntimeException('The job order number cell was not found in the template.');
        }

        $text = $matches[0]->getElementsByTagNameNS(self::NS, 't')->item(0);
        $text->nodeValue = '';
        $text->appendChild($doc->createTextNode($number));

        return $doc->saveXML();
    }

    /**
     * Appends the underlined and left-aligned variants of existing styles.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    private function patchStyles(string $xml): array
    {
        $doc = $this->load($xml);
        $fonts = $doc->getElementsByTagNameNS(self::NS, 'fonts')->item(0);
        $xfs = $doc->getElementsByTagNameNS(self::NS, 'cellXfs')->item(0);

        $addFont = function (int $baseId) use ($doc, $fonts): int {
            $font = $fonts->getElementsByTagNameNS(self::NS, 'font')->item($baseId)->cloneNode(true);
            $font->insertBefore($doc->createElementNS(self::NS, 'u'), $font->getElementsByTagNameNS(self::NS, 'sz')->item(0));
            $fonts->appendChild($font);
            $fonts->setAttribute('count', (string) $fonts->getElementsByTagNameNS(self::NS, 'font')->length);

            return $fonts->getElementsByTagNameNS(self::NS, 'font')->length - 1;
        };

        $addXf = function (int $baseId, ?int $fontId, ?string $horizontal) use ($doc, $xfs): int {
            $xf = $xfs->getElementsByTagNameNS(self::NS, 'xf')->item($baseId)->cloneNode(true);

            if ($fontId !== null) {
                $xf->setAttribute('fontId', (string) $fontId);
                $xf->setAttribute('applyFont', '1');
            }

            if ($horizontal !== null) {
                $alignment = $xf->getElementsByTagNameNS(self::NS, 'alignment')->item(0);

                if ($alignment === null) {
                    $alignment = $doc->createElementNS(self::NS, 'alignment');
                    $xf->appendChild($alignment);
                }

                $alignment->setAttribute('horizontal', $horizontal);
                $xf->setAttribute('applyAlignment', '1');
            }

            $xfs->appendChild($xf);
            $xfs->setAttribute('count', (string) $xfs->getElementsByTagNameNS(self::NS, 'xf')->length);

            return $xfs->getElementsByTagNameNS(self::NS, 'xf')->length - 1;
        };

        // The "performed by" line lists every handler, so its text shrinks to fit the merged cell.
        $addShrunk = function (int $baseId) use ($doc, $xfs): int {
            $xf = $xfs->getElementsByTagNameNS(self::NS, 'xf')->item($baseId)->cloneNode(true);
            $alignment = $xf->getElementsByTagNameNS(self::NS, 'alignment')->item(0);

            if ($alignment === null) {
                $alignment = $doc->createElementNS(self::NS, 'alignment');
                $xf->appendChild($alignment);
            }

            $alignment->setAttribute('horizontal', 'left');
            $alignment->setAttribute('shrinkToFit', '1');
            $xf->setAttribute('applyAlignment', '1');
            $xfs->appendChild($xf);
            $xfs->setAttribute('count', (string) $xfs->getElementsByTagNameNS(self::NS, 'xf')->length);

            return $xfs->getElementsByTagNameNS(self::NS, 'xf')->length - 1;
        };

        $codeFont = $doc->createElementNS(self::NS, 'font');
        foreach ([['sz', 'val', '9'], ['name', 'val', 'Arial'], ['family', 'val', '2']] as [$tag, $attribute, $value]) {
            $part = $doc->createElementNS(self::NS, $tag);
            $part->setAttribute($attribute, $value);
            $codeFont->appendChild($part);
        }
        $fonts->appendChild($codeFont);
        $fonts->setAttribute('count', (string) $fonts->getElementsByTagNameNS(self::NS, 'font')->length);
        $codeFontId = $fonts->getElementsByTagNameNS(self::NS, 'font')->length - 1;

        $borders = $doc->getElementsByTagNameNS(self::NS, 'borders')->item(0);
        $border = $doc->createElementNS(self::NS, 'border');
        foreach (['left', 'right', 'top', 'bottom'] as $side) {
            $edge = $doc->createElementNS(self::NS, $side);
            $edge->setAttribute('style', 'thin');
            $color = $doc->createElementNS(self::NS, 'color');
            $color->setAttribute('auto', '1');
            $edge->appendChild($color);
            $border->appendChild($edge);
        }
        $border->appendChild($doc->createElementNS(self::NS, 'diagonal'));
        $borders->appendChild($border);
        $borders->setAttribute('count', (string) $borders->getElementsByTagNameNS(self::NS, 'border')->length);
        $codeBorderId = $borders->getElementsByTagNameNS(self::NS, 'border')->length - 1;

        $codeXf = $doc->createElementNS(self::NS, 'xf');
        foreach (['numFmtId' => '0', 'fontId' => (string) $codeFontId, 'fillId' => '0', 'borderId' => (string) $codeBorderId, 'xfId' => '0',
            'applyFont' => '1', 'applyBorder' => '1', 'applyAlignment' => '1'] as $name => $value) {
            $codeXf->setAttribute($name, $value);
        }
        $alignment = $doc->createElementNS(self::NS, 'alignment');
        foreach (['horizontal' => 'left', 'vertical' => 'center', 'indent' => '1', 'shrinkToFit' => '1'] as $name => $value) {
            $alignment->setAttribute($name, $value);
        }
        $codeXf->appendChild($alignment);
        $xfs->appendChild($codeXf);
        $xfs->setAttribute('count', (string) $xfs->getElementsByTagNameNS(self::NS, 'xf')->length);
        $codeXfId = $xfs->getElementsByTagNameNS(self::NS, 'xf')->length - 1;

        $ids = [
            'code_row' => $codeXfId,
            'date_line' => $addXf(78, $addFont(19), null),
            'name_line' => $addXf(73, $addFont(10), null),
            'detail_first' => $addXf(76, null, 'left'),
            'detail_next' => $addXf(77, null, 'left'),
            'performer_line' => $addShrunk(19),
        ];

        return [$doc->saveXML(), $ids];
    }

    /**
     * @param  array<string, array{0: string, 1: ?int}>  $cells  ref => [text, style id]
     */
    private function patchJobOrderSheet(string $xml, array $cells, int $codeStyle, array $code): string
    {
        $doc = $this->load($xml);
        $this->addCodeRow($doc, $codeStyle, $code);
        $index = [];

        foreach ($doc->getElementsByTagNameNS(self::NS, 'c') as $cell) {
            $index[$cell->getAttribute('r')] = $cell;
        }

        if (isset($cells['J35'])) {
            $merges = $doc->getElementsByTagNameNS(self::NS, 'mergeCells')->item(0);
            $merge = $doc->createElementNS(self::NS, 'mergeCell');
            $merge->setAttribute('ref', 'J35:N35');
            $merges->appendChild($merge);
            $merges->setAttribute('count', (string) $merges->getElementsByTagNameNS(self::NS, 'mergeCell')->length);
        }

        foreach ($cells as $ref => [$text, $style]) {
            $cell = $index[$ref] ?? throw new RuntimeException("Cell {$ref} was not found in the job order template.");

            $this->setText($doc, $cell, $text);

            if ($style !== null) {
                $cell->setAttribute('s', (string) $style);
            }
        }

        $view = $doc->getElementsByTagNameNS(self::NS, 'sheetView')->item(0);
        $view->setAttribute('tabSelected', '1');

        return $doc->saveXML();
    }

    /**
     * Row 1 is empty in the template (default height, no row element), so adding it moves nothing. It
     * holds three bordered, merged cells: "Document Code: <code>", "Effectivity Date: <date>" and
     * "Page 1 of 2". Labels are normal weight and values bold, as in the ISO document headers. Every
     * cell of the row carries the border so the merged cells are boxed on all sides.
     *
     * @param  array{document_code: string, effectivity_date: string}  $code
     */
    private function addCodeRow(DOMDocument $doc, int $style, array $code): void
    {
        $texts = [
            ['Document Code: ', $code['document_code']],
            ['Effectivity Date: ', $code['effectivity_date']],
            ['Page ', '1', ' of ', '2'],
        ];

        $row = $doc->createElementNS(self::NS, 'row');
        $row->setAttribute('r', '1');
        $row->setAttribute('spans', '1:23');
        $row->setAttribute('ht', '15');
        $row->setAttribute('customHeight', '1');

        $firstCells = [];
        foreach (self::CODE_ROW_CELLS as $position => $range) {
            $firstCells[explode(':', $range)[0]] = $texts[$position];
        }

        foreach (range('A', 'P') as $column) {
            $cell = $doc->createElementNS(self::NS, 'c');
            $cell->setAttribute('r', $column.'1');
            $cell->setAttribute('s', (string) $style);

            if (isset($firstCells[$column.'1'])) {
                $cell->setAttribute('t', 'inlineStr');
                $inline = $doc->createElementNS(self::NS, 'is');

                foreach ($firstCells[$column.'1'] as $index => $part) {
                    $run = $doc->createElementNS(self::NS, 'r');
                    $properties = $doc->createElementNS(self::NS, 'rPr');

                    if ($index % 2 === 1) {
                        $properties->appendChild($doc->createElementNS(self::NS, 'b'));
                    }

                    foreach ([['sz', '9'], ['rFont', 'Arial']] as [$tag, $value]) {
                        $property = $doc->createElementNS(self::NS, $tag);
                        $property->setAttribute('val', $value);
                        $properties->appendChild($property);
                    }

                    $string = $doc->createElementNS(self::NS, 't');
                    $string->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    $string->appendChild($doc->createTextNode($part));
                    $run->appendChild($properties);
                    $run->appendChild($string);
                    $inline->appendChild($run);
                }

                $cell->appendChild($inline);
            }

            $row->appendChild($cell);
        }

        $sheetData = $doc->getElementsByTagNameNS(self::NS, 'sheetData')->item(0);
        $sheetData->insertBefore($row, $sheetData->firstChild);

        $merges = $doc->getElementsByTagNameNS(self::NS, 'mergeCells')->item(0);
        foreach (self::CODE_ROW_CELLS as $range) {
            $merge = $doc->createElementNS(self::NS, 'mergeCell');
            $merge->setAttribute('ref', $range);
            $merges->appendChild($merge);
        }
        $merges->setAttribute('count', (string) $merges->getElementsByTagNameNS(self::NS, 'mergeCell')->length);
    }

    private function setText(DOMDocument $doc, DOMElement $cell, string $text): void
    {
        while ($cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }

        $cell->setAttribute('t', 'inlineStr');

        $string = $doc->createElementNS(self::NS, 't');
        $string->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $string->appendChild($doc->createTextNode($text));

        $inline = $doc->createElementNS(self::NS, 'is');
        $inline->appendChild($string);
        $cell->appendChild($inline);
    }

    /**
     * The value cells to write, in template order.
     *
     * @param  array<string, int>  $styleIds
     * @return array<string, array{0: string, 1: ?int}>
     */
    private function cells(JobOrderData $data, array $styleIds): array
    {
        $cells = [];

        $put = function (string $ref, ?string $text, ?int $style = null) use (&$cells): void {
            if ($text !== null) {
                $cells[$ref] = [$text, $style];
            }
        };

        $put('E5', $data->division);
        $put('E6', $data->equipment);

        foreach ($data->detailLines as $position => $line) {
            $put('C'.(13 + $position), $line, $position === 0 ? $styleIds['detail_first'] : $styleIds['detail_next']);
        }

        if ($data->priority !== null) {
            $cells[self::PRIORITY_BOXES[$data->priority]] = ['X', self::TICK_STYLE];
            $put($data->priority === 'long_term' ? 'N12' : 'N9', $data->expectedDate, $styleIds['date_line']);
        }

        $put('A18', $data->requesterName, $styleIds['name_line']);
        $put('C20', $data->requesterDesignation);
        $put('C21', $data->requestedDate);

        if ($data->category !== null) {
            $cells[self::CATEGORY_BOXES[$data->category]] = ['X', self::TICK_STYLE];
            $put('L31', $data->othersLabel === null ? null : 'Others (Pls. Specify) '.$data->othersLabel);
        }

        $put('C35', $data->start);
        $put('J35', $data->performerName, $styleIds['performer_line']);
        $put('J38', $data->performerDesignation);

        return $cells;
    }

    private function load(string $xml): DOMDocument
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;

        if (! $doc->loadXML($xml)) {
            throw new RuntimeException('The job order template contains invalid XML.');
        }

        return $doc;
    }
}
