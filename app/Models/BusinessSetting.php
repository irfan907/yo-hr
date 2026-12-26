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
 */
#[Fillable(['brand_name', 'logo_path', 'brand_colour', 'currency', 'late_after_minutes', 'earliest_clock_in_minutes', 'missed_clock_out_minutes'])]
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
    ];

    /**
     * The one settings row, or the starting values if nothing has been saved yet.
     */
    public static function current(): self
    {
        return self::query()->first() ?? new self(['brand_name' => config('app.name')]);
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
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
        ];
    }
}
