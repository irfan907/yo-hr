<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What really happened: one clock-in and clock-out, usually for a shift.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $location_id
 * @property int|null $shift_id
 * @property CarbonImmutable $day the day the shift started
 * @property bool|null $is_open true until the person clocks out, then null
 * @property CarbonImmutable $clocked_in_at
 * @property CarbonImmutable|null $clocked_out_at
 * @property int|null $clock_in_distance_metres
 * @property int|null $clock_out_distance_metres
 * @property-read Staff $staff
 * @property-read Location $location
 * @property-read Shift|null $shift
 */
#[Fillable(['staff_id', 'location_id', 'shift_id', 'day', 'is_open', 'clocked_in_at', 'clocked_out_at', 'clock_in_distance_metres', 'clock_out_distance_metres'])]
class AttendanceRecord extends Model
{
    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date:Y-m-d',
            'is_open' => 'boolean',
            'clocked_in_at' => UtcDateTime::class,
            'clocked_out_at' => UtcDateTime::class,
        ];
    }
}
