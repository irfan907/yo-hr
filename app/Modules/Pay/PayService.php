<?php

namespace App\Modules\Pay;

use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;

class PayService
{
    /**
     * The minutes that count towards pay, or null while a time is missing.
     * An early start doesn't count until the owner says so.
     */
    public function countedMinutes(AttendanceRecord $record): ?int
    {
        if ($record->clocked_out_at === null || $record->rejected_at !== null) {
            return null;
        }

        $start = $record->clocked_in_at->startOfMinute();
        $end = $record->clocked_out_at->startOfMinute();

        if ($record->earlyMinutes() > 0 && ! $record->counts_early_start && $record->shift) {
            $start = $record->shift->starts_at;
        }

        if ($end->lte($start)) {
            return 0;
        }

        // Only breaks inside the counted time are taken off.
        $breakMinutes = $record->breaks->sum(function (AttendanceBreak $break) use ($start, $end) {
            $breakStart = $break->started_at->startOfMinute()->max($start);
            $breakEnd = ($break->ended_at ?? $break->started_at)->startOfMinute()->min($end);

            return max(0, (int) $breakStart->diffInMinutes($breakEnd));
        });
        $paidBreakMinutes = $record->staff->payRateOn($record->day)?->payType->paidBreakMinutesOn($record->day) ?? 0;

        return (int) $start->diffInMinutes($end) - max(0, $breakMinutes - $paidBreakMinutes);
    }
}
