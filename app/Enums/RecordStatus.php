<?php

namespace App\Enums;

enum RecordStatus: string
{
    case Open = 'open';
    case Incomplete = 'incomplete';
    case Ready = 'ready';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Incomplete => 'Incomplete',
            self::Ready => 'Ready to approve',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
