<?php

namespace App\Models;

use App\Enums\PayKind;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property PayKind $kind
 * @property bool $is_active
 * @property-read Collection<int, PaidBreakRule> $paidBreakRules
 * @property-read Collection<int, PayRate> $payRates
 */
#[Fillable(['name', 'kind', 'is_active'])]
class PayType extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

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
        return $this->hasMany(PayRate::class);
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
