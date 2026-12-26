<?php

namespace App\Modules\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Shift;
use App\Notifications\StaffAlert;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reminders sent by the scheduler. Each one is sent once.
 */
class ReminderService
{
    private const MINUTES_BEFORE_START = 60;

    private const MINUTES_AFTER_FINISH = 15;

    /** After this a reminder is stale, for example if the server was off. */
    private const STOP_AFTER_MINUTES = 120;

    public function remindBeforeShifts(): void
    {
        Shift::query()
            ->whereNotNull('published_at')
            ->whereNull('start_reminded_at')
            ->where('starts_at', '>', now()->utc())
            ->where('starts_at', '<=', now()->addMinutes(self::MINUTES_BEFORE_START)->utc())
            ->whereDoesntHave('attendanceRecord')
            ->with(['staff', 'location'])
            ->get()
            ->each(function (Shift $shift) {
                $shift->update(['start_reminded_at' => now()]);
                $shift->staff->notify(new StaffAlert(
                    "Your shift starts at {$shift->starts_at->format('g:ia')}",
                    "{$shift->location->name}, until {$shift->ends_at->format('g:ia')}.",
                    'home',
                ));
            });
    }

    public function remindToClockOut(): void
    {
        AttendanceRecord::query()
            ->where('is_open', true)
            ->whereNull('clock_out_reminded_at')
            ->whereHas('shift', fn (Builder $query) => $query
                ->where('ends_at', '<=', now()->subMinutes(self::MINUTES_AFTER_FINISH)->utc())
                ->where('ends_at', '>', now()->subMinutes(self::STOP_AFTER_MINUTES)->utc()))
            ->with(['staff', 'shift'])
            ->get()
            ->each(function (AttendanceRecord $record) {
                $record->update(['clock_out_reminded_at' => now()]);
                $record->staff->notify(new StaffAlert(
                    'Did you forget to clock out?',
                    "Your shift was due to finish at {$record->shift?->ends_at->format('g:ia')}. Clock out when you finish.",
                    'home',
                ));
            });
    }
}
