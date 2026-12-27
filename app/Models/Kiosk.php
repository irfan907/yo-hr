<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shared tablet that staff clock in on with a PIN.
 *
 * @property int $id
 * @property int $location_id
 * @property int $personal_access_token_id
 * @property CarbonImmutable $created_at
 * @property-read Location $location
 */
#[Fillable(['location_id', 'personal_access_token_id'])]
class Kiosk extends Model
{
    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
