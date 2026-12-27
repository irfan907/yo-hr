<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A day the manager of one location marked someone Off there.
 *
 * @property int $id
 * @property int $location_id
 * @property int $staff_id
 * @property CarbonImmutable $day
 */
#[Fillable(['location_id', 'staff_id', 'day'])]
class OffDay extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['day' => 'immutable_date:Y-m-d'];
    }
}
