<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a person's pay history: everything that applies from starts_on.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $pay_type_id
 * @property CarbonImmutable $starts_on
 * @property int|null $hourly_rate_pence
 * @property int|null $yearly_salary_pence
 * @property int|null $contracted_weekly_minutes
 * @property int|null $overtime_rate_pence
 * @property-read PayType $payType
 * @property-read Staff $staff
 */
#[Fillable(['staff_id', 'starts_on', ...self::PAY_FIELDS])]
class PayRate extends Model
{
    public const PAY_FIELDS = [
        'pay_type_id',
        'hourly_rate_pence',
        'yearly_salary_pence',
        'contracted_weekly_minutes',
        'overtime_rate_pence',
    ];

    /**
     * @return BelongsTo<PayType, $this>
     */
    public function payType(): BelongsTo
    {
        return $this->belongsTo(PayType::class);
    }

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date:Y-m-d',
            'pay_type_id' => 'integer',
            'hourly_rate_pence' => 'integer',
            'yearly_salary_pence' => 'integer',
            'contracted_weekly_minutes' => 'integer',
            'overtime_rate_pence' => 'integer',
        ];
    }
}
