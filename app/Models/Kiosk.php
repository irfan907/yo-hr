<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shared tablet that staff clock in on with a PIN.
 *
 * @property int $id
 * @property int $location_id
 * @property string $token_hash
 * @property CarbonImmutable $created_at
 * @property-read Location $location
 */
#[Fillable(['location_id', 'token_hash'])]
#[Hidden(['token_hash'])]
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
