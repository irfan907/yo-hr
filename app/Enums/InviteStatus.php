<?php

namespace App\Enums;

enum InviteStatus: string
{
    case NotInvited = 'Not invited';
    case Invited = 'Invited';
    case Joined = 'Joined';
    case Expired = 'Invite expired';
}
