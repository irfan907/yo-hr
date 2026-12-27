<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * How much of one person's weekly overtime the owner approved.
 *
 * @property int $id
 * @property int $location_id
 * @property int $staff_id
 * @property CarbonImmutable $week_starts_on
 * @property int $minutes 0 when none was approved
 */
#[Fillable(['location_id', 'staff_id', 'week_starts_on', 'minutes'])]
class OvertimeApproval extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['week_starts_on' => 'immutable_date:Y-m-d', 'minutes' => 'integer'];
    }
}
