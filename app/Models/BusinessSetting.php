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
 */
#[Fillable(['brand_name', 'logo_path', 'brand_colour', 'currency'])]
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
    ];

    protected static function booted(): void
    {
        // So current() never returns the settings from before a change.
        static::saved(fn () => app()->forgetInstance(self::class));
    }

    /**
     * The one settings row, or the starting values if nothing has been saved yet.
     * It is read once in each request or job, because every page needs it.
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
        ];
    }
}
