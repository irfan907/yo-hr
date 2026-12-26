<?php

namespace App\Console\Commands;

use App\Modules\Attendance\ReminderService;
use App\Modules\Business\TestTools;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reminders:send')]
#[Description('Remind staff about a shift starting soon or a missing clock-out')]
class SendReminders extends Command
{
    public function handle(ReminderService $reminderService): void
    {
        TestTools::atPretendTime(function () use ($reminderService) {
            $reminderService->remindBeforeShifts();
            $reminderService->remindToClockOut();
        });
    }
}
