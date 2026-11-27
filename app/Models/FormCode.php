<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The ISO form code and effectivity date printed in a form's header (form_codes table).
 * Today only the Job Order uses it: key job_order for the filled form, job_order_blank for
 * the blank one. Rows are never created or deleted through the API, only edited.
 */
class FormCode extends Model
{
    public const JOB_ORDER = 'job_order';

    public const JOB_ORDER_BLANK = 'job_order_blank';

    /**
     * What is printed when the row is missing (the seeder has not run yet).
     *
     * @var array<string, array{document_code: string, effectivity_date: string}>
     */
    public const DEFAULTS = [
        self::JOB_ORDER => ['document_code' => 'GBTRGHSC-ICTS-04-0003-0000', 'effectivity_date' => '(TBA)'],
        self::JOB_ORDER_BLANK => ['document_code' => 'GBTRGHSC-ICTS-04-0004-0000', 'effectivity_date' => '(TBA)'],
    ];

    /**
     * The code and effectivity date to print for a form. Read from the table on every call (never
     * cached), so an edit in Admin shows on the very next download; the defaults cover a missing row.
     *
     * @return array{document_code: string, effectivity_date: string}
     */
    public static function printed(string $key): array
    {
        $defaults = self::DEFAULTS[$key] ?? self::DEFAULTS[self::JOB_ORDER];
        $row = self::query()->where('key', $key)->first();

        return [
            'document_code' => (string) ($row->document_code ?? $defaults['document_code']),
            'effectivity_date' => (string) ($row->effectivity_date ?? $defaults['effectivity_date']),
        ];
    }

    protected $fillable = [
        'document_code',
        'effectivity_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'boolean',
        ];
    }
}
