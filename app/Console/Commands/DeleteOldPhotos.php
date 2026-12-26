<?php

namespace App\Console\Commands;

use App\Modules\Attendance\KioskService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('photos:delete-old')]
#[Description('Delete kiosk photos older than 90 days, in case payroll was never finalised')]
class DeleteOldPhotos extends Command
{
    public function handle(KioskService $kioskService): void
    {
        $this->info("Deleted {$kioskService->deleteOldPhotos()} photos.");
    }
}
