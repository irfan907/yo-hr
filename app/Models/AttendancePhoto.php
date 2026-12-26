<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Enums\KioskAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Taken by a kiosk each time a PIN is used, and deleted when payroll is finalised.
 *
 * @property int $id
 * @property int $attendance_record_id
 * @property KioskAction $action
 * @property string $path
 * @property CarbonImmutable $taken_at
 */
#[Fillable(['action', 'path', 'taken_at'])]
class AttendancePhoto extends Model
{
    /** Private: only the owner can open them. */
    public const DISK = 'local';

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
        return ['action' => KioskAction::class, 'taken_at' => UtcDateTime::class];
    }
}
