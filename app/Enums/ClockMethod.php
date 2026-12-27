<?php

namespace App\Enums;

/**
 * How a clock-in or clock-out was recorded. Attendance's NOTES.md says how to add another way.
 */
enum ClockMethod: string
{
    case App = 'app';
    case Kiosk = 'kiosk';
    case Owner = 'owner';

    public function label(): string
    {
        return match ($this) {
            self::App => 'Staff app',
            self::Kiosk => 'Kiosk',
            self::Owner => 'Entered by hand',
        };
    }
}
