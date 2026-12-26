<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $address
 * @property float $latitude
 * @property float $longitude
 * @property int $clock_in_distance_metres
 * @property bool $is_active
 * @property-read Collection<int, Kiosk> $kiosks
 */
#[Fillable(['name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'is_active'])]
class Location extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true, 'clock_in_distance_metres' => 100];

    /**
     * @return HasMany<Kiosk, $this>
     */
    public function kiosks(): HasMany
    {
        return $this->hasMany(Kiosk::class);
    }

    /**
     * Straight-line metres to a point, using the haversine formula.
     */
    public function distanceTo(float $latitude, float $longitude): int
    {
        $earthRadiusMetres = 6_371_000;
        $halfLatitude = deg2rad($latitude - $this->latitude) / 2;
        $halfLongitude = deg2rad($longitude - $this->longitude) / 2;

        $a = sin($halfLatitude) ** 2 + cos(deg2rad($this->latitude)) * cos(deg2rad($latitude)) * sin($halfLongitude) ** 2;

        return (int) round(2 * $earthRadiusMetres * asin(sqrt($a)));
    }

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
