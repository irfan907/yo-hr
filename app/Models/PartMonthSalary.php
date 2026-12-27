<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The salary the owner entered for a month someone started, left or changed pay type partway through.
 *
 * @property int $id
 * @property int $location_id
 * @property int $staff_id
 * @property CarbonImmutable $month_starts_on
 * @property int $amount_pence
 */
#[Fillable(['location_id', 'staff_id', 'month_starts_on', 'amount_pence'])]
class PartMonthSalary extends Model
{
    protected $table = 'part_month_salaries';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['month_starts_on' => 'immutable_date:Y-m-d', 'amount_pence' => 'integer'];
    }
}
