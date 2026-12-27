<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A week or month one location has finished paying. Its records can't change until this is undone.
 *
 * @property int $id
 * @property int $location_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable $finalised_at
 * @property array<string, mixed>|null $totals what PayService::totals() gave and its currency, which older ones don't have, or null if finalised before these were kept
 */
#[Fillable(['location_id', 'starts_on', 'ends_on', 'finalised_at', 'totals'])]
class FinalisedPayroll extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date:Y-m-d', 'ends_on' => 'immutable_date:Y-m-d', 'finalised_at' => UtcDateTime::class, 'totals' => 'array'];
    }
}
