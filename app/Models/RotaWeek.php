<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A week the owner has published for one location.
 *
 * @property int $id
 * @property int $location_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $published_at
 */
#[Fillable(['location_id', 'starts_on', 'published_at'])]
class RotaWeek extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date:Y-m-d', 'published_at' => UtcDateTime::class];
    }
}
