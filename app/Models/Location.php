<?php

namespace App\Models;

use App\Enums\Currency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property int $id
 * @property string $name
 * @property string $address
 * @property float $latitude
 * @property float $longitude
 * @property int $clock_in_distance_metres
 * @property int $late_after_minutes
 * @property int $earliest_clock_in_minutes at most LONGEST_EARLY_CLOCK_IN_MINUTES
 * @property int $missed_clock_out_minutes
 * @property bool $auto_approves_records finished records with nothing to check
 * @property bool $takes_kiosk_photos
 * @property Currency $currency
 * @property bool $is_active
 */
#[Fillable(['name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'late_after_minutes', 'earliest_clock_in_minutes', 'missed_clock_out_minutes', 'auto_approves_records', 'takes_kiosk_photos', 'currency', 'is_active'])]
class Location extends Model
{
    public const LONGEST_EARLY_CLOCK_IN_MINUTES = 240;

    /**
     * The starting values from the build plan.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'clock_in_distance_metres' => 100,
        'late_after_minutes' => 5,
        'earliest_clock_in_minutes' => 15,
        'missed_clock_out_minutes' => 120,
        'auto_approves_records' => false,
        'takes_kiosk_photos' => true,
        'currency' => 'GBP',
    ];

    /**
     * These four also check that a shift, record, photo or pay type in an admin address belongs to its location.
     *
     * @return HasMany<Shift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /**
     * @return HasMany<AttendanceRecord, $this>
     */
    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    /**
     * @return HasMany<PayType, $this>
     */
    public function payTypes(): HasMany
    {
        return $this->hasMany(PayType::class);
    }

    /**
     * @return HasManyThrough<AttendancePhoto, AttendanceRecord, $this>
     */
    public function photos(): HasManyThrough
    {
        return $this->hasManyThrough(AttendancePhoto::class, AttendanceRecord::class);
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
            'late_after_minutes' => 'integer',
            'earliest_clock_in_minutes' => 'integer',
            'missed_clock_out_minutes' => 'integer',
            'auto_approves_records' => 'boolean',
            'takes_kiosk_photos' => 'boolean',
            'currency' => Currency::class,
            'is_active' => 'boolean',
        ];
    }
}
