<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a person's pay history: the pay type they are on from starts_on.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $pay_type_id
 * @property CarbonImmutable $starts_on
 * @property-read PayType $payType
 */
#[Fillable(['staff_id', 'pay_type_id', 'starts_on'])]
class StaffPayType extends Model
{
    /**
     * @return BelongsTo<PayType, $this>
     */
    public function payType(): BelongsTo
    {
        return $this->belongsTo(PayType::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['pay_type_id' => 'integer', 'starts_on' => 'immutable_date:Y-m-d'];
    }
}
