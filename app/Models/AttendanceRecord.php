<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Enums\ClockMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
 * @property ClockMethod|null $clocked_in_with null on records from before this was kept
 * @property ClockMethod|null $clocked_out_with
 * @property int|null $clock_in_distance_metres
 * @property int|null $clock_out_distance_metres
 * @property bool $is_clock_in_provisional sent as a request, waiting for the owner
 * @property bool $is_clock_out_provisional
 * @property CarbonImmutable|null $rejected_at the owner rejected the whole record, so it never counts
 * @property CarbonImmutable|null $approved_at locked and included in exports
 * @property bool|null $counts_early_start the owner's answer, or null until answered
 * @property CarbonImmutable|null $clock_out_reminded_at
 * @property-read Staff $staff
 * @property-read Location $location
 * @property-read Shift|null $shift
 * @property-read Collection<int, AttendanceBreak> $breaks
 * @property-read Collection<int, AttendancePhoto> $photos
 */
#[Fillable(['staff_id', 'location_id', 'shift_id', 'day', 'is_open', 'clocked_in_at', 'clocked_out_at', 'clocked_in_with', 'clocked_out_with', 'clock_in_distance_metres', 'clock_out_distance_metres', 'is_clock_in_provisional', 'is_clock_out_provisional', 'rejected_at', 'approved_at', 'counts_early_start', 'clock_out_reminded_at'])]
class AttendanceRecord extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['is_clock_in_provisional' => false, 'is_clock_out_provisional' => false];

    /**
     * @return HasMany<AttendancePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(AttendancePhoto::class)->orderBy('taken_at');
    }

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
     * @return HasMany<AttendanceBreak, $this>
     */
    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class)->orderBy('started_at');
    }

    /**
     * Whole minutes between clocking in and the planned start.
     */
    public function earlyMinutes(): int
    {
        return $this->shift ? max(0, (int) $this->clocked_in_at->startOfMinute()->diffInMinutes($this->shift->starts_at)) : 0;
    }

    /**
     * Whole minutes on break so far, ignoring seconds.
     */
    public function breakMinutes(): int
    {
        return $this->breaks->sum(fn (AttendanceBreak $break) => $break->minutes());
    }

    /**
     * Whole minutes at work so far, without breaks.
     */
    public function workedMinutes(): int
    {
        return (int) $this->clocked_in_at->startOfMinute()->diffInMinutes(($this->clocked_out_at ?? now())->startOfMinute()) - $this->breakMinutes();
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
            'clocked_in_with' => ClockMethod::class,
            'clocked_out_with' => ClockMethod::class,
            'is_clock_in_provisional' => 'boolean',
            'is_clock_out_provisional' => 'boolean',
            'rejected_at' => UtcDateTime::class,
            'approved_at' => UtcDateTime::class,
            'clock_out_reminded_at' => UtcDateTime::class,
            'counts_early_start' => 'boolean',
        ];
    }
}
