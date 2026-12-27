<?php

namespace App\Models;

use App\Enums\Currency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * @property string $brand_name
 * @property string|null $logo_path
 * @property string $brand_colour
 * @property Currency $currency
 * @property int $late_after_minutes
 * @property int $earliest_clock_in_minutes
 * @property int $missed_clock_out_minutes
 * @property bool $auto_approves_records finished records with nothing to check
 * @property bool $takes_kiosk_photos
 */
#[Fillable(['brand_name', 'logo_path', 'brand_colour', 'currency', 'late_after_minutes', 'earliest_clock_in_minutes', 'missed_clock_out_minutes', 'auto_approves_records', 'takes_kiosk_photos'])]
class BusinessSetting extends Model
{
    /**
     * The starting values from the build plan.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'brand_colour' => '#1d4ed8',
        'currency' => 'GBP',
        'late_after_minutes' => 5,
        'earliest_clock_in_minutes' => 15,
        'missed_clock_out_minutes' => 120,
        'auto_approves_records' => false,
        'takes_kiosk_photos' => true,
    ];

    protected static function booted(): void
    {
        // So current() never returns the settings from before a change.
        static::saved(fn () => app()->forgetInstance(self::class));
    }

    /**
     * The one settings row, or the starting values if nothing has been saved yet.
     * It is read once in each request or job, because every attendance record needs it.
     */
    public static function current(): self
    {
        return app(self::class);
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    /**
     * Black or white, whichever has more contrast on the brand colour (WCAG formula).
     * The settings page has the same rule in its live preview.
     */
    public function brandTextColour(): string
    {
        [$red, $green, $blue] = array_map(function (string $pair) {
            $channel = hexdec($pair) / 255;

            return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($this->brand_colour, '#'), 2));

        $luminance = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;

        return ($luminance + 0.05) / 0.05 >= 1.05 / ($luminance + 0.05) ? '#000000' : '#ffffff';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'late_after_minutes' => 'integer',
            'earliest_clock_in_minutes' => 'integer',
            'missed_clock_out_minutes' => 'integer',
            'auto_approves_records' => 'boolean',
            'takes_kiosk_photos' => 'boolean',
        ];
    }
}
