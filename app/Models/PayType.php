<?php

namespace App\Models;

use App\Enums\PayKind;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $location_id
 * @property string $name
 * @property PayKind $kind
 * @property bool $is_active
 * @property-read Location $location
 * @property-read Collection<int, PaidBreakRule> $paidBreakRules
 * @property-read Collection<int, PayRate> $payRates
 * @property-read Collection<int, StaffPayType> $staffLines
 */
#[Fillable(['location_id', 'name', 'kind', 'is_active'])]
class PayType extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return HasMany<PaidBreakRule, $this>
     */
    public function paidBreakRules(): HasMany
    {
        return $this->hasMany(PaidBreakRule::class)->orderBy('starts_on');
    }

    /**
     * @return HasMany<PayRate, $this>
     */
    public function payRates(): HasMany
    {
        return $this->hasMany(PayRate::class)->orderBy('starts_on')->chaperone('payType');
    }

    /**
     * Everyone who is, was or will be on this pay type.
     *
     * @return HasMany<StaffPayType, $this>
     */
    public function staffLines(): HasMany
    {
        return $this->hasMany(StaffPayType::class);
    }

    /**
     * The first amounts also cover any day before they started.
     */
    public function rateOn(CarbonInterface $day): ?PayRate
    {
        return $this->payRates->last(fn (PayRate $rate) => $rate->starts_on->toDateString() <= $day->toDateString())
            ?? $this->payRates->first();
    }

    /**
     * The first rule also covers any day before it started.
     */
    public function paidBreakMinutesOn(CarbonInterface $day): int
    {
        $rule = $this->paidBreakRules->last(fn (PaidBreakRule $rule) => $rule->starts_on->toDateString() <= $day->toDateString())
            ?? $this->paidBreakRules->first();

        return $rule->paid_break_minutes ?? 0;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PayKind::class, 'is_active' => 'boolean'];
    }
}
