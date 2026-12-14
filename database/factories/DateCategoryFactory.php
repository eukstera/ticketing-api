<?php

namespace Database\Factories;

use App\Models\DateCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DateCategory>
 */
class DateCategoryFactory extends Factory
{
    public const REQUESTED = 'Requested Date';

    public const ASSIGNED = 'Assigned Date';

    public const COMPLETED = 'Completed Date';

    public const FALSE_ALARM = 'False Alarm Date';

    public const REOPENED = 'Reopened Date';

    public const CONFIRMED = 'Confirmed Date';

    public const DISPUTED = 'Disputed Date';

    public const AUTO_CLOSED = 'Auto-closed Date';

    public const BLANK_PRINTED = 'Blank JO Printed Date';

    public const FILLED_IN = 'Filled In Date';

    public const VOIDED = 'Void Date';

    public const REASSIGNED = 'Reassigned Date';

    public const ON_HOLD = 'On Hold Date';

    public const RESUMED = 'Resumed Date';

    public const HELP_REQUESTED = 'Help Requested Date';

    public const HELPER_JOINED = 'Helper Joined Date';

    public const HELPER_REMOVED = 'Helper Removed Date';

    protected $model = DateCategory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category' => self::REQUESTED,
            'status' => true,
        ];
    }

    public static function named(string $category): DateCategory
    {
        return DateCategory::query()->where('category', $category)->first()
            ?? static::new()->create(['category' => $category]);
    }
}
