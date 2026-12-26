<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $staff_id
 * @property int $location_id
 * @property CarbonImmutable $day
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property int $planned_break_minutes
 * @property string|null $note
 * @property CarbonImmutable|null $published_at null while only the owner can see it
 * @property CarbonImmutable|null $start_reminded_at
 * @property-read Staff $staff
 * @property-read Location $location
 * @property-read AttendanceRecord|null $attendanceRecord
 *
 * @method static Builder<self> inWeek(CarbonImmutable $monday)
 */
#[Fillable(['staff_id', 'location_id', 'day', 'starts_at', 'ends_at', 'planned_break_minutes', 'note', 'published_at', 'start_reminded_at'])]
class Shift extends Model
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
     * @return HasOne<AttendanceRecord, $this>
     */
    public function attendanceRecord(): HasOne
    {
        return $this->hasOne(AttendanceRecord::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInWeek(Builder $query, CarbonImmutable $monday): void
    {
        $query->whereDate('day', '>=', $monday)->whereDate('day', '<=', $monday->addDays(6));
    }

    public function isOvernight(): bool
    {
        return ! $this->ends_at->isSameDay($this->starts_at);
    }

    /**
     * The time that really passes, so a night when the clocks change is 7 or 9 hours.
     */
    public function lengthMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date:Y-m-d',
            'starts_at' => UtcDateTime::class,
            'ends_at' => UtcDateTime::class,
            'planned_break_minutes' => 'integer',
            'published_at' => UtcDateTime::class,
            'start_reminded_at' => UtcDateTime::class,
        ];
    }
}
