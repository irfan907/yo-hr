<?php

namespace App\Enums;

enum RequestType: string
{
    case ForgotClockIn = 'forgot_clock_in';
    case ForgotClockOut = 'forgot_clock_out';
    case BreakWrong = 'break_wrong';
    case LocationClockIn = 'location_clock_in';
    case LocationClockOut = 'location_clock_out';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ForgotClockIn => 'Forgot to clock in',
            self::ForgotClockOut => 'Forgot to clock out',
            self::BreakWrong => 'Break is wrong',
            self::LocationClockIn => 'Location check failed at clock-in',
            self::LocationClockOut => 'Location check failed at clock-out',
            self::Other => 'Something else',
        };
    }

    /**
     * Whether accepting it sets a clock-in or clock-out time.
     */
    public function setsTime(): bool
    {
        return ! in_array($this, [self::BreakWrong, self::Other]);
    }

    public function isClockIn(): bool
    {
        return in_array($this, [self::ForgotClockIn, self::LocationClockIn]);
    }

    public function isLocationCheck(): bool
    {
        return in_array($this, [self::LocationClockIn, self::LocationClockOut]);
    }
}
