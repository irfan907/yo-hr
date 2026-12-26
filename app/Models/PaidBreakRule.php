<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $pay_type_id
 * @property int $paid_break_minutes
 * @property CarbonImmutable $starts_on
 */
#[Fillable(['pay_type_id', 'paid_break_minutes', 'starts_on'])]
class PaidBreakRule extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['paid_break_minutes' => 'integer', 'starts_on' => 'immutable_date:Y-m-d'];
    }
}
