<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $attendance_record_id
 * @property bool|null $is_open true until the break ends, then null
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 */
#[Fillable(['is_open', 'started_at', 'ended_at'])]
class AttendanceBreak extends Model
{
    /**
     * Whole minutes so far, ignoring seconds. A break that was never ended counts as nothing.
     */
    public function minutes(): int
    {
        $end = $this->ended_at ?? ($this->is_open ? now() : $this->started_at);

        return (int) $this->started_at->startOfMinute()->diffInMinutes($end->startOfMinute());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_open' => 'boolean', 'started_at' => UtcDateTime::class, 'ended_at' => UtcDateTime::class];
    }
}
