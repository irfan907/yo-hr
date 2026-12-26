<?php

namespace App\Enums;

enum KioskAction: string
{
    case ClockIn = 'clock_in';
    case ClockOut = 'clock_out';
    case StartBreak = 'start_break';
    case EndBreak = 'end_break';

    public function label(): string
    {
        return match ($this) {
            self::ClockIn => 'Clock-in',
            self::ClockOut => 'Clock-out',
            self::StartBreak => 'Break started',
            self::EndBreak => 'Break ended',
        };
    }
}
