<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $address
 * @property float $latitude
 * @property float $longitude
 * @property int $clock_in_distance_metres
 * @property bool $is_active
 */
#[Fillable(['name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'is_active'])]
class Location extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true, 'clock_in_distance_metres' => 100];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'clock_in_distance_metres' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
