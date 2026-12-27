<?php

namespace App\Models;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message from staff asking the owner to fix or accept a record.
 *
 * @property int $id
 * @property int $staff_id
 * @property int|null $location_id null if nothing says which of their locations it is about
 * @property int|null $attendance_record_id
 * @property RequestType $type
 * @property CarbonImmutable $day the day the shift started
 * @property string|null $time the correct local time, such as 17:30
 * @property string|null $message
 * @property RequestStatus $status
 * @property string|null $owner_note
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable $created_at
 * @property-read Staff $staff
 * @property-read AttendanceRecord|null $attendanceRecord
 *
 * @method static Builder<self> at(Location $location)
 */
#[Fillable(['staff_id', 'location_id', 'attendance_record_id', 'type', 'day', 'time', 'message', 'status', 'owner_note', 'answered_at'])]
class StaffRequest extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'waiting'];

    /**
     * The ones a location can see. If it could be about several, each of them can answer it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAt(Builder $query, Location $location): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('location_id', $location->id)
            ->orWhere(fn (Builder $query) => $query
                ->whereNull('location_id')
                ->whereRelation('staff.locations', 'locations.id', $location->id)));
    }

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return BelongsTo<AttendanceRecord, $this>
     */
    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => RequestType::class,
            'day' => 'immutable_date:Y-m-d',
            'status' => RequestStatus::class,
            'answered_at' => 'immutable_datetime',
        ];
    }
}
