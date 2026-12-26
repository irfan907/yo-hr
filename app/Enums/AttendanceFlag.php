<?php

namespace App\Enums;

enum AttendanceFlag: string
{
    case EarlyStart = 'early_start';
    case Late = 'late';
    case LeftEarly = 'left_early';
    case FinishedLate = 'finished_late';
    case Absent = 'absent';
    case MissedClockOut = 'missed_clock_out';
    case BreakNotRecorded = 'break_not_recorded';
    case Unscheduled = 'unscheduled';
    case LocationNotConfirmed = 'location_not_confirmed';

    public function label(): string
    {
        return match ($this) {
            self::EarlyStart => 'Early start',
            self::Late => 'Late',
            self::LeftEarly => 'Left early',
            self::FinishedLate => 'Finished late',
            self::Absent => 'Absent',
            self::MissedClockOut => 'Missed clock-out',
            self::BreakNotRecorded => 'Break not recorded',
            self::Unscheduled => 'Unscheduled',
            self::LocationNotConfirmed => 'Location not confirmed',
        };
    }
}
