<?php

namespace App\Enums;

enum RequestStatus: string
{
    case Waiting = 'waiting';
    case Accepted = 'accepted';
    case Changed = 'changed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
