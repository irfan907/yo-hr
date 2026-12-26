<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string|null $job_role
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable|null $left_on
 * @property bool $is_active
 * @property-read Collection<int, Location> $locations
 * @property-read Collection<int, PayRate> $payRates
 */
#[Fillable(['name', 'email', 'phone', 'job_role', 'start_date', 'left_on', 'is_active'])]
class Staff extends Model
{
    protected $table = 'staff';

    /**
     * @return BelongsToMany<Location, $this>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class)->orderBy('name');
    }

    /**
     * @return HasMany<PayRate, $this>
     */
    public function payRates(): HasMany
    {
        return $this->hasMany(PayRate::class)->orderBy('starts_on');
    }

    /**
     * The first line of pay history also covers any day before it started.
     */
    public function payRateOn(CarbonInterface $day): ?PayRate
    {
        return $this->payRates->last(fn (PayRate $rate) => $rate->starts_on->toDateString() <= $day->toDateString())
            ?? $this->payRates->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'immutable_date:Y-m-d',
            'left_on' => 'immutable_date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }
}
